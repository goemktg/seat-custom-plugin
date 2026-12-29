# seat-custom-plugin

The NIS alliance's own plugin for [SeAT 5](https://github.com/eveseat/seat).

## Features

### Hangar Check

Checks every assembled ship in a corporation's corp hangar at a chosen staging against the doctrine fit that carries exactly the ship's in-game name (and hull). For each ship it shows what to add or remove per slot, and what is short in cargo, containers and fuel or fleet bays. Per fit it shows how many ships are ready out of the number required at that staging, how many need fixing and how many are still missing. Ships not named after any fit are listed separately, with the exact fit name to rename to when they differ only by case or spacing.

A ship's name may end in a number: `<fit name> | <number>`, for example `Napoc D | 10`. Spaces around the `|` are free, the number is the digits after the last `|` (1 to 9 digits; `007` is 7). The part before it is the fit name the ship is paired with (same exact, case-sensitive compare as before), and the number is the ship's number, so a pilot can find it in the game by name. Each ship's head shows its division and that number (`Div 4 · #10`); a name without such an ending shows `no number` and is matched by its whole name as before (a fit whose own name ends in `| 2` still matches whole). Ships of a fit are listed by number (ships without one last), then division. The same number on more than one ship of one fit is flagged as a duplicate: a red `Duplicate #10 (2 ships)` chip on the ship with the divisions they sit in, `N duplicate numbers` on the fit's heading and in the fits table. Ready ships count too, and ships in different divisions of the staging still clash; another fit's `#10` is no clash. A renamed ship shows after the next asset sync (about an hour). There is no setting for this: earlier releases numbered ships by their place in a hangar division and had a per-corporation "Number ships by" setting, which is gone. Its table `custom_plugin_hangar_settings` stays in the database unused (kept so nothing is lost; it can be dropped by hand).

A card at the top has four tabs. "Still to get" adds up every fit together: whole ships for the missing count, plus what the assembled ships still lack (they count by their fitted modules), less the loose parts in the staging's corporation hangar (every division, containers included). It lists one "name quantity" line per item and copies them all in one click, ready for a market multibuy. "Add to ships" and "Remove from ships" sum what the ships to fix still lack or carry too much of, without taking the loose parts off; "By fit" shows what each fit needs before any loose parts are taken off. My Stock keeps its own list for a user's own ships. No new permission is needed.

Items match by exact type id, so a same-stat variant with another type id counts as one to add and one to remove. A refit module that the fit carries in cargo counts as on board when it is fitted, and a fit module of the same type id carried in cargo counts as fitted. Rigs are never swapped. Two more differences are accepted and listed folded as accepted differences: a charge loaded in a fitted module counts as the same charge in the fit's cargo (cargo and loaded quantities add up, up to what the fit requires), and a rig of the same family at the other tech level (the name differs only by a trailing I / II, same item group) counts as the fit's rig, with the direction shown. Other same-stat variants stay different.

### Doctrine Fits

Add, edit and delete doctrine fits (EFT plus bay and container contents), stagings and, per staging, how many ships of each fit are required.

Fits can also follow doctrines of the doctrine site, synced every hour. When a followed doctrine is no longer on the site, it is no longer followed. Its fits with a required count or stock entries stay, can be edited, and can have their counts and stock moved to another fit. Its other fits are deleted. The sync history lists each of them.

### Squad and role sync

`php artisan custom-plugin:sync-squads-with-roles [--dry-run]` gives every user the roles mapped to the squads they belong to. Configure it on the Settings page:

- **Squad ID ↔ Role ID map**: JSON object of SeAT squad IDs to SeAT role IDs.
- **Inactive role ID**: users holding this role keep it and lose every other role that is not on the ignore list.
- **Ignore role IDs**: roles the sync never adds or removes.

The sync removes every role that is not mapped or ignored, so add manually granted roles (for example administrators) to the ignore list. Run with `--dry-run` first. The plugin does not schedule the command.

### Sign in with SeAT for your own applications

Your own applications (the intel archive, SRP and so on) can sign their users in with their SeAT account through OAuth 2.0: the authorization code grant with PKCE (S256 only). There is no consent screen and no refresh token.

