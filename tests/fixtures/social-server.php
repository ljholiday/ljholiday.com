<?php
/**
 * Loopback fixture standing in for Bluesky, Mastodon and Reddit together -- their real
 * endpoints never collide on path, so one fixture server covers all three, the same way this
 * suite's other fixtures stand in for one real external service at a time. Never used outside
 * this test suite.
 */
declare(strict_types=1);

$directory = getenv('LJHOLIDAY_FIXTURE_DIR');
if (!$directory || !is_dir($directory) || ($_SERVER['REMOTE_ADDR'] ?? '') !== '127.0.0.1') {
    http_response_code(403);
    exit;
}

function read_body(): array
{
    $raw = file_get_contents('php://input');
    $decoded = json_decode((string) $raw, true);
    if (is_array($decoded)) {
        return $decoded;
    }
    parse_str((string) $raw, $parsed);

    return $parsed;
}

function record_call(string $directory, string $name, array $data): void
{
    file_put_contents($directory . '/' . $name . '.json', json_encode($data, JSON_PRETTY_PRINT));
}

header('Content-Type: application/json');
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$authHeader = $_SERVER['HTTP_AUTHORIZATION'] ?? '';

// -- Bluesky (AT Protocol) -------------------------------------------------------------------
if ($path === '/xrpc/com.atproto.server.createSession') {
    $body = read_body();
    if (($body['identifier'] ?? '') === 'jj.bsky.social' && ($body['password'] ?? '') === 'test-app-password') {
        echo json_encode(['accessJwt' => 'fixture-jwt', 'did' => 'did:plc:fixturejj', 'handle' => 'jj.bsky.social']);
    } else {
        http_response_code(401);
        echo json_encode(['error' => 'AuthenticationRequired', 'message' => 'Invalid identifier or password.']);
    }
    exit;
}
if ($path === '/xrpc/app.bsky.feed.searchPosts') {
    $q = (string) ($_GET['q'] ?? '');
    echo json_encode(['posts' => [
        [
            'uri' => 'at://did:plc:prospect/app.bsky.feed.post/abc123',
            'cid' => 'bafyreicid123',
            'author' => ['handle' => 'prospect.bsky.social'],
            'record' => ['text' => "Looking for something related to {$q}", 'createdAt' => '2026-12-01T00:00:00.000Z'],
        ],
    ]]);
    exit;
}
if ($path === '/xrpc/com.atproto.repo.createRecord') {
    $body = read_body();
    record_call($directory, 'bluesky-created-record', $body);
    echo json_encode(['uri' => 'at://did:plc:fixturejj/app.bsky.feed.post/created1', 'cid' => 'bafyreicreated1']);
    exit;
}

// -- Mastodon ---------------------------------------------------------------------------------
if ($path === '/api/v1/accounts/verify_credentials') {
    if ($authHeader === 'Bearer test-mastodon-token') {
        echo json_encode(['id' => '1', 'username' => 'jj', 'bot' => true]);
    } else {
        http_response_code(401);
        echo json_encode(['error' => 'The access token is invalid']);
    }
    exit;
}
if ($path === '/api/v2/search') {
    $q = (string) ($_GET['q'] ?? '');
    echo json_encode(['statuses' => [
        [
            'id' => '1001',
            'url' => 'https://fixture.example/@prospect/1001',
            'account' => ['acct' => 'prospect@fixture.example'],
            'content' => "<p>Looking for something related to {$q}</p>",
            'created_at' => '2026-12-01T00:00:00.000Z',
        ],
    ]]);
    exit;
}
if ($path === '/api/v1/statuses') {
    $body = read_body();
    record_call($directory, 'mastodon-created-status', $body);
    echo json_encode(['id' => '2002', 'url' => 'https://fixture.example/@jj/2002']);
    exit;
}

// -- Reddit -------------------------------------------------------------------------------
if ($path === '/api/v1/access_token') {
    $body = read_body();
    if (($body['grant_type'] ?? '') === 'password' && ($body['username'] ?? '') === 'jj-test') {
        echo json_encode(['access_token' => 'fixture-reddit-token', 'token_type' => 'bearer', 'expires_in' => 3600]);
    } else {
        http_response_code(401);
        echo json_encode(['error' => 'invalid_grant']);
    }
    exit;
}
if ($path === '/search') {
    $q = (string) ($_GET['q'] ?? '');
    echo json_encode(['data' => ['children' => [
        [
            'data' => [
                'name' => 't3_abc123',
                'permalink' => '/r/fixture/comments/abc123/post/',
                'author' => 'prospect',
                'selftext' => "Looking for something related to {$q}",
                'title' => 'A fixture post',
                'created_utc' => 1764547200,
            ],
        ],
    ]]]);
    exit;
}
if ($path === '/api/comment') {
    $body = read_body();
    record_call($directory, 'reddit-created-comment', $body);
    echo json_encode(['json' => ['data' => ['things' => [
        ['data' => ['name' => 't1_created1', 'permalink' => '/r/fixture/comments/abc123/post/created1/']],
    ]]]]);
    exit;
}

http_response_code(404);
echo json_encode(['error' => 'Unknown fixture route: ' . $path]);
