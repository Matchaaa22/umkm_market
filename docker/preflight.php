<?php
// Startup diagnostics (stage 1). Informational: always exits 0; problems are logged as FAIL/WARN.
// Never prints secrets (passwords are reported only as set/unset).
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

$fails = 0; $warns = 0;
function lg(string $lvl, string $msg): void {
    global $fails, $warns;
    if ($lvl === 'FAIL') $fails++;
    if ($lvl === 'WARN') $warns++;
    echo '[' . gmdate('Y-m-d\TH:i:s\Z') . '] [deploy] ' . str_pad($lvl, 4) . " $msg\n";
}
function banner(string $t): void { echo "\n===== DEPLOY REPORT: $t =====\n"; }
function check(bool $ok, string $label, string $okMsg = '', string $failMsg = '', string $failLvl = 'FAIL'): void {
    $ok ? lg('PASS', trim("$label $okMsg")) : lg($failLvl, trim("$label $failMsg"));
}

$root = getenv('APP_ROOT') ?: '/var/www/html';
$opt  = getenv('OPT_DB') ?: '/opt/db';

banner('1/3 PREFLIGHT');
lg('INFO', 'host=' . gethostname() . ' php=' . PHP_VERSION . ' os=' . PHP_OS . ' tz=' . date_default_timezone_get());
lg('INFO', 'commit=' . (getenv('SOURCE_COMMIT') ?: 'unknown'));

// --- PHP runtime
foreach (['pdo_mysql', 'fileinfo'] as $ext) check(extension_loaded($ext), "php extension $ext", 'loaded', 'MISSING');
foreach (['upload_max_filesize' => '4M', 'post_max_size' => '8M', 'display_errors' => '', 'expose_php' => '', 'output_buffering' => '4096'] as $k => $want) {
    $v = ini_get($k);
    lg('INFO', "php.ini $k=" . var_export($v, true));
}
check(ini_get('upload_max_filesize') === '4M', 'docker/php.ini applied', '(upload_max_filesize=4M)', '(upload_max_filesize=' . ini_get('upload_max_filesize') . ', expected 4M)', 'WARN');

// --- Environment (presence only)
$mask = function (string $e): string {
    $p = explode('@', $e, 2);
    return count($p) === 2 ? substr($p[0], 0, 1) . '***@' . $p[1] : '***';
};
foreach (['DB_HOST', 'DB_PORT', 'DB_NAME', 'DB_USER'] as $k) {
    $v = getenv($k);
    check($v !== false && $v !== '', "env $k", '=' . $v, 'not set (defaults will be used)', 'WARN');
}
check(getenv('DB_PASSWORD') !== false && getenv('DB_PASSWORD') !== '', 'env DB_PASSWORD', 'set', 'NOT SET');
$ae = (string)getenv('ADMIN_EMAIL');
check(filter_var($ae, FILTER_VALIDATE_EMAIL) !== false, 'env ADMIN_EMAIL', 'valid (' . $mask($ae) . ')', 'missing or invalid');
check(trim((string)getenv('ADMIN_NAME')) !== '', 'env ADMIN_NAME', 'set', 'NOT SET');
check(strlen((string)getenv('ADMIN_PASSWORD')) >= 8, 'env ADMIN_PASSWORD', 'set (>= 8 chars)', 'missing or shorter than 8 chars');

// --- Filesystem layout
foreach (['index.php', 'config.php', 'account.php', 'seller.php', 'assets/style.css'] as $f)
    check(is_file("$root/$f"), "web root file $f", 'present', 'MISSING');
foreach (['Dockerfile', 'docker', 'db', 'database.sql', '.env', '.env.example', '.gitattributes', '.gitignore', '.git', 'BRIEF.md', 'README.md', 'docker-compose.yml'] as $f)
    check(!file_exists("$root/$f"), "web root must not contain $f", 'absent', 'PRESENT (publicly downloadable)');
check(is_file("$opt/migrate.php") && is_file("$opt/reset_password.php"), "$opt scripts", 'present', 'MISSING');
$mig = glob("$opt/migrations/*.sql") ?: [];
check(count($mig) > 0, 'migration files', count($mig) . ' found: ' . implode(', ', array_map('basename', $mig)), 'NONE FOUND');
check(is_dir("$root/uploads/products"), 'uploads/products directory', 'present', 'MISSING');

// --- Database network reachability
$h = getenv('DB_HOST') ?: 'localhost'; $p = (int)(getenv('DB_PORT') ?: 3306);
$t0 = microtime(true);
$s = @fsockopen($h, $p, $en, $es, 3);
if ($s) { fclose($s); lg('PASS', sprintf('tcp %s:%d reachable (%.0f ms)', $h, $p, (microtime(true) - $t0) * 1000)); }
else lg('WARN', "tcp $h:$p not reachable yet ($es); migrate stage will retry for 60 s");

lg('INFO', "preflight finished: $fails fail, $warns warn");
@file_put_contents('/tmp/deploy_preflight_fails', (string)$fails);
exit(0);
