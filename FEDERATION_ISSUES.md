# Federation issues

Findings from the 2026-11-30 review of the federation sharing feature, compared with the
reference implementation in apps-extra/spreed (Nextcloud Talk).

## Fixed

### 1. Host ignored the normalized cloud ID from the share response

`LocalProjectService::createFederatedShare()` discarded the `recipientUserId` /
`recipientDisplayName` values returned by the remote server. The receiving server maps the
requested user (core OCM `addShare` → `mapUid`, login name → canonical uid) and returns it,
but the host kept the raw cloud ID the inviter typed.

The invited user's server later sends `SHARE_ACCEPTED` with its own canonical cloud ID
(`uid@remote`, no protocol), and the host looks the share up by `user_cloud_id`
(`CloudFederationProviderCospend::getLocalShareAndValidate()` →
`getFederatedShareByProjectIdAndUserCloudId()`). Any mismatch (protocol prefix typed by the
inviter, login-name casing, IDN/punycode host) makes the lookup miss on case-sensitive
databases → `RESOURCE_NOT_FOUND` → the invite can never be accepted (HTTP 410 on the
invitee side).

Talk stores the returned values on the attendee (see
`spreed/lib/Service/ParticipantService.php`, `sendRemoteShare` handling).

**Fix**: resolve and validate the cloud ID before creating the share row, store the
canonical (protocol-free) cloud ID, and update it from the OCM response after a successful
send (there is no display-name column on `cospend_shares`, so the returned display name is
not stored — the UI shows the cloud ID).

### 2. Cloud-ID resolution and restriction checks happened after the share row was inserted

`BackendNotifier::sendRemoteShare()` called `resolveCloudId()` as its first statement, i.e.
after `createFederatedShare()` had already inserted the share row. An invalid cloud ID threw
an uncaught `\InvalidArgumentException` → HTTP 500 **and** an orphaned pending share row.
Only `CospendBasicException` triggered the cleanup delete, so subsequent invite attempts
failed permanently with "Share already exists".

**Fix**: the cloud ID is resolved, validated (restriction check on trusted servers) and
normalized before the row is created; any failure aborts before the insert.

### 3. Deleting a project on the host did not notify federated invitees

`LocalProjectService::deleteProject()` bulk-deleted the `cospend_shares` rows without
sending `SHARE_UNSHARED` notifications. Invitees kept accepted "projects" and pending
invitations pointing at a project that no longer exists.

**Fix**: `SHARE_UNSHARED` is sent for every federated share of the project before the rows
are removed (fire-and-forget, same policy as `deleteFederatedShare()`).

### 3b. Invitations of deleted users were not cleaned up

`UserDeletedListener` only removed user shares; `cospend_invitations` rows of the deleted
user survived, and hosts were not told the invitee is gone (stale pending invitations and
notification badges on the host side). Talk has `FederationManager::deleteInvitationsForUser()`.

**Fix**: the listener now deletes the deleted user's invitations and sends `SHARE_DECLINED`
for the pending ones so hosts can clean up their share rows.

### 4. `shareWith` was sent with a protocol prefix

`BackendNotifier::sendRemoteShare()` built `user@https://remote` (Talk strips the protocol
after `prepareRemoteUrl()`). It still worked because core's OCM `addShare` endpoint
normalizes `shareWith` via `resolveCloudId()`, but the payload was non-standard and the
fallback branch in `shareReceived()` would misbehave without that core normalization.

**Fix**: protocol stripped, matching Talk.

### 5. No indexes on federation lookup paths

`cospend_invitations` had no index at all beyond the primary key (queries filter on
`user_id` / `remote_server_url` / `access_token`) and `cospend_shares` had no index on
`(project_id, user_cloud_id)`.

**Fix**: two migrations — one that removes pre-existing duplicate rows, one that adds the
indexes, unique on the dedup-relevant column sets (see `lib/Migration/`).

### 6. No HTTP timeouts in the federated proxy, and remote responses were not validated

`FederatedProjectService::request()` used the default Guzzle client without
`timeout`/`connect_timeout` (a hung remote stalls the local request indefinitely) and
returned `$parsedBody['ocs']['data']` unchecked — a 200 with an unexpected body silently
yielded `null`, so e.g. `editProject`/`deleteBill` reported success even when the remote
rejected the operation. `getUserProxyAvatar()` also ignored the remote status code.

**Fix**: explicit 30s / 10s timeouts and validation of the OCS envelope; a malformed
response throws a `CospendBasicException` instead of being treated as success.

### 6b. `getResponseFromClientException()` crashed on remote errors

