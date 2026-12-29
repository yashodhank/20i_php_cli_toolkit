#!/usr/bin/env php
<?php
/**
 * Read-only mailbox dump: print the mailboxes configured for domains
 * attached to 20i packages, one JSON object per domain.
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

// stdout carries JSON Lines; PHP diagnostics must go to stderr.
require_once __DIR__ . '/../../lib/diagnostics.php';
\SoftwareWrap\TwentyI\Diagnostics\install();

require_once __DIR__ . '/../../lib/cli.php';
require_once __DIR__ . '/../../lib/package.php';
require_once __DIR__ . '/../../lib/email.php';

use function SoftwareWrap\TwentyI\Cli\fail;
use function SoftwareWrap\TwentyI\Cli\readLinesFromStdin;
use function SoftwareWrap\TwentyI\Cli\sanitizeApiError;
use function SoftwareWrap\TwentyI\Email\emitListLine;
use function SoftwareWrap\TwentyI\Email\listMailboxes;
use function SoftwareWrap\TwentyI\findPackageByDomain;
use function SoftwareWrap\TwentyI\getPackageId;
use function SoftwareWrap\TwentyI\getPackages;
use function SoftwareWrap\TwentyI\isValidDomain;
use function SoftwareWrap\TwentyI\normalizeDomain;

use const SoftwareWrap\TwentyI\Cli\EXIT_PARTIAL_FAILURE;
use const SoftwareWrap\TwentyI\Cli\EXIT_SUCCESS;

/**
 * Display usage information.
 */
function usage(int $exitCode = EXIT_SUCCESS): void
{
    $script = basename($_SERVER['argv'][0]);
    $stream = $exitCode === EXIT_SUCCESS ? STDOUT : STDERR;

    fwrite($stream, <<<EOT
Usage:
  {$script} <package-domain> [<package-domain> ...]
  {$script} < domains.txt

Read-only. No package or email state is modified.

Options:
  --help, -h  Display this help text.

Each domain must be attached to a hosting package visible to the API
key. The package list is fetched once per run and the mailbox list once
per domain (GET /package/{id}/email/{domain}/mailbox).

Output:
  One JSON object per domain on stdout (JSON Lines):
  {"domain":"example.com","ok":true,"packageId":"123",
   "mailboxes":[{"id":"m42","local":"info","email":"info@example.com",
   "enabled":true,"lastPasswordChange":"...","quotaMB":2048,
   "usageMB":12.5,"receive":true,"send":true,"serviceLevel":"..."}],
   "errors":{}}
  On failure, ok is false and "errors" carries the reason. A swallowed
  API 404 (the REST client returns null) is reported as a failure, never
  as an empty mailbox list. Progress is written to stderr. No password
  or password hash is ever returned by the API or printed.

Exit status:
  0  All domains answered
  1  Usage, validation, or configuration error
  3  One or more domains failed

EOT
    );

    exit($exitCode);
}

/*
 * Parse options and positional arguments. --help is handled before the
 * bootstrap loads so no API key is required to read the docs.
 */
$arguments = [];

for ($index = 1; $index < $argc; $index++) {
    $argument = $argv[$index];

    if ($argument === '--help' || $argument === '-h') {
        usage(EXIT_SUCCESS);
    }

    if (strpos($argument, '-') === 0) {
        fail("Unknown option '{$argument}'.");
    }

    $arguments[] = $argument;
}

if ($arguments === []) {
    $arguments = readLinesFromStdin();
}

if ($arguments === []) {
    fail('No domains were provided.');
}

$uniqueDomains = [];

foreach ($arguments as $domain) {
    $domain = normalizeDomain($domain);

    if (!isValidDomain($domain)) {
        fail("Invalid domain '{$domain}'.");
    }

    $uniqueDomains[$domain] = true;
}

$requestedDomains = array_keys($uniqueDomains);

try {
    require_once __DIR__ . '/../../lib/bootstrap.php';

    $servicesApi = new \TwentyI\API\Services($api_key);
    $packages = getPackages($servicesApi);

    $failureCount = 0;
    $position = 0;
    $total = count($requestedDomains);

    foreach ($requestedDomains as $domain) {
        $position++;

        fwrite(STDERR, "[{$position}/{$total}] {$domain} ... ");
        fflush(STDERR);

        $package = findPackageByDomain($packages, $domain);

        if ($package === null) {
            $failureCount++;
            fwrite(STDERR, "ERROR\n");

            emitListLine([
                'domain' => $domain,
                'ok' => false,
                'packageId' => null,
                'mailboxes' => [],
                'errors' => ['package' => "no package contains '{$domain}'"],
            ], 'mailboxes', 'mailbox data could not be JSON-encoded');

            continue;
        }

        $packageId = getPackageId($package);

        try {
            $mailboxes = listMailboxes($servicesApi, $packageId, $domain);
        } catch (Throwable $exception) {
            $failureCount++;
            fwrite(STDERR, "ERROR\n[php] api detail: " . $exception->getMessage() . "\n");

            emitListLine([
                'domain' => $domain,
                'ok' => false,
                'packageId' => $packageId,
                'mailboxes' => [],
                'errors' => ['api' => sanitizeApiError($exception)],
            ], 'mailboxes', 'mailbox data could not be JSON-encoded');

            continue;
        }

        foreach ($mailboxes as $offset => $mailbox) {
            $mailboxes[$offset] = [
                'id' => $mailbox['id'],
                'local' => $mailbox['local'],
                'email' => $mailbox['local'] . '@' . $domain,
            ] + $mailbox;
        }

        fwrite(STDERR, 'OK (' . count($mailboxes) . " mailboxes)\n");

        $rowClean = emitListLine([
            'domain' => $domain,
            'ok' => true,
            'packageId' => $packageId,
            'mailboxes' => $mailboxes,
            'errors' => (object) [],
        ], 'mailboxes', 'mailbox data could not be JSON-encoded');

        if (!$rowClean) {
            fwrite(STDERR, "[warn] row degraded during encode\n");
            $failureCount++;
        }
    }

    fwrite(
        STDERR,
        'List complete: ' . ($total - $failureCount) . " ok, "
            . "{$failureCount} failed\n"
    );

    exit($failureCount === 0 ? EXIT_SUCCESS : EXIT_PARTIAL_FAILURE);
} catch (Throwable $exception) {
    fail($exception->getMessage());
}
