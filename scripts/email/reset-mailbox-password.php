#!/usr/bin/env php
<?php
/**
 * Reset mailbox passwords on 20i packages, one or many, with a verified
 * outcome and credentials that never touch the logs.
 *
 * This file is part of a software project licensed under the
 * GNU General Public License v3.0.
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE. See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with this program. If not, see <https://www.gnu.org/licenses/>.
 */

declare(strict_types=1);

// stdout may carry credentials; PHP diagnostics must go to stderr.
require_once __DIR__ . '/../../lib/diagnostics.php';
\SoftwareWrap\TwentyI\Diagnostics\install();

require_once __DIR__ . '/../../lib/cli.php';
require_once __DIR__ . '/../../lib/package.php';
require_once __DIR__ . '/../../lib/email.php';

use function SoftwareWrap\TwentyI\Cli\confirm;
use function SoftwareWrap\TwentyI\Cli\fail;
use function SoftwareWrap\TwentyI\Cli\readLinesFromStdin;
use function SoftwareWrap\TwentyI\Cli\sanitizeApiError;
use function SoftwareWrap\TwentyI\Email\assertUsableMailboxPassword;
use function SoftwareWrap\TwentyI\Email\findMailbox;
use function SoftwareWrap\TwentyI\Email\formatCredential;
use function SoftwareWrap\TwentyI\Email\generateMailboxPassword;
use function SoftwareWrap\TwentyI\Email\listMailboxes;
use function SoftwareWrap\TwentyI\Email\parseMailboxSpec;
use function SoftwareWrap\TwentyI\Email\setMailboxPassword;
use function SoftwareWrap\TwentyI\Email\verifyMailboxPasswordChanged;
use function SoftwareWrap\TwentyI\findPackageByDomain;
use function SoftwareWrap\TwentyI\getPackageId;
use function SoftwareWrap\TwentyI\getPackages;

use const SoftwareWrap\TwentyI\Cli\EXIT_CANCELLED;
use const SoftwareWrap\TwentyI\Cli\EXIT_ERROR;
use const SoftwareWrap\TwentyI\Cli\EXIT_PARTIAL_FAILURE;
use const SoftwareWrap\TwentyI\Cli\EXIT_SUCCESS;

const CONFIRMATION_THRESHOLD = 10;

/**
 * Display usage information.
 */
function usage(int $exitCode = EXIT_SUCCESS): void
{
    $script = basename($_SERVER['argv'][0]);
    $stream = $exitCode === EXIT_SUCCESS ? STDOUT : STDERR;

    fwrite($stream, <<<EOT
Usage:
  {$script} [options] <local@domain> [<password>]
  {$script} [options] < mailboxes.txt

Options:
  --dry-run              Resolve the mailboxes that would be reset and make
                         no changes. No passwords are generated.
  --yes, -y              Skip the confirmation prompt for a batch of 10 or
                         more mailboxes.
  --credentials-file P   Write the new credentials to file P. The file is
                         created with mode 0600 and the command refuses to
                         overwrite an existing file.
  --print-credentials    Write the new credentials to stdout instead of the
                         status rows. Progress stays on stderr.
  --format STYLE         Credential layout: "jsonl" (default; one
                         {"email","password"} object per line) or
                         "whatsapp" (the address on one line, the password
                         alone on the next, a blank line between entries,
                         no markdown, ready to paste into a chat).
  --help, -h             Display this help text.

Standard input lines contain '<local@domain>' or '<local@domain> <password>'.
Blank lines and lines beginning with # are ignored. When no password is
given, a strong one is generated: letters and digits without the look-alikes
0 O 1 l I, plus one of @ # % !, 20 characters. A supplied password must be
12-128 printable ASCII characters with no spaces. Prefer stdin over the
command line for supplied passwords: arguments are visible to other users
in the process list.

Generated passwords must be collected, so a run that generates any needs
--credentials-file or --print-credentials. Passwords are never written to
stderr or to the status rows.

Each reset is verified by re-listing the domain's mailboxes: the mailbox's
lastPasswordChange must move. The API's own reply carries no evidence, so
an update that the API accepts but does not apply is reported as a
failure. A credential is only written for a verified reset. If a reset is
reported as unverified the password may have changed; run the command again
for that mailbox to set a known one.

Status rows (stdout unless --print-credentials), JSON Lines:
  {"email":"info@example.com","ok":true,"status":"reset",
   "packageId":"123","mailboxId":"m42"}

Exit status:
  0  Every requested mailbox was reset (or would be, with --dry-run)
  1  Usage, validation, or configuration error before any change
  2  Operator declined the batch confirmation
  3  One or more mailboxes failed

EOT
    );

    exit($exitCode);
}