`ApiController::getResponseFromClientException()` called `json_decode()` on the Guzzle
response **body object** (a `Psr7\Stream`), not on its string content. Any proxied federated
operation that received an HTTP error from the host (e.g. insufficient access level) failed
with a `TypeError` → OCS 996 Internal Server Error instead of surfacing the remote error.

**Fix**: the body is cast to string; remote errors now surface as HTTP 424 with the
remote's error message and status code (verified live).

### 6c. Remote avatar endpoint was admin-only

`FederationController::getRemoteUserAvatar()` lacked `#[NoAdminRequired]`, so the frontend
avatar proxy call (`src/network.js`, `remote/avatar/64`) returned 403 for every regular
user. Talk's equivalent endpoint is `NoAdminRequired`.

**Fix**: the attribute was added; verified live that a regular user now gets the proxied
avatar.

### 7. Duplicate invitations across a re-invite race

`addRemoteProject()` originally keyed its "already shared" check on
`(user, inviterCloudId, remoteProjectId)` while every other lookup keyed invitations on
`(user, remote server, project)`. Two invitations for the same project from two different
users of the same host were possible, and once a duplicate row existed every lookup by
`(user, server, project)` threw `MultipleObjectsReturnedException`, breaking all
operations on that federated project.

**Fix**: `addRemoteProject()` now dedupes on `(user, remote server, project)` — an existing
invitation is refreshed (token, inviter, name) instead of being duplicated; if it was
already accepted, the new credentials are confirmed with the host first. The unique index
added by the migrations enforces it at the DB level.

### 8. `cospend` did not implement `ISignedCloudFederationProvider` — this broke all incoming notifications

Initially assessed as defense-in-depth, but the two-instance test proved it is a **hard
requirement**: core's OCM endpoint verifies RFC 9421-signed notifications and needs the
sender origin to resolve the signing key
(`resolveNotificationIdentity()` in cloud_federation_api →
`ISignedCloudFederationProvider::getFederationIdFromSharedSecret()`). Without the
interface, the origin is unknown and every incoming `SHARE_ACCEPTED`, `SHARE_DECLINED`
and `SHARE_UNSHARED` notification is rejected with
`RFC 9421 verification requires the sender origin` → the invitee can never accept an
invite. The files app provider and Talk both implement the interface.

**Fix**: `CloudFederationProviderCospend` now implements `getFederationIdFromSharedSecret()`:
it resolves the sender identity from the shared secret — invitation → inviter cloud ID on
the invitee side, federated share token → invited user cloud ID on the host side.
Unknown shared secrets still resolve to an empty identity and are rejected by signature
verification — acceptable, since cospend rejects such notifications anyway.

### 10. `parseFederatedProjectId()` was ambiguous for legacy project IDs

`explode('@', $id)` assumed at most one `@`. Project IDs hosted on old cospend versions
may contain one, and `my@project@server` was exploded into three parts, mis-parsing both
the project ID and the remote server URL.

**Fix**: the ID is split on the last `@` only.

### 11. `FederatedProjectService` ignored `sharing.federation.allowSelfSignedCertificates`

Core OCM requests respect this system config (`postOcmPayload()`), but cospend's own HTTP
calls (capabilities pre-flight, federated proxy, avatar proxy) used the default Guzzle
client with no `verify` option. On servers with self-signed certificates the OCM layer
worked while the cospend proxy calls failed TLS verification.

**Fix**: the same `verify` option is passed in all three call sites.

### 12. Miscellaneous robustness fixes

- `getLocalShareAndValidate()` had a dead check (`$share->getUserId() !== $sharedSecret`
  could never fail — the mapper query already filters on it); removed along with the
  stale `@throws` docblocks.
- `BackendNotifier::sendRemoteShare()` now returns false with a warning when the project
  owner user no longer exists, instead of fataing on the missing cloud ID.
- `FederationMiddleware` and `UserPermissionMiddleware` passed the `projectId` request
  parameter straight to `str_contains()` (PHP 8.1+ deprecation on null) and the
  permission middleware then crashed with a TypeError in `getUserMaxAccessLevel()`. The
  federated branch is skipped when the parameter is not a string, and permission-checked
  requests without a project are denied by default.

## Open / deferred

### 9. Federation enablement toggles are incomplete

`RestrictionValidator` and `CloudFederationProviderCospend` contain commented-out
"outgoing enabled" / "incoming enabled" / "federation enabled for user" checks (copied
scaffolding from Talk). Only the global `federation_enabled` app config and the
trusted-server restriction work. Deliberately left as is.

### Remaining by-design observations

- Incoming OCM notifications resolve to an empty sender identity when the shared secret
  is unknown and are then rejected by signature verification (related to issue 8).
- Talk pushes permission/participant changes via notifications; cospend access-level
  changes only take effect on the invitee's next request (eventual consistency by design).
