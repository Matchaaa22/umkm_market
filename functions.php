<?php
require_once __DIR__ . '/config.php';

function e($value) { return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8'); }
function rupiah($value) { return 'Rp' . number_format((float)$value, 0, ',', '.'); }
function redirect($url) { header("Location: $url"); exit; }
function current_user() { return $_SESSION['user'] ?? null; }
function require_login() {
    if (!current_user()) redirect('login.php');
}
function require_role($role) {
    require_login();
    if (current_user()['role'] !== $role) {
        http_response_code(403);
        exit('Akses ditolak.');
    }
}
function flash($message, $type='success') {
    $_SESSION['flash'] = ['message'=>$message, 'type'=>$type];
}
function show_flash() {
    if (!empty($_SESSION['flash'])) {
        $f = $_SESSION['flash']; unset($_SESSION['flash']);
        echo '<div class="alert alert-'.e($f['type']).'">'.e($f['message']).'</div>';
    }
}
function csrf_token() {
    if (empty($_SESSION['csrf'])) $_SESSION['csrf'] = bin2hex(random_bytes(32));
    return $_SESSION['csrf'];
}
function verify_csrf() {
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $sent = $_POST['csrf'] ?? '';
        $known = $_SESSION['csrf'] ?? '';
        // Reject when the session has no token yet: hash_equals('', '') would otherwise pass.
        if ($known === '' || !is_string($sent) || !hash_equals($known, $sent)) {
            http_response_code(419); exit('Permintaan tidak valid. Muat ulang halaman.');
        }
    }
}
function cart_count() {
    return array_sum($_SESSION['cart'] ?? []);
}