- `GET /custom-plugin/oauth/authorize`: a signed-in SeAT user is sent straight back with a one-time code, valid for 60 seconds. The user needs an active account and a main character that is still linked to that account. Otherwise, or when the application's `allowed_role_ids` refuse the user (see below), the user is sent back with `error=access_denied`. An unknown `client_id`, or a `redirect_uri` that is not byte for byte one of that application's registered addresses, gets an error page and no redirect. A `response_type` other than `code` is sent back with `error=unsupported_response_type`.
- `POST /custom-plugin/oauth/token`: exchanges the code and the PKCE verifier for an access token valid for 5 minutes. Only the application the code was issued to can exchange it, and the `redirect_uri` must be the one the code was sent to. Presenting a code a second time fails and revokes the token issued for it.
- `GET /custom-plugin/oauth/userinfo` with `Authorization: Bearer`: returns the user. The account, the main character and `allowed_role_ids` are checked again on every call (`403 access_denied` once they no longer pass).

```json
{"sub": "12", "character_id": 90000001, "name": "Test Pilot", "admin": false,
 "roles": [{"id": 3, "title": "Member"}, {"id": 7, "title": "SRP Officer"}]}
```

`sub` is the SeAT user id as a string, and stays the same when the main character changes; identify accounts by it. `roles` are the user's SeAT roles in id order, including roles given through squads (SeAT copies those onto the user). `admin` is true for a SeAT administrator, who passes every SeAT permission check whatever their roles. Each application decides from these what the user may do there. Every registered application sees all of the user's roles and their titles, so register only applications you trust with that list.

While someone uses SeAT's "impersonate user" feature, the authorize endpoint sees the impersonated user. Signing in to an application then signs in as that user: userinfo returns their `sub` and roles, and the application records what is done there as theirs. This is intended.

The token endpoint accepts either form of client authentication from RFC 6749 section 2.3.1: HTTP Basic (`client_secret_basic`, with `client_id` and `client_secret` each form-encoded before they are joined), or `client_id` and `client_secret` in the form body (`client_secret_post`, `application/x-www-form-urlencoded`). Sending both is `400 invalid_request`. A failed HTTP Basic attempt gets `401 invalid_client` with `WWW-Authenticate: Basic realm="SeAT"`, and a failed form attempt gets `401 invalid_client`. JSON bodies are refused.

Authorize allows 30 requests a minute for each application and user, so a page that keeps sending the browser to one application cannot use up the user's sign-in to the others. Token and userinfo answer `429` with `Retry-After` when a budget is used up. Requests without valid client credentials or a valid bearer token count per address: 30 a minute for token and 60 for userinfo. Requests with them count per application: 120 a minute for token, and 60 a minute for userinfo for each user. Callers that share an address behind a proxy therefore cannot lock an application out, and one application cannot use up another's budget.

Codes and tokens live only in the SeAT cache (Redis), keyed by their SHA-256. Nothing is written to the database. A code is single-use only on a cache store with an atomic `add` (Redis, as SeAT ships, but not the file store). There are no scopes (`scope` is ignored), no refresh tokens and no OpenID Connect ID token.

#### Registering applications

The applications are listed in one JSON file, named by `CUSTOM_PLUGIN_OAUTH_CLIENTS_FILE` in the SeAT environment. The file holds only the SHA-256 of each secret, never the secret itself:

```json
{"clients": [
  {"client_id": "intel-archive", "name": "Intel Archive",
   "secret_sha256": "<64 lower-case hex characters>",
   "redirect_uris": ["https://intel.nisuwaz.com/auth/callback"]},
  {"client_id": "srp", "name": "SRP",
   "secret_sha256": "<64 lower-case hex characters>",
   "redirect_uris": ["https://srp.nisuwaz.com/auth/callback"],
   "allowed_role_ids": [7]}
]}
```

Make a secret and its hash like this. The secret uses only URL-safe characters, so it needs no encoding in HTTP Basic. Give the secret to the application and put only the hash in the file:

```
SECRET=$(openssl rand -base64 48 | tr '+/' '-_')
printf %s "$SECRET" | sha256sum | cut -d' ' -f1
```

The plugin cannot check how strong a secret is, because the file holds only its hash. Use the command above, not a password someone chose.

Rules for the file. If the file breaks any of them, the whole feature is off and every OAuth address answers 404. Each such request also writes a warning to the SeAT log, with the file path and the kind of problem (for example `client 1 is invalid`, counting from 0), but never a value from the file:

