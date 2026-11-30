# Federated projects

Cospend projects can be shared with users of other Nextcloud instances, using the
[OCM federation protocol](https://cs3org.github.io/OCM-API/) — the same mechanism Nextcloud
Talk uses for federated conversations. The implementation is modeled after
`apps-extra/spreed`, with a few cospend-specific simplifications.

## Concepts

- **Host**: the instance owning the project.
- **Invitee**: the remote user who gets access.
- A project shared with a remote user appears to the invitee as
  `<projectId>@<remoteServerUrl>`, e.g. `myproject@nextcloud.example.com`.
  This combined ID is used everywhere in the local API: when a `projectId` parameter
  contains an `@` and is not a local project, the request is routed to the federated
  project. For this reason `@` is a reserved character in project IDs.

### Data model

| Table | Rows | Role |
|---|---|---|
| `oc_cospend_shares` | `type = 'f'` | The host's record of a federated share. `user_id` holds the **share token** (64 random chars), `user_cloud_id` the invited user's cloud ID, `state` the invitation state, `access_level` the granted access level. |
| `oc_cospend_invitations` | all rows | The invitee's record of a received invitation: access token (the host's share token), remote project ID/name, remote server URL, inviter cloud ID, state (`0` pending, `1` accepted). |

The identity of a federated share is `(project_id, user_cloud_id)` on the host and
`(user_id, remote_server_url, remote_project_id)` on the invitee. Both are protected by
unique indexes.

## Flows

### Invitation (host → invitee)

1. The host user calls `POST /ocs/v2.php/apps/cospend/api/v1/projects/{projectId}/federated-shares`
   with the invitee's cloud ID (`createFederatedShare` in `LocalProjectService`).
2. The cloud ID is resolved and validated (trusted-server restriction) **before** the
   share row is created, and normalized to `user@remote` (no protocol). The response of
   the remote is later used to keep the confirmed cloud ID — the remote may map the
   requested login name to a different local user ID.
3. The host sends an OCM share (`resourceType: cospend-project`, protocol name
   `nccospend`) carrying the share token as `sharedSecret`. The invitee stores an
   invitation and gets a notification.

### Accept / decline (invitee → host)

- `POST .../api/v1/federation/invitation/{id}` (accept): the invitee notifies the host
  with `SHARE_ACCEPTED` carrying the token. If the host can be reached, the invitation
  state becomes `accepted`. Until then the invitation stays pending so it can be retried.
- `DELETE .../api/v1/federation/invitation/{id}` (decline/leave): the invitation is
  deleted and the host is notified with `SHARE_DECLINED`, which deletes the host's share
  row.

### Unshare (host → invitee)

`SHARE_UNSHARED` is sent when the host removes a federated share, and also when the whole
project is deleted (`notifyFederatedSharesRemoved`), so invitees never keep access to a
project that no longer exists. Fire-and-forget: local rows are removed regardless.

### How the invitee talks to the host

`FederatedProjectService` proxies every project operation to the host's **public API**:
`https://{remote}/ocs/v2.php/apps/cospend/api/v1/public/projects/{token}/no-pass/...`
where `{token}` is the share token. The host authenticates the call in
`PublicAuthMiddleware` (token lookup, invitation must be accepted, access-level check,
brute-force throttling). The remote enforces the access level, so the invitee-side
`FederationMiddleware` only checks that an accepted invitation exists before swapping the
project service for `FederatedProjectService`.

## Enabling federation

- App config `federation_enabled` (lazy) — instance-wide switch, exposed in the admin
  settings. Both the OCM provider registration and every incoming share/notification
  check it.
- App config `federation_only_trusted_servers` — when enabled, invites can only be sent
  to servers registered as trusted (requires the `federation` app).
- The remote's capability `cospend.federation.enabled` is checked before sending an
  invite; a disabled remote produces a clear error instead of an OCM failure.

## Testing with two instances (nextcloud-docker-dev)

The docker compose file already contains `nextcloud2`/`nextcloud3` services that share
the same source tree (`REPO_PATH_SERVER` and `apps-extra` are bind-mounted), so both
instances always run the same cospend code, with separate data/config volumes and
databases.