/**
 * Remove a secret from text before it is shown.
 */
function redact(string $text, string $secret): string
{
    return $secret === '' ? $text : str_replace($secret, '[redacted]', $text);
}

/**
 * Print one status row on the machine-readable stream.
 *
 * @param array<string,mixed> $row
 */
function emitStatus(bool $enabled, array $row): void
{
    if (!$enabled) {
        return;
    }

    $encoded = json_encode($row, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    echo ($encoded === false ? '{"ok":false,"status":"encode-failed"}' : $encoded) . "\n";
}

/*
 * Parse command-line options and positional arguments. --help is handled
 * before the bootstrap loads so no API key is required to read the docs.
 */
$dryRun = false;
$assumeYes = false;
$printCredentials = false;
$credentialsPath = null;
$style = 'jsonl';
$arguments = [];

for ($index = 1; $index < $argc; $index++) {
    $argument = $argv[$index];
    $value = null;

    if (strpos($argument, '--') === 0 && strpos($argument, '=') !== false) {
        [$argument, $value] = explode('=', $argument, 2);
    }

    if ($argument === '--help' || $argument === '-h') {
        usage(EXIT_SUCCESS);
    } elseif ($argument === '--dry-run') {
        $dryRun = true;
    } elseif ($argument === '--yes' || $argument === '-y') {
        $assumeYes = true;
    } elseif ($argument === '--print-credentials') {
        $printCredentials = true;
    } elseif ($argument === '--credentials-file' || $argument === '--format') {
        if ($value === null) {
            $index++;
            $value = $argv[$index] ?? '';
        }

        if ($value === '') {
            fail("Option '{$argument}' needs a value.");
        }

        if ($argument === '--format') {
            $style = $value;
        } else {
            $credentialsPath = $value;
        }
    } elseif (strpos($argument, '-') === 0) {
        fail("Unknown option '{$argument}'.");
    } else {
        $arguments[] = $argv[$index];
    }
}

if ($style !== 'jsonl' && $style !== 'whatsapp') {
    fail("Unknown --format '{$style}': use jsonl or whatsapp.");
}

if (count($arguments) === 0) {
    $requestLines = readLinesFromStdin();
} elseif (count($arguments) <= 2) {
    $requestLines = [implode(' ', $arguments)];
} else {
    usage(EXIT_ERROR);
}

if ($requestLines === []) {
    fail('No mailboxes were provided.');
}

/*
 * Validate every request up front so invalid input aborts before any
 * mutation, then dedupe while preserving order.
 */
$items = [];
$generatedCount = 0;

foreach ($requestLines as $line) {
    $parts = preg_split('/\s+/', trim($line));

    if (!is_array($parts) || count($parts) < 1 || count($parts) > 2) {
        // The line is not echoed: it may hold a password.
        fail("Invalid input line: expected '<local@domain> [<password>]'.");
    }

    try {
        $subject = parseMailboxSpec($parts[0]);
        $supplied = $parts[1] ?? null;

        if ($supplied !== null) {
            assertUsableMailboxPassword($supplied);
        }
    } catch (Throwable $exception) {
        fail($exception->getMessage());
        exit(EXIT_ERROR); // Unreachable; keeps static analysis honest.
    }

    $email = $subject['local'] . '@' . $subject['domain'];

    if (isset($items[$email])) {
        if ($items[$email]['password'] !== $supplied) {
            fail("Mailbox '{$email}' is listed twice with different passwords.");
        }

        continue;
    }

    if ($supplied === null) {
        $generatedCount++;
    }

    $items[$email] = [
        'email' => $email,
        'local' => $subject['local'],
        'domain' => $subject['domain'],
        'password' => $supplied,
    ];
}

$items = array_values($items);

if (!$dryRun && $generatedCount > 0 && $credentialsPath === null && !$printCredentials) {
    fail(
        "{$generatedCount} password(s) would be generated but nowhere is set "
        . 'to receive them. Add --credentials-file <path> or '
        . '--print-credentials, or supply the passwords.'
    );
}

/*
 * Open the credentials file before touching the API: a mailbox must
 * never be reset when its new password cannot be recorded.
 */
$credentialsHandle = null;

if (!$dryRun && $credentialsPath !== null) {
    $previousUmask = umask(0077);
    $credentialsHandle = @fopen($credentialsPath, 'x');
    umask($previousUmask);

    if ($credentialsHandle === false) {
        fail(
            "Cannot create credentials file '{$credentialsPath}' (it may "
            . 'already exist, or the directory is missing or not writable). '
            . 'Existing files are never overwritten.'
        );
        exit(EXIT_ERROR); // Unreachable.
    }

    chmod($credentialsPath, 0600);

    // An empty file left by an aborted run would block the retry ('x' mode).
    register_shutdown_function(static function () use ($credentialsPath): void {
        clearstatcache(true, $credentialsPath);

        if (is_file($credentialsPath) && filesize($credentialsPath) === 0) {
            @unlink($credentialsPath);
        }
    });
}

$statusToStdout = !$printCredentials;

try {
    require_once __DIR__ . '/../../lib/bootstrap.php';

    $servicesApi = new \TwentyI\API\Services($api_key);
    $packages = getPackages($servicesApi);

    $packageIdByDomain = [];
    $mailboxCache = [];
    $mailboxCacheError = [];
    $toReset = [];
    $preflightErrors = [];

    foreach ($items as $item) {
        $domain = $item['domain'];

        if (!array_key_exists($domain, $packageIdByDomain)) {
            $package = findPackageByDomain($packages, $domain);
            $packageIdByDomain[$domain] = $package === null
                ? null
                : getPackageId($package);
        }

        $packageId = $packageIdByDomain[$domain];

        if ($packageId === null) {
            $preflightErrors[$item['email']] = "no package contains '{$domain}'";
            continue;
        }

        if (!isset($mailboxCache[$domain]) && !isset($mailboxCacheError[$domain])) {
            try {
                $mailboxCache[$domain] = listMailboxes($servicesApi, $packageId, $domain);
            } catch (Throwable $exception) {
                $mailboxCacheError[$domain] = sanitizeApiError($exception);
            }
        }

        if (isset($mailboxCacheError[$domain])) {
            $preflightErrors[$item['email']] =
                'mailboxes could not be listed: ' . $mailboxCacheError[$domain];
            continue;
        }

        $mailbox = findMailbox($mailboxCache[$domain], $item['local']);

        if ($mailbox === null) {
            $preflightErrors[$item['email']] = 'no such mailbox';
            continue;
        }

        $item['packageId'] = $packageId;
        $item['mailboxId'] = $mailbox['id'];
        $item['before'] = $mailbox['lastPasswordChange'];
        $toReset[] = $item;
    }

    fwrite(STDERR, 'Requested mailboxes: ' . count($items) . "\n");
    fwrite(STDERR, 'Mailboxes to reset: ' . count($toReset) . "\n");

    if ($dryRun) {
        $total = count($toReset);

        foreach ($toReset as $offset => $item) {
            $position = $offset + 1;
            fwrite(STDERR, "[{$position}/{$total}] {$item['email']} ({$item['mailboxId']}) ... WOULD RESET\n");
            emitStatus($statusToStdout, [
                'email' => $item['email'],
                'ok' => true,
                'status' => 'would-reset',
                'packageId' => $item['packageId'],
                'mailboxId' => $item['mailboxId'],
            ]);
        }

        foreach ($preflightErrors as $email => $reason) {
            fwrite(STDERR, "  {$email} ... ERROR: {$reason}\n");
            emitStatus($statusToStdout, [
                'email' => $email,
                'ok' => false,
                'status' => 'error',
                'error' => $reason,
            ]);
        }

        fwrite(STDERR, "\nDry run complete. No changes were made.\n");
        exit($preflightErrors === [] ? EXIT_SUCCESS : EXIT_PARTIAL_FAILURE);
    }

    if (
        count($toReset) >= CONFIRMATION_THRESHOLD
        && !$assumeYes
        && !confirm(
            "\nThis will reset " . count($toReset)
            . ' mailbox passwords and lock out their current users. '
            . 'Continue? [y/N] '
        )
    ) {
        fwrite(STDERR, "\nOperation cancelled. No changes were made.\n");
        exit(EXIT_CANCELLED);
    }

    foreach ($preflightErrors as $email => $reason) {
        emitStatus($statusToStdout, [
            'email' => $email,
            'ok' => false,
            'status' => 'error',
            'error' => $reason,
        ]);
    }

    $failureCount = count($preflightErrors);
    $successCount = 0;
    $total = count($toReset);
    $firstFile = true;
    $firstStdout = true;

    foreach ($toReset as $offset => $item) {
        $position = $offset + 1;
        $password = $item['password'] ?? generateMailboxPassword();
        $status = 'reset';
        $error = null;
        $applied = false;

        fwrite(STDERR, "[{$position}/{$total}] {$item['email']} ... ");

        $fetch = static function () use ($servicesApi, $item): array {
            return listMailboxes($servicesApi, $item['packageId'], $item['domain']);
        };

        try {
            setMailboxPassword(
                $servicesApi,
                $item['packageId'],
                $item['domain'],
                $item['mailboxId'],
                $password
            );
            $attempts = 3;
        } catch (Throwable $exception) {
            $error = redact(sanitizeApiError($exception), $password);
            fwrite(
                STDERR,
                "\n[php] api detail: " . redact($exception->getMessage(), $password) . "\n"
            );
            // The call may still have landed (timeout after send): look once.
            $attempts = 1;
            $status = 'failed';
        }

        try {
            $applied = verifyMailboxPasswordChanged(
                $fetch,
                $item['mailboxId'],
                $item['before'],
                $attempts
            );
        } catch (Throwable $exception) {
            $applied = false;
        }

        if (!$applied) {
            $failureCount++;

            if ($status === 'reset') {
                $status = 'unverified';
                $error = 'the API accepted the update but lastPasswordChange '
                    . 'did not move; the password may or may not have '
                    . 'changed. Run this mailbox again to set a known one.';
            }

            fwrite(STDERR, strtoupper($status) . "\n");
            emitStatus($statusToStdout, [
                'email' => $item['email'],
                'ok' => false,
                'status' => $status,
                'packageId' => $item['packageId'],
                'mailboxId' => $item['mailboxId'],
                'error' => $error,
            ]);

            continue;
        }

        /*
         * Record the credential before anything else: the password has
         * changed, so losing it now would lock the mailbox out.
         */
        $recorded = true;

        if ($credentialsHandle !== null) {
            $written = fwrite(
                $credentialsHandle,
                formatCredential($style, $item['email'], $password, $firstFile)
            );
            $recorded = $written !== false && fflush($credentialsHandle);
            $firstFile = false;
        }

        if ($printCredentials) {
            echo formatCredential($style, $item['email'], $password, $firstStdout);
            fflush(STDOUT);
            $firstStdout = false;
        }

        if (!$recorded) {
            $failureCount++;
            fwrite(STDERR, "CREDENTIAL NOT RECORDED\n");
            emitStatus($statusToStdout, [
                'email' => $item['email'],
                'ok' => false,
                'status' => 'credential-lost',
                'packageId' => $item['packageId'],
                'mailboxId' => $item['mailboxId'],
                'error' => 'the password changed but could not be written to '
                    . 'the credentials file; run this mailbox again.',
            ]);
            fwrite(STDERR, "Stopping: the credentials file is not writable.\n");
            break;
        }

        $successCount++;
        fwrite(STDERR, $error === null ? "OK\n" : "OK (API reported an error, change confirmed)\n");
        emitStatus($statusToStdout, [
            'email' => $item['email'],
            'ok' => true,
            'status' => 'reset',
            'packageId' => $item['packageId'],
            'mailboxId' => $item['mailboxId'],
        ]);
    }

    if ($credentialsHandle !== null) {
        fclose($credentialsHandle);
        fwrite(STDERR, "Credentials written to {$credentialsPath} (mode 0600).\n");
    }

    fwrite(
        STDERR,
        "\nReset complete: {$successCount} ok, {$failureCount} failed\n"
    );

    exit($failureCount === 0 ? EXIT_SUCCESS : EXIT_PARTIAL_FAILURE);
} catch (Throwable $exception) {
    fail($exception->getMessage());
}
