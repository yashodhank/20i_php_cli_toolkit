<?php
/**
 * PHP diagnostics routing for the 20i CLI tools.
 *
 * stdout carries machine-readable output (JSON Lines, credentials), so PHP
 * notices, warnings and deprecations must never reach it. The vendored 20i
 * client (lib/20i-api-modules, a submodule we do not edit) raises
 * deprecations on current PHP (implicitly nullable parameters, curl_close()
 * on 8.5+); those are dropped, while every other diagnostic, including
 * deprecations in this toolkit's own code, goes to stderr.
 *
 * This file is part of a software project licensed under the
 * GNU General Public License v3.0.
 */

declare(strict_types=1);

namespace SoftwareWrap\TwentyI\Diagnostics;

/**
 * Determine whether a file belongs to the vendored 20i client.
 */
function isVendoredPath(string $file): bool
{
    return strpos($file, __DIR__ . '/20i-api-modules/') === 0;
}

/**
 * Handle one PHP diagnostic: drop vendored deprecations, write the rest
 * to stderr (or the supplied stream, for tests).
 *
 * @param resource|null $stream
 */
function handleError(
    int $severity,
    string $message,
    string $file,
    int $line,
    $stream = null
): bool {
    if ((error_reporting() & $severity) === 0) {
        return true;
    }

    if (
        ($severity & (E_DEPRECATED | E_USER_DEPRECATED)) !== 0
        && isVendoredPath($file)
    ) {
        return true;
    }

    fwrite($stream ?? STDERR, "[php] {$message} in {$file}:{$line}\n");

    return true;
}

/**
 * Route PHP diagnostics away from stdout.
 *
 * A script that already installed its own handler keeps it.
 */
function install(): void
{
    ini_set('display_errors', 'stderr');

    $previous = set_error_handler(__NAMESPACE__ . '\\handleError');

    if ($previous !== null) {
        restore_error_handler();
    }
}