- The file must exist and be readable, be at most 64 KiB of valid JSON, and have exactly one key, `clients`, holding a non-empty list.
- Each application has exactly the keys `client_id`, `name`, `secret_sha256` and `redirect_uris`, plus the optional `allowed_role_ids`. An unknown key, for example a misspelt `allowed_roles`, is an error, so a restriction is never dropped silently.
- `client_id` is 1 to 64 characters of `A-Z a-z 0-9 . _ -`, and is unique in the file. `name` is not empty. `secret_sha256` is 64 lower-case hex characters.
- `redirect_uris` is a non-empty list of distinct addresses. Each one is https (http only for `localhost` and `127.0.0.1`), with a host, no fragment (`#`) and no user information (`user:pass@`). A request must use one of them exactly.
- `allowed_role_ids`, when given, is a list of positive SeAT role ids (`null` is an error, not "no restriction").
- A key repeated inside one object, anywhere in the file, is an error. (JSON readers keep only the last value, which could silently drop a restriction.)

`allowed_role_ids` is optional. Usually leave it out, and let the application decide from `roles` in userinfo. Fill it in only for an application that must keep out everyone without one of those roles, for example to stop outsiders who merely have a SeAT account. With it, a user needs at least one of the listed roles, or must be a SeAT administrator: otherwise authorize sends them back with `access_denied` and userinfo answers `403`. An empty list or a missing key means no restriction.

The file is read and checked again on every request to an OAuth address. A changed file therefore takes effect on the next request without a restart, and removing an application ends its outstanding tokens at once. When the file is a Docker Swarm config or secret, it cannot be changed in place. Create a new config or secret and point the service at it (change the stack file and redeploy, or `docker service update --config-rm <old> --config-add source=<new>,target=<path>`); Swarm then replaces the SeAT containers. For example, with the secret mounted as `/run/secrets/seat_oauth_clients`:

```
CUSTOM_PLUGIN_OAUTH_CLIENTS_FILE=/run/secrets/seat_oauth_clients
```

### Discord link lookup API

`GET /api/v2/custom-plugin/discord-links?discord_id=<Discord user ID>` answers which SeAT account a Discord user is linked to through seat-discord-connector, for bots that hold a SeAT API token. It sits behind SeAT's own API middleware: send the token in `X-Token` (its allowed source address applies) and accept JSON (or send no `Accept` header).

