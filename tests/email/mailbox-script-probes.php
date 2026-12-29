#!/usr/bin/env php
<?php
/**
 * Offline end-to-end probes for scripts/email/list-mailboxes.php and
 * scripts/email/reset-mailbox-password.php.
 *
 * The scripts run as real subprocesses against a local fake 20i API
 * (php -S on 127.0.0.1, see fixtures/). Nothing leaves the machine and
 * no real API key is read. The exit status is non-zero when any
 * assertion failed.
 */

declare(strict_types=1);

error_reporting(E_ALL);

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

$root = realpath(__DIR__ . '/../..');
$stateFile = tempnam(sys_get_temp_dir(), 'fake20i');
$workDir = sys_get_temp_dir() . '/mbx-probe-' . bin2hex(random_bytes(4));
mkdir($workDir, 0700);

$probe = stream_socket_server('tcp://127.0.0.1:0');
$port = (int) substr((string) strrchr((string) stream_socket_get_name($probe, false), ':'), 1);
fclose($probe);

$server = proc_open(
    [PHP_BINARY, '-S', "127.0.0.1:{$port}", __DIR__ . '/fixtures/fake-20i-router.php'],
    [0 => ['pipe', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
    $pipes,
    null,
    ['FAKE_20I_STATE' => $stateFile, 'PATH' => (string) getenv('PATH')]
);

register_shutdown_function(static function () use ($server, $stateFile, $workDir): void {
    proc_terminate($server);
    @unlink($stateFile);

    foreach (glob($workDir . '/*') ?: [] as $file) {
        @unlink($file);
    }

    @rmdir($workDir);
});

for ($wait = 0; $wait < 50; $wait++) {
    $socket = @fsockopen('127.0.0.1', $port);

    if ($socket !== false) {
        fclose($socket);
        break;
    }

    usleep(100000);
}

/**
 * Reset the fake API to a known state.
 */
function resetState(string $mode): void
{
    global $stateFile;

    file_put_contents($stateFile, json_encode([
        'mode' => $mode,
        'posts' => 0,
        'passwords' => new stdClass(),
        'mailboxes' => [
            ['id' => 'm1', 'local' => 'info', 'enabled' => true, 'lastPasswordChange' => 'initial', 'quotaMB' => 1024, 'usageMB' => 1],
            ['id' => 'm2', 'local' => 'sales', 'enabled' => true, 'lastPasswordChange' => 'initial', 'quotaMB' => 1024, 'usageMB' => 2],
        ],
    ]));
}

/**
 * @return array<string,mixed>
 */
function state(): array
{
    global $stateFile;

    return json_decode((string) file_get_contents($stateFile), true);
}

/**
 * Run a script against the fake API.
 *
 * @param array<int,string> $arguments
 * @return array{code:int,out:string,err:string}
 */
function run(string $script, array $arguments, string $stdin = ''): array
{
    global $root, $port;

    $process = proc_open(
        array_merge([
            PHP_BINARY,
            '-d', 'auto_prepend_file=' . __DIR__ . '/fixtures/prepend.php',
            $root . '/scripts/email/' . $script,
        ], $arguments),
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes,
        null,
        [
            'PATH' => (string) getenv('PATH'),
            'FAKE_20I_URL' => "http://127.0.0.1:{$port}/",
            'FAKE_20I_STATE' => $GLOBALS['stateFile'],
            'NO_PROXY' => '127.0.0.1',
        ]
    );
    fwrite($pipes[0], $stdin);
    fclose($pipes[0]);
    $out = (string) stream_get_contents($pipes[1]);
    $err = (string) stream_get_contents($pipes[2]);

    return ['code' => proc_close($process), 'out' => $out, 'err' => $err];
}

echo "# list-mailboxes\n";
resetState('apply');
$result = run('list-mailboxes.php', ['example.com', 'missing.example']);
$rows = array_map(
    static fn (string $line): array => json_decode($line, true),
    array_filter(explode("\n", $result['out']))
);
checkSame(3, $result['code'], 'exit 3 when one domain fails');
checkSame(2, count($rows), 'one JSON row per domain');
checkSame(true, $rows[0]['ok'] ?? null, 'known domain ok');
checkSame('info@example.com', $rows[0]['mailboxes'][0]['email'] ?? null, 'rows carry the full address');
checkSame('m2', $rows[0]['mailboxes'][1]['id'] ?? null, 'rows carry the mailbox id');
checkSame(false, $rows[1]['ok'] ?? null, 'unknown domain reported as failed');
check(strpos($result['out'], 'Deprecated') === false, 'no PHP diagnostics on stdout');

echo "# reset: dry run\n";
resetState('apply');
$result = run('reset-mailbox-password.php', ['--dry-run'], "info@example.com\nghost@example.com\n");
checkSame(3, $result['code'], 'dry run exits 3 when a mailbox is missing');
checkSame(0, state()['posts'], 'dry run sends no POST');
check(strpos($result['out'], '"status":"would-reset"') !== false, 'dry run reports would-reset');

echo "# reset: generated password, credentials file\n";
resetState('apply');
$file = $workDir . '/creds.jsonl';
$result = run('reset-mailbox-password.php', ['--credentials-file', $file], "info@example.com\nsales@example.com\n");
checkSame(0, $result['code'], 'exit 0 when every reset verifies');
checkSame(2, state()['posts'], 'one POST per mailbox');
checkSame(0600, fileperms($file) & 0777, 'credentials file is mode 0600');
$creds = array_map(
    static fn (string $line): array => json_decode($line, true),
    array_filter(explode("\n", (string) file_get_contents($file)))
);
checkSame(2, count($creds), 'one credential row per mailbox');
$accepted = state()['passwords'];
checkSame($accepted['m1'] ?? null, $creds[0]['password'] ?? null, 'file password is the one the API accepted (info)');
checkSame($accepted['m2'] ?? null, $creds[1]['password'] ?? null, 'file password is the one the API accepted (sales)');
$all = $result['out'] . $result['err'];
check(strpos($all, (string) ($creds[0]['password'] ?? 'x')) === false, 'password never appears on stdout or stderr');
check(strpos($result['out'], '"status":"reset"') !== false, 'status rows say reset');
$again = run('reset-mailbox-password.php', ['--credentials-file', $file], "info@example.com\n");
checkSame(1, $again['code'], 'refuses to overwrite an existing credentials file');
checkSame(2, state()['posts'], 'a refused run sends no POST');

echo "# reset: whatsapp output\n";
resetState('apply');
$result = run('reset-mailbox-password.php', ['--print-credentials', '--format', 'whatsapp'], "info@example.com\nsales@example.com\n");
checkSame(0, $result['code'], 'exit 0');
$lines = explode("\n", rtrim($result['out'], "\n"));
checkSame(5, count($lines), 'two entries of two lines plus one blank separator');
checkSame('info@example.com', $lines[0], 'address on its own line');
checkSame(state()['passwords']['m1'] ?? null, $lines[1], 'password alone on the next line');
checkSame('', $lines[2], 'blank line between entries');
checkSame('sales@example.com', $lines[3], 'second address');
check(preg_match('/^[A-HJ-NP-Za-km-z2-9@#%!]{20}$/', $lines[1]) === 1, 'printed password uses the safe alphabet');
check(preg_match('/[*_~`]/', $result['out']) === 0, 'no markdown markers in the pasted text');

echo "# reset: supplied password, no sink needed\n";
resetState('apply');
$result = run('reset-mailbox-password.php', [], "info@example.com Chosen-Pass-2026\n");
checkSame(0, $result['code'], 'supplied password needs no credential sink');
checkSame('Chosen-Pass-2026', state()['passwords']['m1'] ?? null, 'the supplied password reached the API');
check(strpos($result['out'] . $result['err'], 'Chosen-Pass-2026') === false, 'supplied password is not echoed');

echo "# reset: refuses to generate into the void\n";
resetState('apply');
$result = run('reset-mailbox-password.php', [], "info@example.com\n");
checkSame(1, $result['code'], 'exit 1 without a credential sink');
checkSame(0, state()['posts'], 'and no POST');

echo "# reset: API ignores the update\n";
resetState('ignore');
$file = $workDir . '/ignored.jsonl';
$result = run('reset-mailbox-password.php', ['--credentials-file', $file], "info@example.com\n");
checkSame(3, $result['code'], 'exit 3 when the change cannot be verified');
check(strpos($result['out'], '"status":"unverified"') !== false, 'reported as unverified');
check(!file_exists($file) || filesize($file) === 0, 'no credential is written for an unverified reset');
check(!file_exists($file), 'an empty credentials file is cleaned up');

echo "# reset: API error echoing the request\n";
resetState('error500');
$result = run('reset-mailbox-password.php', ['--dry-run'], "info@example.com\n");
checkSame(0, $result['code'], 'dry run still fine');
$result = run('reset-mailbox-password.php', [], "info@example.com Chosen-Pass-2026\n");
checkSame(3, $result['code'], 'HTTP 500 is a failure');
check(strpos($result['out'] . $result['err'], 'Chosen-Pass-2026') === false, 'password is redacted from API error detail');
check(strpos($result['err'], '[redacted]') !== false, 'redaction is visible');

echo "\n{$checks} checks, {$failures} failures\n";
exit($failures === 0 ? 0 : 1);
