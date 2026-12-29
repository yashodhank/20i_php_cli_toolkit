#!/usr/bin/env php
<?php
/**
 * Offline probes for the mailbox helpers in lib/email.php.
 *
 * No API key or network access is required. The exit status is non-zero
 * when any assertion failed.
 */

declare(strict_types=1);

error_reporting(E_ALL);

require_once __DIR__ . '/../../lib/package.php';
require_once __DIR__ . '/../../lib/cli.php';
require_once __DIR__ . '/../../lib/email.php';

use function SoftwareWrap\TwentyI\Email\assertUsableMailboxPassword;
use function SoftwareWrap\TwentyI\Email\buildMailboxPasswordPayload;
use function SoftwareWrap\TwentyI\Email\emitListLine;
use function SoftwareWrap\TwentyI\Email\extractMailboxes;
use function SoftwareWrap\TwentyI\Email\findMailbox;
use function SoftwareWrap\TwentyI\Email\formatCredential;
use function SoftwareWrap\TwentyI\Email\generateMailboxPassword;
use function SoftwareWrap\TwentyI\Email\parseMailboxSpec;
use function SoftwareWrap\TwentyI\Email\passwordChangeObserved;
use function SoftwareWrap\TwentyI\Email\verifyMailboxPasswordChanged;

use const SoftwareWrap\TwentyI\Email\PASSWORD_DIGITS;
use const SoftwareWrap\TwentyI\Email\PASSWORD_LOWER;
use const SoftwareWrap\TwentyI\Email\PASSWORD_SYMBOLS;
use const SoftwareWrap\TwentyI\Email\PASSWORD_UPPER;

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
 * @param mixed $expected
 * @param mixed $actual
 */
function checkSame($expected, $actual, string $label): void
{
    check(
        $expected === $actual,
        "{$label} (" . var_export($expected, true) . ' === '
            . var_export($actual, true) . ')'
    );
}

function checkThrows(callable $probe, string $label, string $needle = ''): void
{
    try {
        $probe();
    } catch (Throwable $exception) {
        check(
            $needle === '' || stripos($exception->getMessage(), $needle) !== false,
            "{$label} (threw: " . $exception->getMessage() . ')'
        );

        return;
    }

    check(false, "{$label} (did not throw)");
}

// Shape of the live-proven GET .../mailbox reply (values are synthetic).
$listing = [
    'name' => 'example.com',
    'mailbox' => [
        [
            'id' => 'm100',
            'local' => 'Info',
            'enabled' => true,
            'lastPasswordChange' => '2026-01-02 03:04:05',
            'quotaMB' => 2048,
            'usageMB' => 12.5,
            'receive' => true,
            'send' => true,
            'serviceLevel' => 'standard',
        ],
        ['id' => 'm101', 'local' => 'sales', 'lastPasswordChange' => null],
        ['id' => 'm102'],
        'junk',
    ],
];

echo "# extractMailboxes / findMailbox\n";
$mailboxes = extractMailboxes($listing);
checkSame(2, count($mailboxes), 'drops entries without id/local and non-arrays');
checkSame('m100', $mailboxes[0]['id'], 'keeps the server-assigned id');
checkSame(2048, $mailboxes[0]['quotaMB'], 'keeps quota');
checkSame(null, $mailboxes[1]['quotaMB'], 'missing fields become null');
checkSame([], extractMailboxes(['name' => 'example.com']), 'no mailbox key is an empty list');
checkSame([], extractMailboxes(['mailbox' => 'oops']), 'non-array mailbox key is an empty list');
checkSame('m100', findMailbox($mailboxes, 'INFO')['id'] ?? null, 'find is case-insensitive');
checkSame(null, findMailbox($mailboxes, 'nobody'), 'find returns null when absent');

echo "# parseMailboxSpec\n";
checkSame(
    ['local' => 'info', 'domain' => 'example.com'],
    parseMailboxSpec('Info@Example.com'),
    'lowercases'
);
checkThrows(fn () => parseMailboxSpec('@example.com'), 'refuses catch-all', 'catch-all');
checkThrows(fn () => parseMailboxSpec('*@example.com'), 'refuses wildcard', 'wildcard');
checkThrows(fn () => parseMailboxSpec('info'), 'refuses a bare local part', 'local@domain');

