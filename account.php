<?php
require_once 'functions.php';
require_login();
$page_title = 'Akun Saya';
$user = current_user();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();

    $current = $_POST['current_password'] ?? '';
    $new     = $_POST['new_password'] ?? '';
    $confirm = $_POST['confirm_password'] ?? '';

    $st = $pdo->prepare('SELECT password FROM users WHERE id = ?');
    $st->execute([$user['id']]);
    $hash = $st->fetchColumn();

    if (!$hash || !password_verify($current, $hash)) {
        flash('Password saat ini salah.', 'danger');
    } elseif (strlen($new) < 8) {
        flash('Password baru minimal 8 karakter.', 'danger');
    } elseif ($new !== $confirm) {
        flash('Konfirmasi password baru tidak cocok.', 'danger');
    } elseif ($new === $current) {
        flash('Password baru harus berbeda dari password saat ini.', 'danger');
    } else {
        $pdo->prepare('UPDATE users SET password = ? WHERE id = ?')
            ->execute([password_hash($new, PASSWORD_DEFAULT), $user['id']]);
        session_regenerate_id(true);
        flash('Password berhasil diganti.');
    }
    redirect('account.php');
}

include 'header.php';
?>
<div class="row justify-content-center"><div class="col-md-6"><div class="card shadow-sm border-0"><div class="card-body p-4">
<h1 class="h3 mb-1">Akun Saya</h1>
<p class="text-muted small mb-4"><?= e($user['name']) ?> &middot; <?= e($user['email']) ?> &middot; <?= e($user['role']) ?></p>
<h2 class="h5 mb-3">Ganti Password</h2>
<form method="post" autocomplete="off">
<input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
<div class="mb-3"><label class="form-label">Password saat ini</label>
<input type="password" name="current_password" class="form-control" required autocomplete="current-password"></div>
<div class="mb-3"><label class="form-label">Password baru</label>
<input type="password" name="new_password" class="form-control" minlength="8" required autocomplete="new-password">
<div class="form-text">Minimal 8 karakter.</div></div>
<div class="mb-3"><label class="form-label">Konfirmasi password baru</label>
<input type="password" name="confirm_password" class="form-control" minlength="8" required autocomplete="new-password"></div>
<button class="btn btn-primary w-100">Simpan Password</button>
</form>
</div></div></div></div>
<?php include 'footer.php'; ?>