- `200 {"data":[{"user_id":123}]}`, or `{"data":[]}` when the Discord user is not linked. Only the account id is returned.
- `422 {"message":"discord_id must be 1 to 20 digits"}` for a missing or malformed `discord_id`.
- `503 {"message":"seat-connector is not installed"}` when the seat-connector link table does not exist.
- `401` / `406` come from SeAT's API middleware (bad token or address, unsupported `Accept`).
- Any SeAT API token can call it: SeAT tokens have no scopes (and already reach SeAT's own user API), so keep the bot's token as safe as a superuser password.

It reads `seat_connector_users` directly because seat-connector 3.1.2's own `/api/v2/seat-connector/users` returns every field as null. Nothing is written.

### Industry planner API

Three read-only addresses for a production planner that SeAT's own `/api/v2` does not cover. Same middleware as the Discord link lookup above: a SeAT API token in `X-Token` (its allowed source address applies), `Accept: application/json` or no `Accept` header. Any SeAT API token can call them, so keep it as safe as a superuser password. Nothing is written.

`GET /api/v2/custom-plugin/industry/roles/{user id}` returns the corporations the account is CEO or Director of, one line each (CEO wins when both apply):

```json
{"data": {"user_id": 12, "corporations": [
  {"corporation_id": 501, "character_id": 101, "role": "ceo"},
  {"corporation_id": 502, "character_id": 102, "role": "director"}]}}
```

Only characters currently linked to an active account count, in the corporation SeAT's affiliation says they are in. CEO is the corporation sheet's CEO. Director needs both the character's own `Director` role in scope `roles` (not the at-HQ, at-base or elsewhere scopes) and the current corporation's member role list naming the character (type `roles`), which SeAT syncs with a director's token holding `esi-corporations.read_corporation_membership.v1`: the character's own record names no corporation and can outlive a move. A corporation SeAT holds no sheet of is left out. An inactive account gets an empty list, an unknown one `404`. The SeAT `admin` flag and SeAT roles give nothing here. SeAT learns of role and corporation changes only when it next refreshes them. A newly appointed or newly linked Director is recognised only once SeAT has refreshed both the character's and the corporation's roles, which can take an hour or more; after a change of CEO the sheet can name the previous one for up to a day.

`GET /api/v2/custom-plugin/industry/blueprints/{character|corporation}/{id}?page=N` returns that owner's synced blueprints ordered by `item_id`, 1000 a page:

```json
{"data": [{"item_id": 701, "type_id": 46171, "quantity": -1, "runs": -1}],
 "meta": {"owner": {"character": 101}, "current_page": 1, "last_page": 1, "total": 1}}
```

An owner with no blueprints gets one empty page. It does not check who is asking about whom: the caller decides which owners its user may see, for example from the roles address. A `page` that is not a positive number gets `422`.

`GET /api/v2/custom-plugin/industry/locations/{character|corporation}/{id}?page=N` returns all of that owner's synced assets (ships, containers and office folders included) ordered by `item_id`, 1000 a page:

```json
{"data": [{"item_id": 9001, "type_id": 34, "quantity": 5, "location_id": 60003760, "location_type": "station", "location_flag": "Hangar"}],
 "meta": {"owner": {"character": 101}, "current_page": 1, "last_page": 1, "total": 1, "name": "pilot101",
   "assets_at": 1798502400, "jobs_at": null, "locations": [{"id": 60003760, "name": "Jita IV - Moon 4 - Caldari Navy Assembly Plant"}]}}
```

`name` (the owner's, `null` if SeAT has none) and `locations` (the stations and structures the assets sit in directly, by id, only those SeAT has a name for) are on page 1 only. A `location_id` that is another row's `item_id` is inside that item.

`assets_at` and `jobs_at` are the Unix times at which SeAT's last successful asset and industry job runs for that owner started. SeAT keeps no such times, so the plugin records them as the runs finish: both are `null` until the first successful run after this version is installed, and stay `null` if SeAT cannot run that job for the owner. A run SeAT skipped, delayed or that failed changes nothing. SeAT rewrites the assets in place while a run is going on, so pages read then can repeat or miss rows: drop repeats by `item_id`, and read again once `assets_at` moves. The recording hooks Laravel's command bus (`pipeThrough`); another package that replaces the bus pipes would leave the times standing still.

## Installation

Add `goemktg/seat-custom-plugin` to `SEAT_PLUGINS` in the SeAT environment and restart the SeAT containers. Migrations run on start.

## Permissions

- **Hangar Check and Doctrine Fits** (`corporation.doctrine_hangar_view`, per corporation): view Hangar Check and manage the corporation's fits, stagings and required ship counts. Grant it through a SeAT role with a corporation filter.
- **Settings**: superusers only.

## Development

Unit tests cover the framework-free code in `src/Conformance` and `src/Support` (including the OAuth server in `src/Support/OAuth`) and need no SeAT install:

```sh
docker run --rm -v "$PWD":/app -w /app php:8.3-cli php phpunit.phar
```

`phpunit.phar` is PHPUnit 10.5, downloaded separately.

The OAuth endpoints also have a smoke check that boots the real SeAT app (array cache, in-memory sqlite, no network) and drives authorize, token and userinfo through the HTTP kernel:

```sh
docker run --rm --network none -v "$PWD":/plugin:ro --entrypoint php ghcr.io/eveseat/seat:5.0.110 /plugin/tests/Integration/oauth-seat-smoke.php
```

The Discord link lookup API has the same kind of smoke check:

```sh
docker run --rm --network none -v "$PWD":/plugin:ro --entrypoint php ghcr.io/eveseat/seat:5.0.110 /plugin/tests/Integration/discord-links-seat-smoke.php
```

`tests/Integration/hangar-shortfall-smoke.php` checks the Hangar Check shortfall list, the numbers read from ship names, duplicates and the page markup against made-up corporation assets (same command, no network needed).

`tests/Integration/doctrine-gone-smoke.php` checks the same way what a sync does with a doctrine the doctrine site no longer has.

The industry planner API has a smoke check that runs SeAT's own migrations on an empty scratch MySQL or MariaDB and drives the addresses:

```sh
docker network create --internal industry-smoke
docker run -d --rm --name industry-smoke-db --network industry-smoke -e MARIADB_ROOT_PASSWORD=scratch -e MARIADB_DATABASE=seat mariadb:10.11
# once the database accepts connections:
docker run --rm --network industry-smoke -e DB_HOST=industry-smoke-db -e DB_DATABASE=seat -e DB_USERNAME=root -e DB_PASSWORD=scratch \
  -v "$PWD":/plugin:ro --entrypoint php ghcr.io/eveseat/seat:5.0.111 /plugin/tests/Integration/industry-seat-smoke.php
docker stop industry-smoke-db && docker network rm industry-smoke
```
