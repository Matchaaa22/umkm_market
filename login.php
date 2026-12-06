<?php
require_once 'functions.php';
$page_title='Masuk';
if ($_SERVER['REQUEST_METHOD']==='POST') {
 verify_csrf();
 $st=$pdo->prepare("SELECT * FROM users WHERE email=?"); $st->execute([trim($_POST['email']??'')]); $u=$st->fetch();
 if ($u && password_verify($_POST['password']??'', $u['password'])) {
  session_regenerate_id(true);
  $_SESSION['user']=['id'=>(int)$u['id'],'name'=>$u['name'],'email'=>$u['email'],'role'=>$u['role']];
  if($u['role']==='admin') redirect('admin.php');
  if($u['role']==='seller') redirect('seller.php');
  redirect('index.php');
 } else flash('Email atau password salah.','danger');
}
include 'header.php';
?>
<div class="row justify-content-center"><div class="col-md-5"><div class="card shadow-sm border-0"><div class="card-body p-4">
<h1 class="h3 mb-3">Masuk UMKM Market</h1>
<form method="post"><input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
<div class="mb-3"><label class="form-label">Email</label><input type="email" name="email" class="form-control" required></div>
<div class="mb-3"><label class="form-label">Password</label><input type="password" name="password" class="form-control" required></div>
<button class="btn btn-primary w-100">Masuk</button></form>
<p class="small text-muted mt-3 mb-0">Belum punya akun? <a href="register.php">Daftar di sini</a>.</p>
</div></div></div></div>
<?php include 'footer.php'; ?>
