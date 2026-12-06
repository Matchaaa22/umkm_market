<?php
require_once 'functions.php';

/* ==========================================
   AMBIL DATA KERANJANG
========================================== */
$cart = $_SESSION['cart'] ?? [];
$cartVariants = $_SESSION['cart_variants'] ?? [];

$items = [];
$total = 0;
$hasError = false;

/* ==========================================
   PROSES UPDATE DAN HAPUS
========================================== */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    verify_csrf();

    $id = (int)($_POST['product_id'] ?? 0);
    $action = $_POST['action'] ?? '';

    if ($action === 'remove') {

        unset($_SESSION['cart'][$id]);
        unset($_SESSION['cart_variants'][$id]);

        flash('Produk berhasil dihapus dari keranjang.');

    } elseif ($action === 'update') {

        $qty = max(1, (int)($_POST['qty'] ?? 1));

        $stmt = $pdo->prepare("
            SELECT id, stock
            FROM products
            WHERE id = ? AND status = 'active'
        ");
        $stmt->execute([$id]);
        $product = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$product) {

            flash('Produk tidak tersedia.', 'danger');

        } else {

            $stmt = $pdo->prepare("
                SELECT id, variation_name, stock
                FROM product_variants
                WHERE product_id = ?
                ORDER BY id ASC
            ");
            $stmt->execute([$id]);
            $variants = $stmt->fetchAll(PDO::FETCH_ASSOC);

            if ($variants) {

                $variantId = (int)($_SESSION['cart_variants'][$id] ?? 0);

                $selectedVariant = null;

                foreach ($variants as $v) {
                    if ((int)$v['id'] === $variantId) {
                        $selectedVariant = $v;
                        break;
                    }
                }

                if (!$selectedVariant) {

                    flash('Variasi tidak ditemukan. Hapus produk lalu pilih variasi kembali.', 'danger');

                } elseif ($qty > (int)$selectedVariant['stock']) {

                    flash('Jumlah melebihi stok variasi yang tersedia.', 'danger');

                } else {

                    $_SESSION['cart'][$id] = $qty;
                    flash('Jumlah produk berhasil diperbarui.');

                }

            } else {

                if ($qty > (int)$product['stock']) {

                    flash('Jumlah melebihi stok produk.', 'danger');

                } else {

                    $_SESSION['cart'][$id] = $qty;
                    unset($_SESSION['cart_variants'][$id]);

                    flash('Jumlah produk berhasil diperbarui.');

                }
            }
        }
    }

    redirect('cart.php');
}