```bash
cd /home/julien/srv/nextcloud-docker-dev
docker compose up -d nextcloud2
```

The bootstrap auto-installs it: database `nextcloud2`, `admin`/`admin`, base URL
`https://nextcloud2.local` (instance 1 is `https://nextcloud.local`).

### TLS between the instances

All container→container requests go through the proxy and use HTTPS with **mkcert**
certificates. The mkcert root CA is not installed inside the containers by default, so
server-to-server calls fail TLS verification (`cURL error 60`). Install the root CA in
both containers:

```bash
for c in julius-nextcloud-1 julius-nextcloud-2; do
  docker cp ~/.local/share/mkcert/rootCA.pem $c:/usr/local/share/ca-certificates/mkcert-rootCA.crt
  docker exec $c update-ca-certificates
done
# verify from inside a container:
docker exec julius-nextcloud-1 curl -s -o /dev/null -w '%{http_code}\n' https://nextcloud2.local/status.php
```

Note: this is not persisted if the container is recreated (only `docker cp`, no volume).
Related caveat: core OCM requests honor the system config
`sharing.federation.allowSelfSignedCertificates`, but cospend's own HTTP calls
(capabilities pre-flight, federated proxy, avatar proxy) currently do not — see
`FEDERATION_ISSUES.md`, issue 11.

### Provisioning

```bash
for host in julius-nextcloud-1 julius-nextcloud-2; do
  docker exec -u www-data $host php occ app:enable cospend federation
  docker exec -u www-data $host php occ config:app:set cospend federation_enabled --value 1
done
# users: alice on instance 1 (exists), bob on instance 2
docker exec -u www-data julius-nextcloud-2 php occ user:add bob
```

### Scenario

Drive the API with curl (`-u alice:alice -H 'OCS-APIRequest: true'`), then inspect the
databases (`julius-database-mysql-1`, databases `nextcloud` and `nextcloud2`) and the logs
(`/var/www/html/data/nextcloud.log` in each container):

1. On instance 1 (as `alice`): create a project, then invite
   `bob@nextcloud2.local`. Expect an OCM `201` and a row in
   `nextcloud.oc_cospend_shares` (`state = 0`).
2. On instance 2 (as `bob`): list pending invitations
   (`GET .../api/v1/federation/pending-invitations`), then accept
   (`POST .../api/v1/federation/invitation/{id}`). Expect:
   `nextcloud2.oc_cospend_invitations.state = 1` and
   `nextcloud.oc_cospend_shares.state = 1`.
3. As `bob`, fetch project info, create a bill, get statistics — all proxied to
   instance 1. Network traffic between the instances is visible in the proxy logs.
4. Edge cases: invite with `bob@HTTPS://nextcloud2.local` or wrong casing and check the
   stored `user_cloud_id` is normalized; invite an invalid cloud ID and check no orphan
   share row is left behind; delete the project on instance 1 and check bob's invitation
   disappears; unshare from both sides.

## Files

- `lib/Federation/FederationManager.php` — invitee-side invitation lifecycle
- `lib/Federation/BackendNotifier.php` — host→invitee OCM share, invitee→host accept/decline, host→invitee unshare
- `lib/Federation/CloudFederationProviderCospend.php` — incoming OCM share/notification handling; registered in `Application::registerCloudFederationProviderManager()` when federation is enabled
- `lib/Federation/RestrictionValidator.php` — trusted-server restriction
- `lib/Service/FederatedProjectService.php` — invitee-side proxy to the host public API
- `lib/Middleware/FederationMiddleware.php` — routes `projectId@server` requests to the federated service
- `lib/Middleware/PublicAuthMiddleware.php` — host-side public API auth (token, state, access level)
- `lib/Controller/FederationController.php` — invitee API (pending invitations, accept, reject, remote avatar)
- `lib/Notification/Notifier.php` — renders the invitation notification
- `FEDERATION_ISSUES.md` — review findings and their status
