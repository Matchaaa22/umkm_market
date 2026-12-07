<?php
require_once 'functions.php';
require_login();

$user = current_user();
$role = $user['role'];

if (!in_array($role, ['customer', 'seller'], true)) {
    exit('Halaman tidak dapat diakses.');
}

// =====================================================
// FUNGSI LABEL
// =====================================================

function paymentLabel($method) {
    $labels = [
        'cod' => 'Bayar di Tempat (COD)',
        'transfer_bca' => 'Transfer BCA',
        'transfer_bri' => 'Transfer BRI',
        'transfer_mandiri' => 'Transfer Mandiri',
        'qris' => 'QRIS',
        'dana' => 'DANA',
        'ovo' => 'OVO',
        'gopay' => 'GoPay'
    ];

    return $labels[$method] ?? 'Tidak diketahui';
}

function shippingLabel($method) {
    $labels = [
        'regular' => 'Reguler',
        'express' => 'Express',
        'pickup' => 'Ambil di Toko'
    ];

    return $labels[$method] ?? 'Tidak diketahui';
}

function statusBadge($status) {
    $badges = [
        'pending' => 'warning',
        'paid' => 'info',
        'processing' => 'primary',
        'shipped' => 'info',
        'completed' => 'success',
        'cancelled' => 'danger'
    ];

    return $badges[strtolower($status)] ?? 'secondary';
}

function statusLabel($status) {
    $labels = [
        'pending' => 'Menunggu Konfirmasi',
        'paid' => 'Sudah Dibayar',
        'processing' => 'Sedang Diproses',
        'shipped' => 'Sedang Dikirim',
        'completed' => 'Selesai',
        'cancelled' => 'Dibatalkan'
    ];

    return $labels[strtolower($status)] ?? ucfirst($status);
}

// =====================================================
// FITUR BELI LAGI KHUSUS PEMBELI
// =====================================================