/* ==========================================
   AMBIL PRODUK DARI DATABASE
========================================== */
if (!empty($cart)) {

    $ids = array_map('intval', array_keys($cart));
    $ids = array_filter($ids, fn($id) => $id > 0);

    if ($ids) {

        $marks = implode(',', array_fill(0, count($ids), '?'));

        $stmt = $pdo->prepare("
            SELECT id, name, price, stock, image_url
            FROM products
            WHERE id IN ($marks)
              AND status = 'active'
        ");

        $stmt->execute(array_values($ids));

        $products = $stmt->fetchAll(PDO::FETCH_ASSOC);

        foreach ($products as $p) {

            $productId = (int)$p['id'];
            $qty = (int)($cart[$productId] ?? 1);

            /* CEK VARIASI */
            $stmt = $pdo->prepare("
                SELECT id, variation_name, stock
                FROM product_variants
                WHERE product_id = ?
                ORDER BY id ASC
            ");

            $stmt->execute([$productId]);
            $variants = $stmt->fetchAll(PDO::FETCH_ASSOC);

            $variant = null;
            $stock = (int)$p['stock'];
            $error = '';

            if ($variants) {

                $variantId = (int)($cartVariants[$productId] ?? 0);

                foreach ($variants as $v) {
                    if ((int)$v['id'] === $variantId) {
                        $variant = $v;
                        break;
                    }
                }

                if (!$variant) {

                    $error = 'Variasi belum dipilih atau tidak ditemukan.';
                    $stock = 0;

                } else {

                    $stock = (int)$variant['stock'];

                    if ($stock < 1) {
                        $error = 'Stok variasi habis.';
                    } elseif ($qty > $stock) {
                        $error = 'Jumlah melebihi stok variasi.';
                    }
                }

            } else {

                if ($stock < 1) {
                    $error = 'Stok produk habis.';
                } elseif ($qty > $stock) {
                    $error = 'Jumlah melebihi stok produk.';
                }
            }

            if ($error !== '') {
                $hasError = true;
            } else {
                $subtotal = $qty * (float)$p['price'];
                $total += $subtotal;
            }

            $items[] = [
                'product' => $p,
                'variant' => $variant,
                'qty' => $qty,
                'stock' => $stock,
                'subtotal' => $qty * (float)$p['price'],
                'error' => $error
            ];
        }
    }
}

$page_title = 'Keranjang Belanja';
include 'header.php';
?>

<h1 class="h3 mb-4">Keranjang Belanja</h1>

<?php if (!$items): ?>

    <div class="alert alert-info">
        Keranjang masih kosong.
        <a href="index.php">Cari produk</a>.
    </div>

<?php else: ?>

    <?php if ($hasError): ?>
        <div class="alert alert-warning">
            Ada produk yang perlu diperbaiki sebelum checkout.
            Silakan periksa variasi atau jumlah produk.
        </div>
    <?php endif; ?>

    <div class="table-responsive">

        <table class="table bg-white align-middle">

            <thead>
                <tr>
                    <th>Produk</th>
                    <th>Harga</th>
                    <th>Variasi</th>
                    <th>Jumlah</th>
                    <th>Subtotal</th>
                    <th>Aksi</th>
                </tr>
            </thead>

            <tbody>

            <?php foreach ($items as $it): ?>

                <?php
                    $p = $it['product'];
                    $variant = $it['variant'];
                ?>

                <tr>

                    <td>
                        <div class="d-flex align-items-center gap-2">

                            <?php if (!empty($p['image_url'])): ?>
                                <img
                                    src="<?= e($p['image_url']) ?>"
                                    alt="<?= e($p['name']) ?>"
                                    style="width:60px;height:60px;object-fit:cover"
                                    class="rounded"
                                >
                            <?php endif; ?>

                            <div>
                                <strong><?= e($p['name']) ?></strong>

                                <?php if ($it['error']): ?>
                                    <div class="small text-danger">
                                        <?= e($it['error']) ?>
                                    </div>
                                <?php endif; ?>
                            </div>

                        </div>
                    </td>

                    <td>
                        <?= rupiah($p['price']) ?>
                    </td>

                    <td>
                        <?php if ($variant): ?>

                            <span class="badge bg-info text-dark">
                                <?= e($variant['variation_name']) ?>
                            </span>

                        <?php else: ?>

                            <span class="text-muted">-</span>

                        <?php endif; ?>
                    </td>

                    <td>

                        <form method="post" class="d-flex gap-1">

                            <input
                                type="hidden"
                                name="csrf"
                                value="<?= e(csrf_token()) ?>"
                            >

                            <input
                                type="hidden"
                                name="product_id"
                                value="<?= (int)$p['id'] ?>"
                            >

                            <input
                                type="number"
                                name="qty"
                                value="<?= (int)$it['qty'] ?>"
                                min="1"
                                max="<?= (int)$it['stock'] ?>"
                                class="form-control form-control-sm"
                                style="width:75px"
                                required
                                <?= $it['error'] ? 'disabled' : '' ?>
                            >

                            <button
                                type="submit"
                                name="action"
                                value="update"
                                class="btn btn-sm btn-outline-primary"
                                <?= $it['error'] ? 'disabled' : '' ?>
                            >
                                Update
                            </button>

                        </form>

                        <small class="text-muted">
                            Stok: <?= (int)$it['stock'] ?>
                        </small>

                    </td>

                    <td>
                        <strong>
                            <?= rupiah($it['subtotal']) ?>
                        </strong>
                    </td>

                    <td>

                        <form method="post">

                            <input
                                type="hidden"
                                name="csrf"
                                value="<?= e(csrf_token()) ?>"
                            >

                            <input
                                type="hidden"
                                name="product_id"
                                value="<?= (int)$p['id'] ?>"
                            >

                            <button
                                type="submit"
                                name="action"
                                value="remove"
                                class="btn btn-sm btn-outline-danger"
                            >
                                Hapus
                            </button>

                        </form>

                        <?php if ($it['error']): ?>
                            <a
                                href="product.php?id=<?= (int)$p['id'] ?>"
                                class="btn btn-sm btn-link"
                            >
                                Pilih ulang variasi
                            </a>
                        <?php endif; ?>

                    </td>

                </tr>

            <?php endforeach; ?>

            </tbody>

        </table>

    </div>

    <div class="card border-0 shadow-sm">
        <div class="card-body">

            <div class="d-flex justify-content-between align-items-center mb-3">
                <span class="fw-semibold">Total Belanja</span>
                <h4 class="text-primary mb-0">
                    <?= rupiah($total) ?>
                </h4>
            </div>

            <?php if ($hasError): ?>

                <button class="btn btn-secondary w-100" disabled>
                    Perbaiki Keranjang Sebelum Checkout
                </button>

            <?php else: ?>

                <a href="checkout.php" class="btn btn-primary w-100">
                    Lanjut Checkout
                </a>

            <?php endif; ?>

        </div>
    </div>

<?php endif; ?>

<?php include 'footer.php'; ?>
