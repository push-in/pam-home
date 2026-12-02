<?php

declare(strict_types=1);

/*
 * First start of a fresh Home Assistant: creates the owner account, a separate Stewart account with a long-lived
 * token, and adds the Stewart integration. Safe to run again: it does nothing once the token exists.
 *
 *   pam bin/setup.php            (docker compose runs it as the "setup" service)
 *
 * HA_URL     http://homeassistant:8123
 * DATA_DIR   where the tokens (ha-token, control-token) and the generated login (ha-login.txt) are written, 0600
 */

require __DIR__ . '/../vendor/autoload.php';

use Amp\Http\Client\HttpClientBuilder;
use Amp\Http\Client\Request;
use Amp\Websocket\Client\WebsocketHandshake;

use function Amp\delay;
use function Amp\Websocket\Client\connect;

$haUrl = rtrim(getenv('HA_URL') ?: 'http://127.0.0.1:8123', '/');
$dataDir = rtrim(getenv('DATA_DIR') ?: __DIR__ . '/../var', '/');
$tokenFile = "{$dataDir}/ha-token";
$http = HttpClientBuilder::buildDefault();

$call = static function (string $method, string $path, ?array $json = null, ?string $token = null, ?string $form = null) use ($http, $haUrl): array {
    $request = new Request($haUrl . $path, $method === 'POST' ? 'POST' : 'GET', $form ?? ($json === null ? '' : json_encode($json, JSON_THROW_ON_ERROR | ($json === [] ? JSON_FORCE_OBJECT : 0))));
    $request->setHeader('content-type', $form !== null ? 'application/x-www-form-urlencoded' : 'application/json');
    $token !== null && $request->setHeader('authorization', "Bearer {$token}");
    $response = $http->request($request);
    $body = $response->getBody()->buffer();
    if ($response->getStatus() >= 400) {
        throw new RuntimeException("{$method} {$path} answered {$response->getStatus()}: {$body}");
    }
    $data = json_decode($body, true);

    return is_array($data) ? $data : [];
};

// The Stewart integration lets apps create entities (the "Vacation mode" switch).
$addIntegration = static function (string $token) use ($call): void {
    try {
        foreach ($call('GET', '/api/config/config_entries/entry', null, $token) as $entry) {
            if (is_array($entry) && ($entry['domain'] ?? null) === 'stewart') {
                return;
            }
        }
        $flow = $call('POST', '/api/config/config_entries/flow', ['handler' => 'stewart'], $token);
        if (($flow['type'] ?? null) === 'form' && is_string($flow['flow_id'] ?? null)) {
            $call('POST', '/api/config/config_entries/flow/' . $flow['flow_id'], [], $token);
        }
        echo "✓ Stewart integration added\n";
    } catch (Throwable $error) {
        echo "! Stewart integration not added ({$error->getMessage()}); exposed entities stay off.\n";
    }
};

// Shared secret for `stewart status` inside the container.
is_dir($dataDir) || mkdir($dataDir, 0700, true);
if (!is_file("{$dataDir}/control-token")) {
    $old = umask(0077);
    file_put_contents("{$dataDir}/control-token", bin2hex(random_bytes(16)));
    umask($old);
}

if (is_file($tokenFile) && filesize($tokenFile) > 0) {
    $addIntegration(trim((string) file_get_contents($tokenFile)));
    echo "✓ Home Assistant is already set up ({$tokenFile}).\n";
    exit(0);
}

echo "Waiting for Home Assistant at {$haUrl}…\n";
for ($i = 0; ; ++$i) {
    try {
        $steps = $call('GET', '/api/onboarding');
        break;
    } catch (Throwable $error) {
        $i > 120 && throw $error;
        delay(2);
    }
}
$userStepDone = false;
foreach ($steps as $step) {
    if (is_array($step) && ($step['step'] ?? null) === 'user') {
        $userStepDone = (bool) ($step['done'] ?? false);
    }
}
if ($userStepDone) {
    fwrite(STDERR, "Home Assistant already has an owner. Create a long-lived token (Profile → Security) and save it in {$tokenFile}.\n");
    exit(1);
}

