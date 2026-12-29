# Plan: mailbox management, PHP 8.5+ diagnostics, audit

Branch: `feat/email-mailboxes` (from `origin/main`). Date: 2026-12-29.
Rule for this work: no mutating call against the live API; tests are offline;
read-only live calls (list) are allowed. No API key, `.env` content or
credentials in the repo, logs or this file.

## A. Is there a newer 20i API spec than `docs/20i.apib`?

- [x] Try to read the official spec (`my.20i.com/reseller/apiDoc`,
      `.../apiDoc.apib`, `api.20i.com`). Result: all three need a logged-in
      My20i session or an API key (login redirect / 401). No unauthenticated
      copy exists, so the spec could not be diffed directly.
- [x] Check public announcements instead. Findings:
  - 2026-04-16 WordPress Blueprints in the Reseller API: already in the
    bundled apib (`/wordpress_blueprint`).
  - 2026-05-01 docs reorganised (Website Turbo and WordPress categories):
    already reflected (`addWebsiteTurboCredits`, WordPress endpoints).
  - 2026-11-25 (20i LinkedIn): NEW StackCP ticket-reply endpoints in the
    Reseller API. The bundled apib has no "ticket" endpoint at all, so the
    bundled apib is older than the live docs. Endpoint paths and payloads are
    not public; not guessing them.
  - Upstream PHP client (`LunarDevelopment/20iRestModule`) HEAD equals our
    pinned submodule commit; no upstream fix for the PHP 8.5 deprecations.
- [ ] Follow-up for the operator: export the apib from My20i (Manage Reseller >
      API > View Documentation), drop it over `docs/20i.apib`, then run
      `python3 tools/generate-api-reference.py` and refresh the counts in
      `docs/api-coverage.md`.
- [x] Also noted: the mailbox password change endpoint
      (`POST /package/{id}/email/{domain}` with `{"update":{id:{"password":..}}}`)
      is not documented in the apib (the POST section only lists `result`/`name`
      attributes). The shape is live-proven, so it is documented here and in
      the code from evidence, not from the spec.

## B. Baseline and bugs / flaws in the current code

Baseline test run on `origin/main` (php 8.6.1): 7 files, 321 checks, 0
failures (dns/dump 53, dns/mutation 85, domain/move-ordering 23,
domain/package-helpers 59, domain/snapshot 28, email/forward 57,
email/update-state-machine 16). There is no test runner and no CI.

- [x] B1 (fixed): vendored-client deprecations on PHP 8.4/8.5+ (implicit nullable
      `$scopes`, `curl_close()`) print to STDOUT in every script that does not
      install its own handler (10 of 12 scripts), corrupting piped output.
      Reproduced here: `Deprecated: ...Authentication.php on line 61` on
      stdout. Fix without touching the submodule: `lib/diagnostics.php`,
      installed first thing by `lib/bootstrap.php`. It drops deprecations
      whose file is under `lib/20i-api-modules/` and routes everything else to
      stderr.
- [x] B2 (fixed): `emitForwarderLine()` and `Cli\emitDomainLine()` duplicate the
      same encode-with-degrade logic; a third copy would be needed for
      mailboxes. Factor the email one into a keyed helper (behavior unchanged,
      covered by existing tests).
- [ ] B3 (note, not fixed): `lib/env.php` does not strip quotes or inline
      comments, so `API_KEY="abc"` keeps the quotes and fails as a 401.
- [ ] B4 (note, not fixed): `lib/config.php` throws an uncaught
      `RuntimeException` when `API_KEY` is missing; scripts that `require`
      bootstrap outside a `try` (e.g. `dump-records.php`) die with a PHP stack
      trace instead of `Error: ...` and exit 255.
- [x] B5 (fixed): `tests/README.md` described files that do not exist
      (`test-create-forward.php`, API key needed). Real tests are offline
      probes. Added `tests/run-all.sh` and rewrote the README.
- [ ] B6 (note): vendored REST client swallows HTTP 404 into `null` via
      `trigger_error`; the toolkit already guards this in `assertApiResponse()`
      for email. The DNS and package paths should be audited for the same
      null-as-empty hazard.
- [ ] B7 (note): the vendored client leaks the curl handle on HTTP 4xx/5xx
      (`curl_close()` is skipped on the exception path). Harmless in a CLI.
