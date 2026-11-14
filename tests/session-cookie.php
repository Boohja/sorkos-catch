<?php

declare(strict_types=1);

// Run in a separate process because PHP cannot change session settings after test output.
$root = dirname(__DIR__);
foreach (['Config', 'DatabaseSessionHandler', 'Application'] as $class) {
    require $root . '/app/Core/' . $class . '.php';
}
require $root . '/app/Services/AuthService.php';

if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) {
    throw new RuntimeException('The session cookie regression test requires PDO SQLite.');
}

$config = (new ReflectionClass(Catch\Core\Config::class))->newInstanceWithoutConstructor();
(new ReflectionProperty($config, 'values'))->setValue($config, ['session' => ['secure' => true]]);
$db = new PDO('sqlite::memory:');
$db->exec('CREATE TABLE catch_sessions (id TEXT, payload TEXT, expires_at TEXT)');
$clock = static fn (): string => gmdate('Y-m-d H:i:s');
if ($db instanceof Pdo\Sqlite) {
    $db->createFunction('UTC_TIMESTAMP', $clock, -1);
} else {
    @$db->sqliteCreateFunction('UTC_TIMESTAMP', $clock, -1);
}

// Fat-Free seeds this domain before Application starts the session. The manual
// renewal cookie has no Domain attribute, so PHP's automatic cookie must match.
ini_set('session.cookie_domain', 'catch.test');
$app = new Catch\Core\Application($root);
(new ReflectionMethod($app, 'startSession'))->invoke($app, $config, $db);
$previousId = session_id();
$auth = (new ReflectionClass(Catch\Services\AuthService::class))->newInstanceWithoutConstructor();
$auth->establishSession('test-user');
$params = session_get_cookie_params();
$regenerated = session_id() !== $previousId && $_SESSION['user_id'] === 'test-user';
header('X-Test-Session: ' . hash('sha256', session_id()));
// No test sessions or users are written to the application's database.
session_abort();

if ($params['domain'] !== '' || $params['path'] !== '/') {
    throw new RuntimeException('The regenerated session cookie differs from the host-only renewal cookie.');
}
if (!$regenerated || !$params['secure'] || !$params['httponly']
    || $params['samesite'] !== 'Lax'
    || $params['lifetime'] !== Catch\Core\DatabaseSessionHandler::LIFETIME_SECONDS) {
    throw new RuntimeException('Session rotation changed the login state or cookie protections.');
}
echo 'ok';
