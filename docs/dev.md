# Development environment

Clone this repository and build:

``` bash
cd /var/www/.../nextcloud/apps
git clone https://github.com/julien-nc/cospend-nc cospend
cd cospend
npm ci
npm run watch
```

Or if you want to use HMR (hot module replacement),
install the [Nextcloud HMR Enabler app](https://github.com/nextcloud/hmr_enabler)
and run this in cospend directory:
``` bash
npm run serve
```

# Database migrations and autoincrement sequences

A migration that copies rows into a table with an autoincrement id by inserting explicit ids must not assume the id sequence is updated: PostgreSQL only advances the sequence on automatic inserts, so the sequence can end up below the max id and the next automatic insert fails with a primary key violation. MySQL and SQLite raise the counter on explicit id inserts, but their counter can also end up too low after a database dump import.

This bit us in the past (see [issue #103](https://github.com/julien-nc/cospend-nc/issues/103)): after the categories and payment modes tables were renamed, the rows were copied with explicit ids and, on some installations, no new category or payment mode could be created anymore.

The `FixAutoincrementSequences` repair step (registered in `appinfo/info.xml`) runs on every app update and raises the autoincrement sequence of every Cospend table when it is below the max id. If you write a migration that copies rows with explicit ids, don't drop the source tables before the copy has succeeded, and let the repair step handle the sequence.

# Bill list filters and federation

The bill list API (`getBills` in `ApiController`, `PublicApiController` and `OldApiController`) supports optional filter query params (`payerId`, `categoryId`, `paymentModeId`, `memberId`, `searchTerm`, ...). To add one: thread it through `LocalProjectService::getBills` -> `BillMapper` (bills query and `countBills` so pagination counts stay correct) and forward it in `FederatedProjectService::getBills`.

For federated projects the filters are proxied to the server hosting the project. `FederatedProjectService` forwards the query params generically, and a remote server running an older Cospend simply ignores unknown params, so new filters degrade gracefully (no filtering instead of an error) without any version handshake.

# Public API

Plan was to make Cospend public API strictly identical to [IHateMoney API](https://ihatemoney.readthedocs.io/en/latest/api.html) but there is a restriction i couldn't bypass : the authentication system. IHateMoney uses the basic HTTP authentication, just like Nextcloud user authentication. So, to get a guest access to a Cospend project, this type of authentication was first rejected by Nextcloud user auth system and then accepted by Cospend with a huge latency.

So the only differences between IHateMoney API and Cospend API are :

* The password has to be included in the URL path, just after the project ID, like that : `https://mynextcloud.org/index.php/apps/cospend/api/myproject/projectPassword/bills`
* The parameter `payed_for` cannot be given multiple times like in IHateMoney. It has to be given once with coma separated values.

That's it.

Detailed API description will come later.

The full OCS API (authenticated and public link access) is documented with the
[Nextcloud OpenAPI extractor](https://github.com/nextcloud/openapi-extractor) and can be browsed with the
OCS API Viewer Nextcloud app. On error, the reason is given in the OCS meta `message` field.

### Creating a bill with the OCS API

When creating a bill, the required fields are `amount`, `payer`, `payedFor`, and a `date` (format `YYYY-MM-DD`)
or a `timestamp` in seconds. `payedFor` is a comma-separated list of member IDs the bill is paid for.
Each member ID may appear only once in `payedFor`.
An empty `repeat` value (`""` or `null`) is accepted and means "never repeat".

Here is a minimal example for a project accessed with a public share link, using a JSON body:

```bash
curl -X POST 'https://mynextcloud.org/ocs/v2.php/apps/cospend/api/v1/public/projects/<shareToken>/<password>/bills' \
    -H 'OCS-APIRequest: true' \
    -H 'Content-Type: application/json' \
    -d '{"date": "2026-12-06", "what": "Groceries", "payer": 1, "payedFor": "1,2", "amount": 38.5}'
```

For a project accessed with a Nextcloud user login, use basic authentication and the authenticated route:

```bash
curl -u 'username:password' -X POST 'https://mynextcloud.org/ocs/v2.php/apps/cospend/api/v1/projects/<projectId>/bills' \
    -H 'OCS-APIRequest: true' \
    -H 'Content-Type: application/json' \
    -d '{"date": "2026-12-06", "what": "Groceries", "payer": 1, "payedFor": "1,2", "amount": 38.5}'
```

On success the response data contains the created bill ID. On failure, the HTTP status is 400 and the OCS
meta `message` contains the reason (for example `Invalid date (22.10.2026), expected YYYY-MM-DD format`).
