<?php
/**
 * Router for `php -S`: a tiny stateful stand-in for the 20i API, enough
 * for scripts/email/*-mailbox*.php. Used only by the offline script
 * probes; it listens on 127.0.0.1 and never contacts the real API.
 *
 * State lives in the JSON file named by FAKE_20I_STATE:
 *   mode       "apply" | "ignore" | "error500"
 *   mailboxes  list of mailbox entries as the real API returns them
 *   posts      count of POSTs received
 *   passwords  mailbox id => password last accepted
 */

declare(strict_types=1);

$stateFile = (string) getenv('FAKE_20I_STATE');
$handle = fopen($stateFile, 'c+');
flock($handle, LOCK_EX);
$state = json_decode((string) stream_get_contents($handle), true);

$save = static function () use ($handle, &$state): void {
    ftruncate($handle, 0);
    rewind($handle);
    fwrite($handle, (string) json_encode($state));
    fflush($handle);
};

$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$method = $_SERVER['REQUEST_METHOD'];
header('Content-Type: application/json');

if ($method === 'GET' && $path === '/package') {
    echo json_encode([['id' => 1, 'names' => ['example.com']]]);
} elseif ($method === 'GET' && $path === '/package/1/email/example.com/mailbox') {
    echo json_encode(['name' => 'example.com', 'mailbox' => $state['mailboxes']]);
} elseif ($method === 'POST' && $path === '/package/1/email/example.com') {
    $body = json_decode((string) file_get_contents('php://input'), true);
    $state['posts']++;
    $update = $body['update'] ?? [];

    if ($state['mode'] === 'error500') {
        http_response_code(500);
        // A hostile server that echoes the request back.
        echo json_encode(['error' => ['message' => 'rejected ' . json_encode($body)]]);
    } else {
        foreach ($update as $id => $fields) {
            foreach ($state['mailboxes'] as $offset => $mailbox) {
                if ($mailbox['id'] === $id && $state['mode'] === 'apply') {
                    $state['mailboxes'][$offset]['lastPasswordChange'] = 'changed-' . $state['posts'];
                    $state['passwords'][$id] = $fields['password'];
                }
            }
        }

        echo json_encode(['result' => ['result' => [], 'name' => 'example.com']]);
    }
} else {
    http_response_code(404);
    echo '{}';
}

$save();
flock($handle, LOCK_UN);
