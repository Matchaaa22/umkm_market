<?php
require_once 'functions.php';
require_role('seller');

$st = $pdo->prepare(
    "SELECT id FROM stores WHERE user_id=?"
);
$st->execute([current_user()['id']]);
$store = $st->fetch();

if (!$store) exit('Toko tidak ditemukan.');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();

    $order_id = (int)$_POST['order_id'];
    $status = $_POST['status'];

    $allowed = [
        'processing',
        'shipped',
        'completed',
        'cancelled'
    ];

    if (!in_array($status, $allowed, true)) {
        exit('Status tidak valid.');
    }

    $sql = "UPDATE orders o
    SET o.status = ?
    WHERE o.id = ?
    AND o.status IN ('pending','paid','processing','shipped')
    AND EXISTS (
        SELECT 1 FROM order_items oi
        JOIN products p ON p.id = oi.product_id
        WHERE oi.order_id = o.id
        AND p.store_id = ?
    )";

    $stmt = $pdo->prepare($sql);
    $stmt->execute([
        $status,
        $order_id,
        $store['id']
    ]);

    // Pesanan dibatalkan: kembalikan kuota & jatah pakai voucher
    if ($status === 'cancelled' && $stmt->rowCount() > 0) {
        release_voucher_usage($pdo, $order_id);
    }

    flash('Status pesanan diperbarui.');
    redirect('seller_orders.php');
}

$sql = "SELECT DISTINCT
o.id, u.name AS customer,
o.total_amount, o.status, o.created_at
FROM orders o
JOIN users u ON u.id = o.user_id
JOIN order_items oi ON oi.order_id = o.id
JOIN products p ON p.id = oi.product_id
WHERE p.store_id = ?
ORDER BY o.created_at DESC";

$stmt = $pdo->prepare($sql);
$stmt->execute([$store['id']]);

$page_title = 'Pesanan Pelanggan';
include 'header.php';
?>

<h2>Pesanan Pelanggan</h2>

<div class="table-responsive">
<table class="table table-bordered bg-white">
<thead>
<tr>
<th>ID</th>
<th>Pelanggan</th>
<th>Total Pesanan</th>
<th>Status</th>
<th>Tanggal</th>
<th>Aksi</th>
</tr>
</thead>
<tbody>

<?php foreach ($stmt as $order): ?>
<tr>
<td>#<?= (int)$order['id'] ?></td>
<td><?= e($order['customer']) ?></td>
<td><?= rupiah($order['total_amount']) ?></td>
<td><?= e($order['status']) ?></td>
<td><?= e($order['created_at']) ?></td>
<td>
<form method="POST">
<input type="hidden" name="csrf"
value="<?= e(csrf_token()) ?>">
<input type="hidden" name="order_id"
value="<?= (int)$order['id'] ?>">

<select name="status" class="form-select mb-2">
<option value="processing">Diproses</option>
<option value="shipped">Dikirim</option>
<option value="completed">Selesai</option>
<option value="cancelled">Dibatalkan</option>
</select>

<button class="btn btn-sm btn-primary">
Update
</button>
</form>
</td>
</tr>
<?php endforeach; ?>

</tbody>
</table>
</div>

<?php include 'footer.php'; ?>