echo "# password payload\n";
checkSame(
    '{"update":{"m100":{"password":"Abcdefgh2345"}}}',
    json_encode(buildMailboxPasswordPayload(['m100' => 'Abcdefgh2345'])),
    'matches the live-proven shape'
);
checkThrows(fn () => buildMailboxPasswordPayload([]), 'refuses an empty payload');
checkThrows(
    fn () => buildMailboxPasswordPayload(['123' => 'Abcdefgh2345']),
    'refuses an all-digit id (would become a list)'
);
checkThrows(fn () => buildMailboxPasswordPayload(['' => 'Abcdefgh2345']), 'refuses an empty id');
checkThrows(fn () => buildMailboxPasswordPayload(['m1' => 'short']), 'refuses a short password');

echo "# supplied password validation\n";
checkThrows(fn () => assertUsableMailboxPassword('has space 12345'), 'refuses spaces');
checkThrows(fn () => assertUsableMailboxPassword("tab\tinside12345"), 'refuses control characters');
checkThrows(fn () => assertUsableMailboxPassword("caf\u{e9}Password123"), 'refuses non-ASCII');
checkThrows(fn () => assertUsableMailboxPassword(str_repeat('a', 129)), 'refuses over-long');
try {
    assertUsableMailboxPassword('Abcdefgh2345');
    check(true, 'accepts a plain 12-character password');
} catch (Throwable $exception) {
    check(false, 'accepts a plain 12-character password');
}
try {
    assertUsableMailboxPassword('Secret-sauce_9876');
    check(true, 'accepts operator-chosen symbols');
} catch (Throwable $exception) {
    check(false, 'accepts operator-chosen symbols');
}
$secret = 'SuperSecret1234 ';
try {
    assertUsableMailboxPassword($secret);
} catch (Throwable $exception) {
    check(strpos($exception->getMessage(), 'SuperSecret') === false, 'error message never echoes the password');
}

echo "# generated passwords: charset\n";
$allowed = PASSWORD_UPPER . PASSWORD_LOWER . PASSWORD_DIGITS . PASSWORD_SYMBOLS;
$forbidden = ['0', 'O', '1', 'l', 'I', '*', '_', '~', '`', ' ', '-', '.'];
$badChar = null;
$badSymbols = 0;
$badEnds = 0;
$badClasses = 0;
$badLength = 0;
$seen = [];

for ($run = 0; $run < 2000; $run++) {
    $password = generateMailboxPassword();
    $seen[$password] = true;

    if (strlen($password) !== 20) {
        $badLength++;
    }

    foreach (str_split($password) as $character) {
        if (strpos($allowed, $character) === false || in_array($character, $forbidden, true)) {
            $badChar = $character;
        }
    }

    preg_match_all('/[@#%!]/', $password, $symbols);

    if (count($symbols[0]) > 1) {
        $badSymbols++;
    }

    if (preg_match('/[@#%!]/', $password[0] . $password[19]) === 1) {
        $badEnds++;
    }

    if (
        preg_match_all('/[A-Z]/', $password) < 2
        || preg_match_all('/[a-z]/', $password) < 2
        || preg_match_all('/[0-9]/', $password) < 2
    ) {
        $badClasses++;
    }
}

check($badChar === null, 'only allowed characters over 2000 passwords (offender: ' . var_export($badChar, true) . ')');
checkSame(0, $badSymbols, 'never more than one symbol');
checkSame(0, $badEnds, 'symbol never first or last');
checkSame(0, $badClasses, 'at least two upper, lower and digit characters');
checkSame(0, $badLength, 'default length is 20');
check(count($seen) === 2000, 'no repeats in 2000 passwords');
checkSame(12, strlen(generateMailboxPassword(12)), 'minimum length 12 works');
checkSame(64, strlen(generateMailboxPassword(64)), 'longer lengths work');
checkThrows(fn () => generateMailboxPassword(11), 'refuses a length below the minimum');
check(
    strpbrk(PASSWORD_UPPER . PASSWORD_LOWER . PASSWORD_DIGITS . PASSWORD_SYMBOLS, '01OlI*_~` ') === false,
    'alphabet constants carry no look-alikes or WhatsApp markers'
);
try {
    assertUsableMailboxPassword(generateMailboxPassword());
    check(true, 'a generated password passes our own validation');
} catch (Throwable $exception) {
    check(false, 'a generated password passes our own validation');
}

