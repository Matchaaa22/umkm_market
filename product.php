<?php
require_once 'functions.php';

$id = (int)($_GET['id'] ?? 0);

/* AMBIL DATA PRODUK */
$st = $pdo->prepare("
    SELECT p.*, s.store_name
    FROM products p
    JOIN stores s ON p.store_id = s.id
    WHERE p.id = ? AND p.status = 'active'
");
$st->execute([$id]);
$p = $st->fetch(PDO::FETCH_ASSOC);

if (!$p) {
    http_response_code(404);
    exit('Produk tidak ditemukan.');
}

/* AMBIL VARIASI PRODUK */
$variantStmt = $pdo->prepare("
    SELECT id, variation_name, stock
    FROM product_variants
    WHERE product_id = ?
    ORDER BY id ASC
");
$variantStmt->execute([$id]);
$variants = $variantStmt->fetchAll(PDO::FETCH_ASSOC);

$hasVariants = count($variants) > 0;

$page_title = $p['name'];

/* PROSES TAMBAH KE KERANJANG */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    verify_csrf();

    $qty = max(1, (int)($_POST['qty'] ?? 1));
    $variantId = (int)($_POST['variant_id'] ?? 0);

    if ($hasVariants) {

        $selectedVariant = null;

        foreach ($variants as $variant) {
            if ((int)$variant['id'] === $variantId) {
                $selectedVariant = $variant;
                break;
            }
        }

        if (!$selectedVariant) {
            flash('Silakan pilih variasi produk terlebih dahulu.', 'danger');
        } elseif ((int)$selectedVariant['stock'] < 1) {
            flash('Variasi produk sedang habis.', 'danger');
        } elseif ($qty > (int)$selectedVariant['stock']) {
            flash('Jumlah melebihi stok variasi yang tersedia.', 'danger');
        } else {

            // Format keranjang lama: satu variasi per produk.
            $oldVariant = $_SESSION['cart_variants'][$id] ?? null;
            $oldQty = (int)($_SESSION['cart'][$id] ?? 0);

            if ($oldQty > 0 && (int)$oldVariant !== $variantId) {
                flash(
                    'Produk dengan variasi lain sudah ada di keranjang. Selesaikan atau hapus produk tersebut terlebih dahulu.',
                    'danger'
                );
            } elseif ($oldQty + $qty > (int)$selectedVariant['stock']) {
                flash('Total jumlah di keranjang melebihi stok variasi.', 'danger');
            } else {
                $_SESSION['cart'][$id] = $oldQty + $qty;
                $_SESSION['cart_variants'][$id] = $variantId;

                flash('Produk dan variasi berhasil ditambahkan ke keranjang.');
                redirect('cart.php');
            }
        }

    } else {

        if ($qty > (int)$p['stock']) {
            flash('Jumlah melebihi stok yang tersedia.', 'danger');
        } else {

            $oldQty = (int)($_SESSION['cart'][$id] ?? 0);

            if ($oldQty + $qty > (int)$p['stock']) {
                flash('Total jumlah di keranjang melebihi stok.', 'danger');
            } else {
                $_SESSION['cart'][$id] = $oldQty + $qty;
                unset($_SESSION['cart_variants'][$id]);

                flash('Produk ditambahkan ke keranjang.');
                redirect('cart.php');
            }
        }
    }
}

/* AMBIL ULASAN */
$reviews = $pdo->prepare("
    SELECT r.*, u.name
    FROM reviews r
    JOIN users u ON r.user_id = u.id
    WHERE r.product_id = ?
    ORDER BY r.created_at DESC
");
$reviews->execute([$id]);

include 'header.php';
?>

<div class="row g-4">

    <div class="col-md-6">
        <img
            class="img-fluid rounded-4 bg-white"
            src="<?= e($p['image_url'] ?: 'https://placehold.co/800x600?text=Produk+UMKM') ?>"
            alt="<?= e($p['name']) ?>"
        >
    </div>

    <div class="col-md-6">

        <div class="text-muted">
            <?= e($p['store_name']) ?> · <?= e($p['category']) ?>
        </div>

        <h1 class="mt-2"><?= e($p['name']) ?></h1>

        <div class="h3 text-primary">
            <?= rupiah($p['price']) ?>
        </div>

        <p><?= nl2br(e($p['description'])) ?></p>

        <form method="post">

            <input
                type="hidden"
                name="csrf"
                value="<?= e(csrf_token()) ?>"
            >

            <?php if ($hasVariants): ?>

                <div class="mb-3">

                    <label class="form-label fw-semibold">
                        Pilih Variasi Produk
                    </label>

                    <select
                        name="variant_id"
                        id="variantSelect"
                        class="form-select"
                        required
                    >

                        <option value="">-- Pilih Variasi --</option>

                        <?php foreach ($variants as $v): ?>
                            <option
                                value="<?= (int)$v['id'] ?>"
                                data-stock="<?= (int)$v['stock'] ?>"
                                <?= (int)$v['stock'] < 1 ? 'disabled' : '' ?>
                            >
                                <?= e($v['variation_name']) ?>
                                - Stok: <?= (int)$v['stock'] ?>
                                <?= (int)$v['stock'] < 1 ? '(Habis)' : '' ?>
                            </option>
                        <?php endforeach; ?>

                    </select>

                </div>

                <p class="small text-muted" id="stockInfo">
                    Silakan pilih variasi untuk melihat stok.
                </p>

            <?php else: ?>

                <p class="small text-muted">
                    Stok tersedia: <?= (int)$p['stock'] ?>
                </p>

            <?php endif; ?>

            <div class="d-flex gap-2 align-items-center">

                <input
                    type="number"
                    class="form-control"
                    name="qty"
                    id="qtyInput"
                    value="1"
                    min="1"
                    max="<?= $hasVariants ? '1' : (int)$p['stock'] ?>"
                    style="max-width:100px"
                    required
                    <?= !$hasVariants && (int)$p['stock'] < 1 ? 'disabled' : '' ?>
                >

                <button
                    class="btn btn-primary"
                    type="submit"
                    <?= !$hasVariants && (int)$p['stock'] < 1 ? 'disabled' : '' ?>
                >
                    Tambah ke Keranjang
                </button>

            </div>

        </form>

        <?php if (!$hasVariants && (int)$p['stock'] < 1): ?>
            <div class="alert alert-danger mt-3">
                Produk sedang habis.
            </div>
        <?php endif; ?>

    </div>
</div>

<hr class="my-4">

<h2 class="h4">Ulasan Pelanggan</h2>

<?php foreach ($reviews as $r): ?>
    <div class="bg-white rounded p-3 mb-2">
        <strong><?= e($r['name']) ?></strong>
        · <?= (int)$r['rating'] ?>/5

        <p class="mb-0">
            <?= e($r['comment']) ?>
        </p>
    </div>
<?php endforeach; ?>

<?php if (current_user() && current_user()['role'] === 'customer'): ?>

    <form method="post" action="review.php" class="card card-body mt-3">

        <input
            type="hidden"
            name="csrf"
            value="<?= e(csrf_token()) ?>"
        >

        <input
            type="hidden"
            name="product_id"
            value="<?= $id ?>"
        >

        <label class="form-label">Beri Ulasan</label>

        <select name="rating" class="form-select mb-2">
            <option value="5">5 - Sangat baik</option>
            <option value="4">4 - Baik</option>
            <option value="3">3 - Cukup</option>
            <option value="2">2 - Kurang</option>
            <option value="1">1 - Buruk</option>
        </select>

        <textarea
            name="comment"
            class="form-control mb-2"
            required
            placeholder="Tulis pengalaman kamu"
        ></textarea>

        <button class="btn btn-outline-primary">
            Kirim Ulasan
        </button>

    </form>

<?php endif; ?>

<?php if ($hasVariants): ?>
<script>
const variantSelect = document.getElementById('variantSelect');
const qtyInput = document.getElementById('qtyInput');
const stockInfo = document.getElementById('stockInfo');

variantSelect.addEventListener('change', function () {

    const option = this.options[this.selectedIndex];

    if (!this.value) {
        qtyInput.max = 1;
        qtyInput.value = 1;
        stockInfo.textContent = 'Silakan pilih variasi untuk melihat stok.';
        return;
    }

    const stock = parseInt(option.dataset.stock);

    qtyInput.max = stock;
    qtyInput.value = 1;

    stockInfo.textContent = 'Stok tersedia: ' + stock;
});
</script>
<?php endif; ?>

<?php include 'footer.php'; ?>