- [ ] B8 (note): `isValidDomain()` rejects Unicode (IDN) domains; operators
      must pass punycode.

## C. Business-use additions, highest value first

1. [~] Mailbox lifecycle (this PR delivers list + password reset):
   - list-mailboxes, reset-mailbox-password (this PR)
   - create-mailbox, delete-mailbox, set-mailbox-quota, enable/disable
     (payload shapes not yet proven live; need a supervised smoke test)
2. [ ] Portfolio mailbox usage report: all packages, mailboxes over 80/90%
   of quota, stale `lastPasswordChange` (supports offboarding and capacity
   upsell via the mailbox quota add-on endpoints).
3. [ ] Read-only portfolio inventory: packages, domains, expiry and renewal
   dates, SSL expiry, so renewals are billed before they lapse.
4. [ ] Offboarding bundle: disable mailbox, add forward, set autoresponder.
5. [ ] Package-level audit/export (JSON Lines) for WHMCS reconciliation.
6. [ ] Ticket-reply endpoints once the new spec is imported (A).
7. [~] Test runner script done (`tests/run-all.sh`); CI workflow still to do
   (needs submodule checkout).

## D. Implementation checklist (this PR)

- [x] Branch `feat/email-mailboxes` off `origin/main` in a separate worktree
      (the primary checkout has unrelated uncommitted work; not touched).
- [x] Commit 1: `docs: add plan` (this file).
- [x] Commit 2: `fix(bootstrap)`: `lib/diagnostics.php` + bootstrap hook + tests.
- [x] Commit 3: `refactor(email)`: keyed JSON-line encoder helper.
- [x] Commit 4: `feat(email)`: mailbox helpers in `lib/email.php` (list/parse,
      payload builder, password generator, verification) + offline tests.
- [x] Commit 5: `feat(email)`: `scripts/email/list-mailboxes.php`.
- [x] Commit 6: `feat(email)`: `scripts/email/reset-mailbox-password.php`
      (stdin batch, `--dry-run`, `--yes`, generated passwords, 0600
      credentials file, WhatsApp-safe output, `lastPasswordChange` verify).
- [x] Commit 7: docs (email README, handbook, api-coverage, tests README).
- [x] Verify: all test files green; `--help`/`--dry-run` smoke; live read-only
      `list-mailboxes` only.
- [ ] Push, PR into `main` (no `dev` branch exists). Do not merge.

### Password rules (operator requirement)

Generated passwords must survive copy/paste from WhatsApp: letters and digits
plus at most one of `@ # % !`; never `* _ ~` backtick or space; no look-alikes
`0 O 1 l I`. The `--whatsapp` style output prints `email` on one line and the
password alone on the next, no markdown. Test asserts the charset.

## Review

**Delivered**
- `lib/diagnostics.php` + bootstrap hook: vendored PHP 8.4/8.5 deprecations
  no longer reach stdout; submodule untouched. Upstream has no fix.
- `lib/email.php`: mailbox listing/parse, update-password payload,
  `lastPasswordChange` verification, WhatsApp-safe password generator,
  credential formatters; `emitListLine()` shared encoder.
- `scripts/email/list-mailboxes.php`, `scripts/email/reset-mailbox-password.php`.
- Tests: 426 checks in 10 files, all green (baseline 321 in 7). New:
  diagnostics 8, mailbox helpers 56 (incl. 2000-password charset check),
  end-to-end scripts against a local fake API 41. `tests/run-all.sh`.
- Live, read-only only: `list-mailboxes.php` and `reset-mailbox-password.php
  --dry-run` against one real package. No POST was sent live.

**Not done / follow-ups**
- Newer 20i spec not obtained (login-gated); ticket-reply endpoints unknown.
- Mailbox create/delete/quota/enable-disable (shapes unproven).
- B3, B4, B6, B7, B8 left as notes; C2-C6 not started; no CI workflow.
- The reset POST shape was proven live by the operator earlier; this PR never
  exercised it against the live API, only the offline fake.
- The primary checkout has uncommitted egress wiring in `lib/bootstrap.php`;
  this PR also edits `bootstrap.php` (adds 4 lines at the top), so expect a
  trivial textual conflict when that work is committed.