$clientId = $haUrl . '/';
$password = bin2hex(random_bytes(12));
$code = $call('POST', '/api/onboarding/users', [
    'client_id' => $clientId, 'name' => 'Owner', 'username' => 'owner', 'password' => $password, 'language' => 'en',
])['auth_code'] ?? '';
$access = $call('POST', '/auth/token', null, null, http_build_query(['grant_type' => 'authorization_code', 'code' => $code, 'client_id' => $clientId]))['access_token'] ?? '';
if (!is_string($access) || $access === '') {
    throw new RuntimeException('Home Assistant did not return an access token.');
}
$call('POST', '/api/onboarding/core_config', [], $access);
$call('POST', '/api/onboarding/analytics', [], $access);
$call('POST', '/api/onboarding/integration', ['client_id' => $clientId, 'redirect_uri' => $clientId . '?auth_callback=1'], $access);

// Home Assistant WebSocket commands, as a given user.
$websocket = static function (string $access, array $commands) use ($haUrl): array {
    $socket = connect(new WebsocketHandshake(preg_replace('#^http#', 'ws', $haUrl) . '/api/websocket'));
    $socket->receive()?->buffer();
    $socket->sendText(json_encode(['type' => 'auth', 'access_token' => $access], JSON_THROW_ON_ERROR));
    $socket->receive()?->buffer();
    $results = [];
    foreach ($commands as $id => $command) {
        $socket->sendText(json_encode(['id' => $id + 1] + $command, JSON_THROW_ON_ERROR));
        $answer = json_decode((string) $socket->receive()?->buffer(), true);
        if (!is_array($answer) || ($answer['success'] ?? false) !== true) {
            throw new RuntimeException("{$command['type']} failed: " . json_encode($answer));
        }
        $results[] = $answer['result'] ?? null;
    }
    $socket->close();

    return $results;
};

// Stewart gets its own administrator account, so it can tell its own actions from the owner's.
$stewartPassword = bin2hex(random_bytes(16));
[$created] = $websocket($access, [['type' => 'config/auth/create', 'name' => 'Stewart', 'group_ids' => ['system-admin'], 'local_only' => true]]);
$stewartId = is_array($created) && is_array($created['user'] ?? null) ? (string) $created['user']['id'] : throw new RuntimeException('Could not create the Stewart user.');
$websocket($access, [['type' => 'config/auth_provider/homeassistant/create', 'user_id' => $stewartId, 'username' => 'stewart', 'password' => $stewartPassword]]);

$flow = $call('POST', '/auth/login_flow', ['client_id' => $clientId, 'handler' => ['homeassistant', null], 'redirect_uri' => $clientId]);
$login = $call('POST', '/auth/login_flow/' . $flow['flow_id'], ['client_id' => $clientId, 'username' => 'stewart', 'password' => $stewartPassword]);
$stewartAccess = $call('POST', '/auth/token', null, null, http_build_query(['grant_type' => 'authorization_code', 'code' => $login['result'] ?? '', 'client_id' => $clientId]))['access_token'] ?? '';
[$token] = $websocket((string) $stewartAccess, [['type' => 'auth/long_lived_access_token', 'client_name' => 'stewart', 'lifespan' => 3650]]);
is_string($token) || throw new RuntimeException('Could not create the long-lived token.');

$addIntegration($token);

is_dir($dataDir) || mkdir($dataDir, 0700, true);
$old = umask(0077);
file_put_contents($tokenFile, $token);
file_put_contents("{$dataDir}/ha-login.txt", "Home Assistant login\nuser: owner\npassword: {$password}\n");
umask($old);
echo "✓ Home Assistant ready. Login for the UI is in {$dataDir}/ha-login.txt\n";