echo "# verification via lastPasswordChange\n";
check(passwordChangeObserved('2026-01-01', '2026-02-01'), 'changed value is proof');
check(passwordChangeObserved(null, '2026-02-01'), 'null -> value is proof');
check(!passwordChangeObserved('2026-01-01', '2026-01-01'), 'unchanged value is not proof');
check(!passwordChangeObserved('2026-01-01', null), 'value -> null is not proof');
check(!passwordChangeObserved(null, null), 'null -> null is not proof');

$sleeps = 0;
$sleep = static function (int $seconds) use (&$sleeps): void {
    $sleeps++;
};
$calls = 0;
$eventually = static function () use (&$calls): array {
    $calls++;

    return [['id' => 'm100', 'local' => 'info', 'lastPasswordChange' => $calls >= 2 ? 'new' : 'old']];
};
check(verifyMailboxPasswordChanged($eventually, 'm100', 'old', 3, $sleep), 'verifies once the value moves');
checkSame(2, $calls, 'stops polling after the first proof');
checkSame(1, $sleeps, 'sleeps between attempts only');

$sleeps = 0;
$never = static fn (): array => [['id' => 'm100', 'local' => 'info', 'lastPasswordChange' => 'old']];
check(!verifyMailboxPasswordChanged($never, 'm100', 'old', 3, $sleep), 'fails when the API ignored the update');
checkSame(2, $sleeps, 'tried three times with two sleeps');
$otherBox = static fn (): array => [['id' => 'm999', 'local' => 'x', 'lastPasswordChange' => 'new']];
check(!verifyMailboxPasswordChanged($otherBox, 'm100', 'old', 1, $sleep), 'a change on a different mailbox is not proof');

echo "# credential formatting\n";
checkSame(
    "info@example.com\nAbcdefgh2345\n",
    formatCredential('whatsapp', 'info@example.com', 'Abcdefgh2345', true),
    'whatsapp: address line then password line'
);
checkSame(
    "\nsales@example.com\nXyzXyzXyz234!\n",
    formatCredential('whatsapp', 'sales@example.com', 'XyzXyzXyz234!', false),
    'whatsapp: later entries are separated by a blank line'
);
$whatsapp = formatCredential('whatsapp', 'a@example.com', 'Abcdefgh2345', true);
check(preg_match('/[*_~`]/', str_replace('a@example.com', '', $whatsapp)) === 0, 'whatsapp text carries no markdown markers');
checkSame(
    "{\"email\":\"a@example.com\",\"password\":\"Abcdefgh2345\"}\n",
    formatCredential('jsonl', 'a@example.com', 'Abcdefgh2345', true),
    'jsonl row'
);
checkThrows(fn () => formatCredential('csv', 'a@example.com', 'x', true), 'unknown style refused');

echo "# emitListLine degradation (mailboxes key)\n";
ob_start();
$clean = emitListLine(
    ['domain' => 'example.com', 'ok' => true, 'packageId' => '1', 'mailboxes' => [['id' => 'm1']], 'errors' => (object) []],
    'mailboxes',
    'mailbox data could not be JSON-encoded'
);
$row = ob_get_clean();
check($clean && strpos((string) $row, '"mailboxes":[{"id":"m1"}]') !== false, 'clean row keeps the list');

ob_start();
$clean = emitListLine(
    ['domain' => 'example.com', 'ok' => true, 'packageId' => '1', 'mailboxes' => [NAN], 'errors' => []],
    'mailboxes',
    'mailbox data could not be JSON-encoded'
);
$row = (string) ob_get_clean();
$decoded = json_decode($row, true);
check(!$clean && is_array($decoded), 'unencodable row degrades but stays valid JSON');
checkSame(true, $decoded['ok'] ?? null, 'degraded row keeps ok');
checkSame([], $decoded['mailboxes'] ?? null, 'degraded row empties the list');
check(isset($decoded['errors']['encode']), 'degraded row records the encode error');

echo "\n{$checks} checks, {$failures} failures\n";
exit($failures === 0 ? 0 : 1);
