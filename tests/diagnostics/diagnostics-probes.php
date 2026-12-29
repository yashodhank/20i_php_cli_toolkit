#!/usr/bin/env php
<?php
/**
 * Offline probes for lib/diagnostics.php.
 *
 * No API key or network access is required. The exit status is non-zero
 * when any assertion failed.
 */

declare(strict_types=1);

error_reporting(E_ALL);

require_once __DIR__ . '/../../lib/diagnostics.php';

use function SoftwareWrap\TwentyI\Diagnostics\handleError;
use function SoftwareWrap\TwentyI\Diagnostics\isVendoredPath;

$failures = 0;
$checks = 0;

function check(bool $condition, string $label): void
{
    global $failures, $checks;
    $checks++;

    if ($condition) {
        echo "ok {$checks} - {$label}\n";

        return;
    }

    $failures++;
    echo "FAIL {$checks} - {$label}\n";
}

/**
 * Run handleError() and return what it wrote.
 */
function captured(int $severity, string $file): string
{
    $stream = fopen('php://memory', 'w+');
    handleError($severity, 'message', $file, 7, $stream);
    rewind($stream);

    return (string) stream_get_contents($stream);
}

$lib = realpath(__DIR__ . '/../../lib');
$vendored = $lib . '/20i-api-modules/lib/TwentyI/API/Authentication.php';
$own = $lib . '/email.php';

echo "# vendored path detection\n";
check(isVendoredPath($vendored), 'file inside the submodule is vendored');
check(!isVendoredPath($own), 'toolkit file is not vendored');
check(
    !isVendoredPath($lib . '/20i-api-modules-extra/x.php'),
    'sibling directory sharing the prefix is not vendored'
);

echo "# routing\n";
check(
    captured(E_DEPRECATED, $vendored) === '',
    'vendored E_DEPRECATED is dropped'
);
check(
    captured(E_USER_DEPRECATED, $vendored) === '',
    'vendored E_USER_DEPRECATED is dropped'
);
check(
    captured(E_USER_NOTICE, $vendored) !== '',
    'vendored non-deprecation (the client 404 notice) still reaches stderr'
);
check(
    strpos(captured(E_DEPRECATED, $own), '[php] message in ' . $own . ':7') === 0,
    'toolkit deprecation reaches stderr with file and line'
);
check(
    captured(E_WARNING, $own) !== '',
    'warnings reach stderr'
);

echo "\n{$checks} checks, {$failures} failures\n";
exit($failures === 0 ? 0 : 1);
