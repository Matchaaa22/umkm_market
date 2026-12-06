<?php
// Post-start self-check (stage 3): runs in the background once Apache accepts connections.
// Probes the app over HTTP from inside the container, then prints the overall verdict.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

$base = rtrim(getenv('SELFCHECK_BASE') ?: 'http://127.0.0.1:80', '/');
$fails = 0; $total = 0;

function lg(string $lvl, string $msg): void {
    echo '[' . gmdate('Y-m-d\TH:i:s\Z') . '] [deploy] ' . str_pad($lvl, 4) . " $msg\n";
}
function req(string $path, string $method = 'GET'): array {
    global $base;
    $ctx = stream_context_create(['http' => [
        'method' => $method, 'follow_location' => 0, 'ignore_errors' => true, 'timeout' => 8,
        'header' => "Content-Type: application/x-www-form-urlencoded\r\n", 'content' => '',
    ]]);
    $body = @file_get_contents($base . $path, false, $ctx);
    $code = 0;
    if (!empty($http_response_header[0]) && preg_match('#HTTP/\S+\s+(\d{3})#', $http_response_header[0], $m)) $code = (int)$m[1];
    return [$code, (string)$body];
}
function expect(string $label, string $path, array $codes, ?callable $bodyOk = null, string $method = 'GET'): void {
    global $fails, $total;
    $total++;
    [$code, $body] = req($path, $method);
    $ok = in_array($code, $codes, true) && (!$bodyOk || $bodyOk($body));
    if (!$ok) $fails++;
    lg($ok ? 'PASS' : 'FAIL', sprintf('%-34s %s %-28s -> HTTP %d (expected %s)', $label, $method, $path, $code, implode('/', $codes)));
}

echo "\n===== DEPLOY REPORT: 3/3 SELFCHECK (HTTP, from inside the container) =====\n";

// Wait for Apache (up to 60 s).
$up = false;
for ($i = 0; $i < 30 && !$up; $i++) {
    [$c] = req('/');
    if ($c > 0) $up = true; else sleep(2);
}
if (!$up) {
    lg('FAIL', "apache did not answer on $base within 60 s");
    echo "\n===== DEPLOY REPORT END (overall: FAILED - web server not responding) =====\n";
    exit(0);
}
lg('INFO', "apache answering on $base");

// App works
expect('home page renders + DB reachable', '/', [200], fn($b) => stripos($b, 'Koneksi database gagal') === false);
expect('login page', '/login.php', [200]);
expect('static asset served', '/assets/style.css', [200]);
expect('auth required (redirect)', '/account.php', [302]);
expect('CSRF enforced on POST', '/login.php', [419], null, 'POST');
foreach (['/seller.php', '/campaign.php', '/analytics.php', '/seller_orders.php', '/orders.php', '/admin.php'] as $p)
    expect('protected page redirects (logged out)', $p, [302]);

// Must NOT be publicly reachable
foreach (['/Dockerfile', '/docker-compose.yml', '/.env.example', '/.gitattributes', '/database.sql', '/BRIEF.md', '/db/migrate.php', '/db/reset_password.php', '/docker/entrypoint.sh'] as $p)
    expect('hidden file', $p, [403, 404]);
expect('no directory listing', '/uploads/', [403, 404]);
expect('no directory listing', '/uploads/products/', [403, 404]);

lg('INFO', 'note: public URL / TLS / domain routing (Traefik) cannot be checked from inside the container; test it in a browser');

$pre = (int)@file_get_contents('/tmp/deploy_preflight_fails');
lg('INFO', "selfcheck finished: " . ($total - $fails) . "/$total passed; preflight fails=$pre");
$ok = ($fails === 0 && $pre === 0);
echo "\n===== DEPLOY REPORT END (overall: " . ($ok ? 'READY' : 'DEGRADED - see FAIL lines above') . ") =====\n";
exit(0);
