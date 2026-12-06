<?php
require_once 'functions.php';
$page_title='Daftar Akun';
if ($_SERVER['REQUEST_METHOD']==='POST') {
 verify_csrf();
 $name=trim($_POST['name']??''); $email=trim($_POST['email']??'');
 $password=$_POST['password']??''; $role=$_POST['role']??'customer';
 if (!in_array($role,['customer','seller'],true)) $role='customer';
 if ($name==='' || !filter_var($email,FILTER_VALIDATE_EMAIL) || strlen($password)<8) {
  flash('Isi nama dan email dengan benar. Password minimal 8 karakter.','danger');
 } else {
  try {
   $pdo->beginTransaction();
   $st=$pdo->prepare("INSERT INTO users(name,email,password,role) VALUES(?,?,?,?)");
   $st->execute([$name,$email,password_hash($password,PASSWORD_DEFAULT),$role]);
   $uid=(int)$pdo->lastInsertId();
   if ($role==='seller') {
    $store=trim($_POST['store_name']??'');
    if ($store==='') throw new Exception('Nama toko wajib diisi untuk akun penjual.');
    $pdo->prepare("INSERT INTO stores(user_id,store_name,description) VALUES(?,?,?)")->execute([$uid,$store,'Toko UMKM baru']);
   }
   $pdo->commit(); flash('Akun berhasil dibuat. Silakan masuk.'); redirect('login.php');
  } catch (Throwable $e) { if($pdo->inTransaction())$pdo->rollBack(); flash($e instanceof PDOException?'Email sudah terdaftar.':$e->getMessage(),'danger'); }
 }
}
include 'header.php';
?>
<div class="row justify-content-center"><div class="col-md-6"><div class="card shadow-sm border-0"><div class="card-body p-4">
<h1 class="h3 mb-3">Buat Akun</h1>
<form method="post">
<input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
<div class="mb-3"><label class="form-label">Nama lengkap</label><input class="form-control" name="name" required></div>
<div class="mb-3"><label class="form-label">Email</label><input class="form-control" type="email" name="email" required></div>
<div class="mb-3"><label class="form-label">Password (minimal 8 karakter)</label><input class="form-control" type="password" name="password" minlength="8" required></div>
<div class="mb-3"><label class="form-label">Daftar sebagai</label><select class="form-select" name="role" id="role" onchange="document.getElementById('store').classList.toggle('d-none',this.value!=='seller')"><option value="customer">Pembeli</option><option value="seller">Penjual UMKM</option></select></div>
<div class="mb-3 d-none" id="store"><label class="form-label">Nama toko</label><input class="form-control" name="store_name"></div>
<button class="btn btn-primary w-100">Daftar</button>
</form>
</div></div></div></div>
<?php include 'footer.php'; ?>
