<?php
// CLI-only: reset a user's password (e.g. a locked-out admin).
//   NEW_PASSWORD='min-8-chars' php db/reset_password.php user@example.com
// Password comes from the NEW_PASSWORD env var so it never lands in argv/process lists.
// Docker/Coolify: run in the app container terminal (DB_* env vars are already set there).
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

function fail(string $m): never { fwrite(STDERR, "[reset-password] ERROR: $m\n"); exit(1); }

$email = trim((string)($argv[1] ?? ''));
$new   = (string)getenv('NEW_PASSWORD');

if (!filter_var($email, FILTER_VALIDATE_EMAIL)) fail('usage: NEW_PASSWORD=... php reset_password.php <email>');
if (strlen($new) < 8) fail('NEW_PASSWORD must be set and at least 8 characters');

$host = getenv('DB_HOST') ?: 'localhost';
$port = getenv('DB_PORT') ?: '3306';
$name = getenv('DB_NAME') ?: 'umkm_market';
$user = getenv('DB_USER') ?: 'root';
$pass = getenv('DB_PASSWORD') !== false ? getenv('DB_PASSWORD') : '';

try {
    $pdo = new PDO("mysql:host=$host;port=$port;dbname=$name;charset=utf8mb4", $user, $pass,
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $st = $pdo->prepare('UPDATE users SET password = ? WHERE email = ?');
    $st->execute([password_hash($new, PASSWORD_DEFAULT), $email]);
    $exists = $pdo->prepare('SELECT COUNT(*) FROM users WHERE email = ?');
    $exists->execute([$email]);
    if ((int)$exists->fetchColumn() === 0) fail("no user with email $email");
} catch (PDOException $e) {
    fail($e->getMessage());
}

fwrite(STDOUT, "[reset-password] password updated for $email\n");
