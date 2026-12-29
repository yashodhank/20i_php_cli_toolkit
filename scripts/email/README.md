# `scripts/email`

## Overview

The `scripts/email` directory contains command-line tools for managing
20i email forwarders and mailbox passwords. All commands run on the shared bootstrap
(`lib/bootstrap.php` + `.env`), use the shared exit codes from
`lib/cli.php`, and route every payload through the pure helpers in
`lib/email.php`.

Shared behavior:

- **Exit codes:** `0` success (including skips), `1` fatal error before
  any mutation, `2` operator declined the batch confirmation, `3` one or
  more items failed. The read-only lister uses `0/1/3`.
- **Flags:** `--dry-run` (full preflight, `WOULD ...` lines, zero
  mutation), `--yes`/`-y` (bypass the confirmation prompt shown for 10+
  eligible items), `--skip` (tolerate the documented per-command
  skippable condition), `--help`/`-h` (works without an API key).
- **Batch input:** every command accepts stdin lines; blank lines and
  `#` comments are ignored; duplicates are removed preserving order.
- **Efficiency:** one `GET /package` snapshot per run and one
  `GET /package/{id}/allMailForwarders` per package.
- **Out of scope (refused loudly):** catch-all forwards (empty local
  part) and wildcard subjects (`*`). The forward tools never touch
  mailbox configuration. Mailbox creation, deletion and quota changes
  are not implemented; see `list-mailboxes.php` and
  `reset-mailbox-password.php` below for what is.

## Commands

### `create-forward.php`

```
create-forward.php [--dry-run] [--yes] [--skip] <local@domain> <remote@dest>
create-forward.php [--dry-run] [--yes] [--skip] < forwards.txt   # lines: <from> <to>
```

Creates email forwards. Idempotent with `--skip`: an identical existing
forward is skipped; without `--skip` it is a per-item failure. The
create payload (`{"new":{"forward":{"local":...,"remote":...}}}` POSTed
to `/package/{id}/email/{domain}`) is proven live.

### `list-forwards.php`

```
list-forwards.php <package-domain> [<package-domain> ...]
list-forwards.php < domains.txt
```

Read-only. Prints one JSON object per domain (JSON Lines) on stdout:

```json
{"domain":"example.com","ok":true,"packageId":"123",
 "forwarders":[{"id":42,"local":"info","remote":"team@example.net"}],
 "errors":{}}
```

Progress goes to stderr; PHP notices from the vendored REST client are
routed to stderr so the JSON stream stays clean. A swallowed API 404
(the client returns `null`) is reported as a failure — never as an
empty forwarder list.

### `list-mailboxes.php`

```
list-mailboxes.php <package-domain> [<package-domain> ...]
list-mailboxes.php < domains.txt
```

Read-only. One JSON object per domain (JSON Lines) on stdout, from
`GET /package/{id}/email/{domain}/mailbox` (one call per domain):

```json
{"domain":"example.com","ok":true,"packageId":"123",
 "mailboxes":[{"id":"m42","local":"info","email":"info@example.com",
  "enabled":true,"lastPasswordChange":"2026-12-29 14:30:29.000000",
  "quotaMB":10240,"usageMB":12.5,"receive":true,"send":true,
  "serviceLevel":"..."}],
 "errors":{}}
```

The API never returns passwords. Failures (unknown domain, API error,
swallowed 404) are `ok:false` rows and exit `3`.

### `reset-mailbox-password.php`

```
reset-mailbox-password.php [--dry-run] [--yes] [--credentials-file P]
    [--print-credentials] [--format jsonl|whatsapp] <local@domain> [<password>]
reset-mailbox-password.php [options] < mailboxes.txt   # lines: <local@domain> [<password>]
```

Resets mailbox passwords with
`POST /package/{id}/email/{domain}` and
`{"update":{"<mailboxId>":{"password":"..."}}}` (live-proven; not
documented in the bundled apib). The API's reply carries no evidence of
success, so every reset is verified by re-listing: the mailbox's
`lastPasswordChange` must move. An update the API accepts but ignores is
a failure (`status":"unverified"`), and no credential is written for it.
If a reset is unverified the password may have changed: run that mailbox
again to set a known one.

