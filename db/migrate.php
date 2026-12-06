<?php
// CLI-only migration runner + admin seed.
//   php db/migrate.php
// Reads DB_HOST, DB_PORT, DB_NAME, DB_USER, DB_PASSWORD and ADMIN_EMAIL, ADMIN_NAME, ADMIN_PASSWORD.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

function out(string $m): void { fwrite(STDOUT, '[' . gmdate('Y-m-d\TH:i:s\Z') . "] [migrate] $m\n"); }
function fail(string $m): never { fwrite(STDERR, '[' . gmdate('Y-m-d\TH:i:s\Z') . "] [migrate] ERROR: $m\n"); exit(1); }

echo "\n===== DEPLOY REPORT: 2/3 MIGRATE =====\n";

$host = getenv('DB_HOST') ?: 'localhost';
$port = getenv('DB_PORT') ?: '3306';
$name = getenv('DB_NAME') ?: 'umkm_market';
$user = getenv('DB_USER') ?: 'root';
$pass = getenv('DB_PASSWORD') !== false ? getenv('DB_PASSWORD') : '';
$opts = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC];

// Connect, retrying while the DB container is still starting.
$pdo = null;
for ($i = 1; $i <= 30 && !$pdo; $i++) {
    try {
        $pdo = new PDO("mysql:host=$host;port=$port;dbname=$name;charset=utf8mb4", $user, $pass, $opts);
    } catch (PDOException $e) {
        if ((int)$e->getCode() === 1049) { // unknown database (local XAMPP): create it
            try {
                $tmp = new PDO("mysql:host=$host;port=$port;charset=utf8mb4", $user, $pass, $opts);
                $tmp->exec("CREATE DATABASE IF NOT EXISTS `$name` CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci");
                continue;
            } catch (PDOException $e2) { $e = $e2; }
        }
        if ($i === 30) fail('cannot connect to database: ' . $e->getMessage());
        out("database not ready ({$e->getMessage()}), retry $i/30");
        sleep(2);
    }
}

$info = $pdo->query('SELECT VERSION() v, CURRENT_USER() u, @@character_set_server cs, @@collation_server co, @@time_zone tz')->fetch();
out("connected: server={$info['v']} user={$info['u']} db=$name charset={$info['cs']}/{$info['co']} tz={$info['tz']}");

// Serialize concurrent runners.
$lock = (int)$pdo->query("SELECT GET_LOCK('umkm_migrate', 60)")->fetchColumn();
if ($lock !== 1) fail('could not acquire migration lock');

$pdo->exec("CREATE TABLE IF NOT EXISTS schema_migrations (
    version VARCHAR(190) NOT NULL PRIMARY KEY,
    applied_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

$applied = $pdo->query('SELECT version FROM schema_migrations')->fetchAll(PDO::FETCH_COLUMN);
$files = glob(__DIR__ . '/migrations/*.sql') ?: [];
sort($files, SORT_STRING);

foreach ($files as $file) {
    $version = basename($file, '.sql');
    if (in_array($version, $applied, true)) { out("skip $version (already applied)"); continue; }

    // Strip "--" comment lines, split on ";" at end of line.
    $sql = preg_replace('/^\s*--.*$/m', '', file_get_contents($file));
    $stmts = array_filter(array_map('trim', preg_split('/;\s*(?:\r?\n|$)/', $sql)), 'strlen');

    out("applying $version (" . count($stmts) . ' statements)');
    try {
        foreach ($stmts as $stmt) $pdo->exec($stmt); // DDL auto-commits; no wrapping transaction
    } catch (PDOException $e) {
        fail("$version failed: " . $e->getMessage());
    }
    $pdo->prepare('INSERT INTO schema_migrations(version) VALUES(?)')->execute([$version]);
}
out('schema up to date');

// Admin seed: create only if the email does not exist yet (never overwrites an existing account).
$email = trim((string)getenv('ADMIN_EMAIL'));
$aname = trim((string)getenv('ADMIN_NAME'));
$apass = (string)getenv('ADMIN_PASSWORD');

if ($email === '' && $aname === '' && $apass === '') {
    $has = (int)$pdo->query("SELECT COUNT(*) FROM users WHERE role='admin'")->fetchColumn();
    if ($has === 0) fail('no admin exists: set ADMIN_EMAIL, ADMIN_NAME and ADMIN_PASSWORD');
    out('ADMIN_* not set; existing admin kept');
} else {
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) fail('ADMIN_EMAIL is not a valid email');
    if ($aname === '') fail('ADMIN_NAME is empty');
    if (strlen($apass) < 8) fail('ADMIN_PASSWORD must be at least 8 characters');

    $st = $pdo->prepare('SELECT id FROM users WHERE email = ?');
    $st->execute([$email]);
    if ($st->fetchColumn()) {
        out('admin seed skipped: user with ADMIN_EMAIL already exists');
    } else {
        $pdo->prepare("INSERT INTO users(name,email,password,role) VALUES(?,?,?,'admin')")
            ->execute([$aname, $email, password_hash($apass, PASSWORD_DEFAULT)]);
        out('admin account created');
    }
}

// State report (counts only, no personal data).
$tables = (int)$pdo->query('SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE()')->fetchColumn();
$vers   = $pdo->query('SELECT version FROM schema_migrations ORDER BY version')->fetchAll(PDO::FETCH_COLUMN);
$roles  = $pdo->query('SELECT role, COUNT(*) c FROM users GROUP BY role')->fetchAll(PDO::FETCH_KEY_PAIR);
$pending = count($files) - count($vers);
out("state: tables=$tables migrations_applied=" . count($vers) . " pending=$pending [" . implode(', ', $vers) . ']');
out('state: users by role: ' . ($roles ? implode(', ', array_map(fn($k, $v) => "$k=$v", array_keys($roles), $roles)) : 'none'));

$pdo->query("SELECT RELEASE_LOCK('umkm_migrate')");
out('done');
