# Tests

Offline probe scripts. They need no API key, no `.env` and no real network:
each file is a plain PHP script that prints `ok N - label` / `FAIL N - label`
lines, ends with `N checks, M failures`, and exits non-zero on any failure.

## Run

```bash
tests/run-all.sh                    # every probe, one summary line each
php tests/email/mailbox-probes.php  # a single file
```

## Layout

| Directory | Covers |
|---|---|
| `diagnostics/` | PHP diagnostics routing (stderr, vendored deprecations dropped) |
| `dns/` | Record payloads, dump rows, mutation guards |
| `domain/` | Package helpers, move ordering, zone snapshots |
| `email/` | Forward parsing and payloads, update state machine, mailbox helpers, password generator |
| `email/mailbox-script-probes.php` | The two mailbox scripts run end to end against a local fake 20i API (`email/fixtures/`, `php -S` on 127.0.0.1) |

## Writing a probe

Copy the `check()` / `checkSame()` / `checkThrows()` helpers from
`tests/email/mailbox-probes.php`, `require_once` the library file under
test, and exit with `$failures === 0 ? 0 : 1`. Never call the real API:
inject callables, or use the fake server pattern in
`mailbox-script-probes.php`. Use synthetic data only.
