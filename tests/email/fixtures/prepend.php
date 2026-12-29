<?php
/**
 * auto_prepend_file for the offline script probes: points the vendored
 * client at the local fake API and supplies a dummy key. Never use this
 * outside tests.
 */

$_ENV['API_KEY'] = 'offline-test-key';

require_once __DIR__ . '/../../../lib/bootstrap.php';

// Never let a real key from .env reach even the local fake.
$api_key = 'offline-test-key';
\TwentyI\API\Services::$serviceURL = (string) getenv('FAKE_20I_URL');