if (
    $role === 'customer' &&
    $_SERVER['REQUEST_METHOD'] === 'POST' &&
    ($_POST['action'] ?? '') === 'buy_again'
) {
    verify_csrf();

    $order_id = (int)($_POST['order_id'] ?? 0);

    // Pastikan pesanan milik pembeli yang login
    $checkOrder = $pdo->prepare("
        SELECT id
        FROM orders
        WHERE id = ? AND user_id = ?
    ");

    $checkOrder->execute([$order_id, $user['id']]);

    if (!$checkOrder->fetch()) {
        $_SESSION['order_message'] = 'Pesanan tidak ditemukan.';
        header('Location: orders.php');
        exit;
    }

    // Ambil produk dari pesanan sebelumnya
    $getItems = $pdo->prepare("
        SELECT
            oi.product_id,
            oi.variant_id,
            oi.quantity,
            p.name,
            p.stock
        FROM order_items oi
        JOIN products p ON p.id = oi.product_id
        WHERE oi.order_id = ?
    ");

    $getItems->execute([$order_id]);
    $items = $getItems->fetchAll(PDO::FETCH_ASSOC);

    if (!$items) {
        $_SESSION['order_message'] = 'Produk dari pesanan sebelumnya tidak ditemukan.';
        header('Location: orders.php');
        exit;
    }

    if (!isset($_SESSION['cart'])) {
        $_SESSION['cart'] = [];
    }

    if (!isset($_SESSION['cart_variants'])) {
        $_SESSION['cart_variants'] = [];
    }

    $added = 0;
    $unavailable = 0;

    foreach ($items as $item) {

        $product_id = (int)$item['product_id'];
        $variant_id = !empty($item['variant_id'])
            ? (int)$item['variant_id']
            : 0;

        $stock = (int)$item['stock'];

        // Periksa stok variasi jika ada
        if ($variant_id > 0) {

            $variantCheck = $pdo->prepare("
                SELECT stock
                FROM product_variants
                WHERE id = ? AND product_id = ?
            ");

            $variantCheck->execute([$variant_id, $product_id]);
            $variant = $variantCheck->fetch(PDO::FETCH_ASSOC);

            if (!$variant) {
                $unavailable++;
                continue;
            }

            $stock = (int)$variant['stock'];
        }

        if ($stock <= 0) {
            $unavailable++;
            continue;
        }

        $oldQty = (int)($_SESSION['cart'][$product_id] ?? 0);

        $newQty = min(
            $oldQty + (int)$item['quantity'],
            $stock
        );

        $_SESSION['cart'][$product_id] = $newQty;

        if ($variant_id > 0) {
            $_SESSION['cart_variants'][$product_id] = $variant_id;
        } else {
            unset($_SESSION['cart_variants'][$product_id]);
        }

        $added++;
    }

    if ($added > 0) {

        $_SESSION['order_message'] =
            $added . ' produk berhasil dimasukkan ke keranjang. ' .
            ($unavailable > 0
                ? $unavailable . ' produk tidak tersedia atau stok habis.'
                : 'Silakan periksa keranjang sebelum checkout.');

    } else {

        $_SESSION['order_message'] =
            'Tidak ada produk yang bisa dibeli kembali karena stok habis atau produk tidak tersedia.';
    }

    header('Location: cart.php');
    exit;
}

// =====================================================
// PROSES UPDATE STATUS OLEH PENJUAL
// =====================================================

if ($role === 'seller' && $_SERVER['REQUEST_METHOD'] === 'POST') {

    verify_csrf();

    $order_id = (int)($_POST['order_id'] ?? 0);
    $new_status = $_POST['status'] ?? '';

    $allowed_status = [
        'processing',
        'shipped',
        'completed',
        'cancelled'
    ];

    if (!in_array($new_status, $allowed_status, true)) {

        $_SESSION['order_message'] = 'Status pesanan tidak valid.';

    } else {

        // Pastikan pesanan memiliki produk dari toko penjual
        $check = $pdo->prepare("
            SELECT o.id
            FROM orders o
            WHERE o.id = ?
            AND EXISTS (
                SELECT 1
                FROM order_items oi
                JOIN products p ON p.id = oi.product_id
                JOIN stores s ON s.id = p.store_id
                WHERE oi.order_id = o.id
                AND s.user_id = ?
            )
        ");

        $check->execute([$order_id, $user['id']]);

        if ($check->fetch()) {

            $update = $pdo->prepare("
                UPDATE orders
                SET status = ?
                WHERE id = ?
            ");

            $update->execute([$new_status, $order_id]);

            // Pesanan dibatalkan: kembalikan kuota & jatah pakai voucher
            if ($new_status === 'cancelled') {
                release_voucher_usage($pdo, $order_id);
            }

            $_SESSION['order_message'] =
                'Status pesanan berhasil diperbarui.';

        } else {

            $_SESSION['order_message'] =
                'Pesanan tidak ditemukan atau bukan milik toko kamu.';
        }
    }

    header('Location: orders.php');
    exit;
}

// =====================================================
// AMBIL DATA PESANAN
// =====================================================

$orders = [];
$store = null;
$activeOrders = [];
$historyOrders = [];

if ($role === 'seller') {

    // Ambil toko milik penjual
    $storeQuery = $pdo->prepare("
        SELECT *
        FROM stores
        WHERE user_id = ?
        LIMIT 1
    ");

    $storeQuery->execute([$user['id']]);
    $store = $storeQuery->fetch(PDO::FETCH_ASSOC);

    if ($store) {

        $st = $pdo->prepare("
            SELECT DISTINCT
                o.*,
                u.name AS customer_name
            FROM orders o
            JOIN users u ON u.id = o.user_id
            JOIN order_items oi ON oi.order_id = o.id
            JOIN products p ON p.id = oi.product_id
            WHERE p.store_id = ?
            ORDER BY o.created_at DESC
        ");

        $st->execute([$store['id']]);
        $orders = $st->fetchAll(PDO::FETCH_ASSOC);
    }

    $page_title = 'Pesanan Masuk';

} else {

    // Ambil pesanan milik pembeli
    $st = $pdo->prepare("
        SELECT *
        FROM orders
        WHERE user_id = ?
        ORDER BY created_at DESC
    ");

    $st->execute([$user['id']]);
    $orders = $st->fetchAll(PDO::FETCH_ASSOC);

    // Pisahkan pesanan aktif dan riwayat
    foreach ($orders as $order) {

        $status = strtolower($order['status']);

        if (in_array($status, ['completed', 'cancelled'], true)) {
            $historyOrders[] = $order;
        } else {
            $activeOrders[] = $order;
        }
    }

    $page_title = 'Pesanan Saya';
}

include 'header.php';
?>

<div class="container py-4">

    <!-- ================================================= -->
    <!-- JUDUL HALAMAN -->
    <!-- ================================================= -->

    <?php if ($role === 'seller'): ?>

        <h1 class="h3 fw-bold mb-2">Pesanan Masuk</h1>

        <p class="text-muted mb-4">
            Kelola pesanan pembeli yang masuk ke toko kamu.
        </p>

    <?php else: ?>

        <h1 class="h3 fw-bold mb-2">Pesanan Saya</h1>

        <p class="text-muted mb-4">
            Pantau status pesanan dan lihat riwayat belanja kamu.
        </p>

    <?php endif; ?>


    <!-- NOTIFIKASI -->
    <?php if (!empty($_SESSION['order_message'])): ?>

        <div class="alert alert-info alert-dismissible fade show">

            <?= e($_SESSION['order_message']) ?>

            <button type="button"
                    class="btn-close"
                    data-bs-dismiss="alert"></button>

        </div>

        <?php unset($_SESSION['order_message']); ?>

    <?php endif; ?>


    <!-- TOKO PENJUAL BELUM ADA -->
    <?php if ($role === 'seller' && !$store): ?>

        <div class="alert alert-warning">
            Toko kamu belum tersedia. Silakan lengkapi data toko terlebih dahulu.
        </div>


    <!-- PEMBELI ATAU PENJUAL BELUM MEMILIKI PESANAN -->
    <?php elseif (!$orders): ?>

        <div class="card border-0 shadow-sm text-center p-5">

            <div class="mb-3">
                <i class="bi bi-bag-x text-secondary"
                   style="font-size:45px;"></i>
            </div>

            <h5>
                <?= $role === 'seller'
                    ? 'Belum Ada Pesanan Masuk'
                    : 'Belum Ada Pesanan' ?>
            </h5>

            <p class="text-muted">
                <?= $role === 'seller'
                    ? 'Pesanan dari pembeli akan muncul di halaman ini.'
                    : 'Kamu belum memiliki pesanan. Yuk, mulai belanja produk UMKM!' ?>
            </p>

            <?php if ($role === 'customer'): ?>

                <a href="index.php" class="btn btn-primary">
                    <i class="bi bi-shop me-1"></i>
                    Mulai Belanja
                </a>

            <?php endif; ?>

        </div>


    <?php else: ?>

        <!-- ================================================= -->
        <!-- KELOMPOK PESANAN -->
        <!-- ================================================= -->

        <?php

        if ($role === 'customer') {

            $orderGroups = [
                'Pesanan Aktif' => $activeOrders,
                'Riwayat Order' => $historyOrders
            ];

        } else {

            $orderGroups = [
                'Daftar Pesanan Pembeli' => $orders
            ];
        }

        ?>


        <?php foreach ($orderGroups as $groupTitle => $groupOrders): ?>

            <div class="d-flex align-items-center justify-content-between mb-3 mt-4">

                <h5 class="fw-bold mb-0">
                    <?= e($groupTitle) ?>
                </h5>

                <span class="badge bg-secondary">
                    <?= count($groupOrders) ?> Pesanan
                </span>

            </div>


            <?php if (empty($groupOrders)): ?>

                <div class="card border-0 shadow-sm p-4 text-center mb-4">

                    <i class="bi bi-inbox text-secondary mb-2"
                       style="font-size:35px;"></i>

                    <p class="text-muted mb-0">
                        <?= $groupTitle === 'Riwayat Order'
                            ? 'Belum ada riwayat pesanan.'
                            : 'Belum ada pesanan aktif.' ?>
                    </p>

                </div>


            <?php else: ?>


                <?php foreach ($groupOrders as $o): ?>

                    <?php

                    // Ambil detail produk
                    if ($role === 'seller') {

                        $items = $pdo->prepare("
                            SELECT
                                oi.*,
                                p.name AS product_name,
                                p.image_url
                            FROM order_items oi
                            JOIN products p ON p.id = oi.product_id
                            WHERE oi.order_id = ?
                            AND p.store_id = ?
                        ");

                        $items->execute([
                            $o['id'],
                            $store['id']
                        ]);

                    } else {

                        $items = $pdo->prepare("
                            SELECT
                                oi.*,
                                p.name AS product_name,
                                p.image_url
                            FROM order_items oi
                            LEFT JOIN products p ON p.id = oi.product_id
                            WHERE oi.order_id = ?
                        ");

                        $items->execute([$o['id']]);
                    }

                    $orderItems = $items->fetchAll(PDO::FETCH_ASSOC);

                    $status = strtolower($o['status']);
                    $badge = statusBadge($status);

                    ?>


                    <div class="card border-0 shadow-sm mb-4">

                        <!-- HEADER PESANAN -->
                        <div class="card-header bg-white d-flex justify-content-between align-items-center flex-wrap gap-2">

                            <div>

                                <strong>
                                    Pesanan #<?= (int)$o['id'] ?>
                                </strong>

                                <div class="small text-muted">
                                    <?= e($o['created_at']) ?>
                                </div>

                            </div>

                            <span class="badge bg-<?= $badge ?> px-3 py-2">
                                <?= e(statusLabel($status)) ?>
                            </span>

                        </div>


                        <div class="card-body">


                            <!-- ================================================= -->
                            <!-- TRACKING STATUS KHUSUS PEMBELI -->
                            <!-- ================================================= -->

                            <?php if ($role === 'customer'): ?>

                                <?php

                                $steps = [
                                    'pending' => 'Menunggu',
                                    'paid' => 'Dibayar',
                                    'processing' => 'Diproses',
                                    'shipped' => 'Dikirim',
                                    'completed' => 'Selesai'
                                ];

                                $stepKeys = array_keys($steps);
                                $currentStep = array_search($status, $stepKeys);

                                ?>

                                <div class="mb-4">

                                    <h6 class="fw-bold mb-3">
                                        <i class="bi bi-truck me-2"></i>
                                        Status Pesanan
                                    </h6>


                                    <?php if ($status === 'cancelled'): ?>

                                        <div class="alert alert-danger mb-0">

                                            <i class="bi bi-x-circle me-2"></i>

                                            Pesanan ini telah dibatalkan.

                                        </div>

                                    <?php else: ?>

                                        <?php
                                        $progress = ($currentStep === false)
                                            ? 0
                                            : ($currentStep / 4) * 100;
                                        ?>

                                        <div class="progress mb-3"
                                             style="height:8px;">

                                            <div class="progress-bar bg-success"
                                                 style="width:<?= $progress ?>%">
                                            </div>

                                        </div>


                                        <div class="row text-center g-2">

                                            <?php foreach ($steps as $key => $label): ?>

                                                <?php

                                                $index = array_search($key, $stepKeys);
                                                $done = $currentStep !== false && $currentStep >= $index;

                                                ?>

                                                <div class="col">

                                                    <div class="mb-1">

                                                        <?php if ($done): ?>

                                                            <i class="bi bi-check-circle-fill text-success fs-5"></i>

                                                        <?php else: ?>

                                                            <i class="bi bi-circle text-secondary fs-5"></i>

                                                        <?php endif; ?>

                                                    </div>

                                                    <small class="<?= $done ? 'text-success fw-bold' : 'text-muted' ?>">
                                                        <?= e($label) ?>
                                                    </small>

                                                </div>

                                            <?php endforeach; ?>

                                        </div>

                                    <?php endif; ?>


                                    <div class="small text-muted mt-3">

                                        Status terakhir:

                                        <strong>
                                            <?= e(statusLabel($status)) ?>
                                        </strong>

                                    </div>

                                </div>

                                <hr>

                            <?php endif; ?>


                            <!-- ================================================= -->
                            <!-- INFORMASI PEMBELI KHUSUS PENJUAL -->
                            <!-- ================================================= -->

                            <?php if ($role === 'seller'): ?>

                                <div class="bg-light rounded p-3 mb-4">

                                    <h6 class="fw-bold mb-2">

                                        <i class="bi bi-person-circle me-2"></i>

                                        Informasi Pembeli

                                    </h6>

                                    <p class="mb-1">

                                        Nama Akun:

                                        <strong>
                                            <?= e($o['customer_name'] ?? '-') ?>
                                        </strong>

                                    </p>

                                    <p class="mb-1">

                                        Nama Penerima:

                                        <?= e($o['recipient_name'] ?? '-') ?>

                                    </p>

                                    <p class="mb-0">

                                        Nomor Telepon:

                                        <?= e($o['phone'] ?? '-') ?>

                                    </p>

                                </div>

                            <?php endif; ?>


                            <!-- ================================================= -->
                            <!-- DETAIL PRODUK -->
                            <!-- ================================================= -->

                            <h6 class="fw-bold mb-3">
                                Detail Produk
                            </h6>


                            <?php foreach ($orderItems as $item): ?>

                                <div class="d-flex justify-content-between align-items-center border-bottom py-3 gap-3">

                                    <div class="d-flex align-items-center gap-3">

                                        <?php if (!empty($item['image_url'])): ?>

                                            <img
                                                src="<?= e($item['image_url']) ?>"
                                                alt="Produk"
                                                style="width:65px;height:65px;object-fit:cover;border-radius:8px;"
                                            >

                                        <?php endif; ?>


                                        <div>

                                            <strong>
                                                <?= e($item['product_name'] ?? 'Produk tidak tersedia') ?>
                                            </strong>


                                            <?php if (!empty($item['variation_name'])): ?>

                                                <div class="small text-muted">

                                                    Variasi:

                                                    <?= e($item['variation_name']) ?>

                                                </div>

                                            <?php endif; ?>


                                            <div class="small text-muted">

                                                <?= (int)$item['quantity'] ?> x

                                                <?= rupiah($item['price']) ?>

                                            </div>

                                        </div>

                                    </div>


                                    <strong class="text-nowrap">

                                        <?= rupiah(
                                            $item['quantity'] * $item['price']
                                        ) ?>

                                    </strong>

                                </div>

                            <?php endforeach; ?>


                            <!-- ================================================= -->
                            <!-- INFORMASI PENGIRIMAN DAN PEMBAYARAN -->
                            <!-- ================================================= -->

                            <div class="row mt-4">

                                <div class="col-md-6 mb-3">

                                    <h6 class="fw-bold">
                                        Informasi Pengiriman
                                    </h6>

                                    <p class="mb-1">

                                        Penerima:

                                        <?= e($o['recipient_name'] ?? '-') ?>

                                    </p>

                                    <p class="mb-1">

                                        Telepon:

                                        <?= e($o['phone'] ?? '-') ?>

                                    </p>

                                    <p class="mb-1">

                                        Alamat:

                                        <?= nl2br(e($o['shipping_address'] ?? '-')) ?>

                                    </p>

                                    <p class="mb-1">

                                        Pengiriman:

                                        <?= e(shippingLabel($o['shipping_method'] ?? '')) ?>

                                    </p>

                                </div>


                                <div class="col-md-6 mb-3">

                                    <h6 class="fw-bold">
                                        Informasi Pembayaran
                                    </h6>

                                    <p class="mb-1">

                                        Metode:

                                        <?= e(paymentLabel($o['payment_method'] ?? '')) ?>

                                    </p>


                                    <?php if (!empty($o['voucher_code'])): ?>

                                        <p class="mb-1">

                                            Voucher:

                                            <?= e($o['voucher_code']) ?>

                                        </p>

                                    <?php endif; ?>


                                    <?php if (!empty($o['notes'])): ?>

                                        <p class="mb-1">

                                            Catatan:

                                            <?= nl2br(e($o['notes'])) ?>

                                        </p>

                                    <?php endif; ?>

                                </div>

                            </div>


                            <hr>


                            <!-- ================================================= -->
                            <!-- TOTAL PEMBAYARAN -->
                            <!-- ================================================= -->

                            <div class="ms-auto" style="max-width:350px">

                                <div class="d-flex justify-content-between mb-2">

                                    <span>Subtotal</span>

                                    <span>

                                        <?= rupiah(
                                            $o['total_amount']
                                            - ($o['shipping_cost'] ?? 0)
                                            + ($o['discount_amount'] ?? 0)
                                        ) ?>

                                    </span>

                                </div>


                                <div class="d-flex justify-content-between mb-2">

                                    <span>Ongkos Kirim</span>

                                    <span>
                                        <?= rupiah($o['shipping_cost'] ?? 0) ?>
                                    </span>

                                </div>


                                <?php if (!empty($o['discount_amount'])): ?>

                                    <div class="d-flex justify-content-between mb-2 text-success">

                                        <span>Diskon</span>

                                        <span>
                                            -<?= rupiah($o['discount_amount']) ?>
                                        </span>

                                    </div>

                                <?php endif; ?>


                                <div class="d-flex justify-content-between fw-bold fs-5">

                                    <span>Total Pembayaran</span>

                                    <span class="text-primary">
                                        <?= rupiah($o['total_amount']) ?>
                                    </span>

                                </div>

                            </div>


                            <!-- ================================================= -->
                            <!-- TINDAKAN KHUSUS PENJUAL -->
                            <!-- ================================================= -->

                            <?php if ($role === 'seller'): ?>

                                <hr>

                                <div class="bg-light rounded p-3">

                                    <h6 class="fw-bold mb-3">

                                        <i class="bi bi-gear me-2"></i>

                                        Tindakan Pesanan

                                    </h6>


                                    <?php if (!in_array($status, ['completed', 'cancelled'], true)): ?>

                                        <form method="POST"
                                              class="row g-2 align-items-end">

                                            <input type="hidden"
                                                   name="csrf"
                                                   value="<?= e(csrf_token()) ?>">

                                            <input type="hidden"
                                                   name="order_id"
                                                   value="<?= (int)$o['id'] ?>">


                                            <div class="col-md-8">

                                                <label class="form-label">
                                                    Ubah Status Pesanan
                                                </label>

                                                <select name="status"
                                                        class="form-select"
                                                        required>

                                                    <option value="processing"
                                                        <?= $status === 'processing' ? 'selected' : '' ?>>
                                                        Diproses
                                                    </option>

                                                    <option value="shipped"
                                                        <?= $status === 'shipped' ? 'selected' : '' ?>>
                                                        Dikirim
                                                    </option>

                                                    <option value="completed">
                                                        Selesai
                                                    </option>

                                                    <option value="cancelled">
                                                        Batalkan Pesanan
                                                    </option>

                                                </select>

                                            </div>


                                            <div class="col-md-4">

                                                <button type="submit"
                                                        class="btn btn-primary w-100">

                                                    <i class="bi bi-save me-1"></i>

                                                    Simpan Status

                                                </button>

                                            </div>

                                        </form>

                                    <?php else: ?>

                                        <div class="text-muted small">

                                            Pesanan ini sudah

                                            <?= e(statusLabel($status)) ?>.

                                            Tidak ada tindakan lanjutan.

                                        </div>

                                    <?php endif; ?>

                                </div>

                            <?php endif; ?>


                            <!-- ================================================= -->
                            <!-- FITUR BELI LAGI KHUSUS PEMBELI -->
                            <!-- ================================================= -->

                            <?php if (
                                $role === 'customer' &&
                                in_array($status, ['completed', 'cancelled'], true)
                            ): ?>

                                <hr>

                                <div class="d-flex justify-content-between align-items-center flex-wrap gap-3">

                                    <div>

                                        <strong>
                                            Ingin membeli produk ini lagi?
                                        </strong>

                                        <div class="small text-muted">
                                            Masukkan kembali produk ke keranjang.
                                        </div>

                                    </div>


                                    <form method="POST">

                                        <input type="hidden"
                                               name="csrf"
                                               value="<?= e(csrf_token()) ?>">

                                        <input type="hidden"
                                               name="action"
                                               value="buy_again">

                                        <input type="hidden"
                                               name="order_id"
                                               value="<?= (int)$o['id'] ?>">


                                        <button type="submit"
                                                class="btn btn-primary">

                                            <i class="bi bi-cart-plus me-1"></i>

                                            Beli Lagi

                                        </button>

                                    </form>

                                </div>

                            <?php endif; ?>


                        </div>

                    </div>

                <?php endforeach; ?>

            <?php endif; ?>

        <?php endforeach; ?>

    <?php endif; ?>

</div>

<?php include 'footer.php'; ?>