- **Passwords.** With no password on the line a strong one is generated
  (20 characters: letters and digits without `0 O 1 l I`, plus exactly
  one of `@ # % !`, never first or last; no `* _ ~` backtick or space), so
  it survives copy and paste from WhatsApp. A supplied password must be
  12-128 printable ASCII characters with no spaces. Prefer stdin: command
  line arguments are visible in the process list.
- **Credentials never reach logs.** Generated passwords need a sink:
  `--credentials-file P` (created mode `0600`, exclusive create, never
  overwrites) and/or `--print-credentials` (stdout carries credentials
  only; status stays on stderr). A run that would generate passwords with
  no sink is refused before any change. The file is opened before the
  first reset, and each credential is written the moment its reset
  verifies. Passwords are never written to stderr or the status rows, and
  API error detail is redacted.
- **`--format whatsapp`** prints the address on one line, the password
  alone on the next, and a blank line between entries, with no markdown:

  ```
  info@example.com
  Kp7mXw4QzRt9@bNvc3Fh

  sales@example.com
  Zt8vNs2DqYh5#wRmp6Ek
  ```

  `--format jsonl` (default) writes `{"email":"...","password":"..."}`.
- **Status rows** (stdout unless `--print-credentials`):
  `{"email":"info@example.com","ok":true,"status":"reset","packageId":"123","mailboxId":"m42"}`;
  statuses are `reset`, `would-reset`, `unverified`, `failed`, `error`.
- Confirmation is asked for batches of 10 or more unless `--yes`.
  Exit codes: `0` all reset, `1` usage/validation before any change, `2`
  declined, `3` one or more failed. Two resets of one mailbox within the
  same second can read as unverified (`lastPasswordChange` has 1 s
  resolution).

### `delete-forward.php`

```
delete-forward.php [--dry-run] [--yes] [--skip] <local@domain> [<remote@dest>]
delete-forward.php [--dry-run] [--yes] [--skip] < forwards.txt
```

Deletes forwards, resolving them by listing the package's forwarders
and matching on the local part (plus destination when given). If a
source forwards to several destinations, the destination argument is
required — the item fails loudly rather than guessing. Missing forwards
are per-item failures unless `--skip`. Every delete is verified by
re-listing; an accepted-but-unapplied delete is a failure.

### `update-forward.php`

```
update-forward.php [--dry-run] [--yes] <local@domain> <old-remote> <new-remote>
update-forward.php [--dry-run] [--yes] < updates.txt
```

Changes a forward's destination with a frozen safety ordering:

1. create the new destination,
2. verify it by re-listing,
3. delete the old destination (and verify the deletion).

A failure after a successful create leaves **both** destinations active;
the item is reported as `NEEDS MANUAL DELETE (old destination)` and the
run exits `3`. The new destination is never rolled back. If the new
destination already exists and the old one is already gone, the item is
`UNCHANGED` and counts as success.

## CONFIRM-LIVE gate

The delete payload shape is inferred, not yet proven live (contract
`docs/contracts/lifecycle-expansion-contract.md` §2.3). It lives in
exactly one function — `buildDeleteForwardPayload()` in `lib/email.php`
— with the candidate shapes documented inline, and must be confirmed
against an operator-named test domain during integration verification
before merge. Because every delete is verified by re-listing, a wrong
payload surfaces as a loud failure, not silent success.

## Tests

Offline, no real network, no `.env`:

```
php tests/email/forward-probes.php
php tests/email/update-state-machine-probes.php
php tests/email/mailbox-probes.php
php tests/email/mailbox-script-probes.php   # runs the scripts against a local fake API
```

## Design Goals

- Safe automation (verify-after-write, frozen orderings, loud refusals)
- Deterministic CLI behavior and shared exit codes
- Minimal dependencies
- Reusable libraries (`lib/email.php`)

## Future Work

- Mailbox create, delete, quota and enable/disable (payload shapes need a
  supervised live smoke test first)
- Live confirmation and, if needed, correction of the delete payload
