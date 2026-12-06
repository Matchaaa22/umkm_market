<?php
require_once 'functions.php';
$page_title = 'UMKM Market - Belanja Produk Lokal';
$q = trim($_GET['q'] ?? '');
$sql = "SELECT p.*, s.store_name FROM products p JOIN stores s ON p.store_id=s.id WHERE p.status='active' AND p.stock>0";
$params = [];
if ($q !== '') { $sql .= " AND (p.name LIKE ? OR p.description LIKE ? OR p.category LIKE ?)"; $params = ["%$q%","%$q%","%$q%"]; }
$sql .= " ORDER BY p.created_at DESC";
$stmt = $pdo->prepare($sql); $stmt->execute($params); $products = $stmt->fetchAll();
include 'header.php';
?>
<section class="hero mb-4">
 <div class="row align-items-center">
  <div class="col-lg-8">
   <h1 class="display-5 fw-bold">Dukung UMKM Lokal, Belanja Lebih Mudah.</h1>
   <p class="lead">Temukan produk lokal pilihan, promo menarik, dan toko UMKM dalam satu platform.</p>
   <a href="#produk" class="btn btn-warning btn-lg">Jelajahi Produk</a>
  </div>
  <div class="col-lg-4 text-lg-end mt-4 mt-lg-0"><span class="display-1">🛍️</span></div>
 </div>
</section>
<div class="row g-3 mb-4">
 <div class="col-md-4"><div class="bg-white p-3 rounded-3"><strong>Produk Lokal</strong><div class="text-muted small">Dukung usaha di sekitar kita</div></div></div>
 <div class="col-md-4"><div class="bg-white p-3 rounded-3"><strong>Promo UMKM</strong><div class="text-muted small">Temukan penawaran dari penjual</div></div></div>
 <div class="col-md-4"><div class="bg-white p-3 rounded-3"><strong>Belanja Praktis</strong><div class="text-muted small">Pesan produk melalui website</div></div></div>
</div>
<section id="produk">
 <div class="d-flex justify-content-between align-items-center mb-3">
  <h2 class="h3 mb-0">Produk UMKM</h2>
  <form class="d-flex" method="get"><input class="form-control me-2" name="q" placeholder="Cari produk..." value="<?= e($q) ?>"><button class="btn btn-dark">Cari</button></form>
 </div>
 <div class="row g-3">
 <?php foreach ($products as $p): ?>
  <div class="col-6 col-md-4 col-lg-3">
   <div class="card product-card shadow-sm">
    <img src="<?= e($p['image_url'] ?: 'https://placehold.co/600x400?text=Produk+UMKM') ?>" class="card-img-top" alt="<?= e($p['name']) ?>">
    <div class="card-body d-flex flex-column">
     <div class="small text-muted"><?= e($p['store_name']) ?> · <?= e($p['category']) ?></div>
     <h3 class="h6 mt-1"><?= e($p['name']) ?></h3>
     <div class="fw-bold text-primary mb-2"><?= rupiah($p['price']) ?></div>
     <div class="small text-muted mb-3">Stok: <?= (int)$p['stock'] ?></div>
     <a class="btn btn-outline-primary btn-sm mt-auto" href="product.php?id=<?= (int)$p['id'] ?>">Lihat Detail</a>
    </div>
   </div>
  </div>
 <?php endforeach; ?>
 <?php if (!$products): ?><div class="col-12"><div class="alert alert-info">Produk belum tersedia atau tidak ditemukan.</div></div><?php endif; ?>
 </div>
</section>
<?php include 'footer.php'; ?>
