<?php
require_once 'functions.php';
require_role('seller');

$user = current_user();

// ==========================================
// DATA TOKO
// ==========================================

$stmt = $pdo->prepare("SELECT * FROM stores WHERE user_id = ?");
$stmt->execute([$user['id']]);
$store = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$store) {
    exit('Toko tidak ditemukan.');
}

$store_id = $store['id'];

// ==========================================
// FUNGSI UPLOAD GAMBAR
// ==========================================

function uploadProductImage($file)
{
    if (!$file || $file['error'] === UPLOAD_ERR_NO_FILE) {
        return null;
    }

    if ($file['error'] !== UPLOAD_ERR_OK) {
        throw new Exception('Gagal mengunggah gambar.');
    }

    if ($file['size'] > 2 * 1024 * 1024) {
        throw new Exception('Ukuran gambar maksimal 2 MB.');
    }

    $allowed = [
        'image/jpeg' => 'jpg',
        'image/png'  => 'png',
        'image/webp' => 'webp'
    ];

    $mime = mime_content_type($file['tmp_name']);

    if (!isset($allowed[$mime])) {
        throw new Exception('Format gambar harus JPG, PNG, atau WEBP.');
    }

    $folder = 'uploads/products/';

    if (!is_dir($folder)) {
        mkdir($folder, 0777, true);
    }

    $filename = uniqid('product_', true) . '.' . $allowed[$mime];
    $destination = $folder . $filename;

    if (!move_uploaded_file($file['tmp_name'], $destination)) {
        throw new Exception('Gagal menyimpan gambar.');
    }

    return $destination;
}

// ==========================================
// FUNGSI HAPUS GAMBAR
// ==========================================

function deleteProductImage($image)
{
    if (
        $image &&
        strpos($image, 'uploads/products/') === 0 &&
        is_file($image)
    ) {
        unlink($image);
    }
}

// ==========================================
// FUNGSI SIMPAN VARIASI DAN STOK
// ==========================================

function saveProductVariants($pdo, $product_id, $variations, $stocks)
{
    if (!is_array($variations) || !is_array($stocks)) {
        throw new Exception('Data variasi tidak valid.');
    }

    if (count($variations) !== count($stocks)) {
        throw new Exception('Data variasi dan stok tidak sesuai.');
    }

    $validVariants = [];
    $total_stock = 0;

    foreach ($variations as $i => $variation) {
        $variation = trim($variation);
        $stock = filter_var(
            $stocks[$i],
            FILTER_VALIDATE_INT
        );

        if ($variation === '') {
            continue;
        }

        if ($stock === false || $stock < 0) {
            throw new Exception('Stok harus berupa angka minimal 0.');
        }

        $validVariants[] = [
            'name' => $variation,
            'stock' => $stock
        ];

        $total_stock += $stock;
    }

    if (count($validVariants) === 0) {
        throw new Exception('Minimal harus ada satu variasi produk.');
    }

    // Hapus variasi lama
    $delete = $pdo->prepare("
        DELETE FROM product_variants
        WHERE product_id = ?
    ");
    $delete->execute([$product_id]);

    // Simpan variasi baru
    $insert = $pdo->prepare("
        INSERT INTO product_variants
        (product_id, variation_name, stock)
        VALUES (?, ?, ?)
    ");

    foreach ($validVariants as $variant) {
        $insert->execute([
            $product_id,
            $variant['name'],
            $variant['stock']
        ]);
    }

    // Total stok produk
    $update = $pdo->prepare("
        UPDATE products
        SET stock = ?
        WHERE id = ?
    ");

    $update->execute([$total_stock, $product_id]);
}

// ==========================================
// PROSES FORM
// ==========================================

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    verify_csrf();

    $action = $_POST['action'] ?? '';

    $newImage = null;

    try {

        // ==================================
        // TAMBAH PRODUK
        // ==================================

        if ($action === 'create') {

            $name = trim($_POST['name'] ?? '');
            $description = trim($_POST['description'] ?? '');
            $category = trim($_POST['category'] ?? '');
            $price = filter_var(
                $_POST['price'] ?? null,
                FILTER_VALIDATE_FLOAT
            );

            if ($name === '' || $price === false || $price <= 0) {
                throw new Exception('Nama dan harga produk wajib diisi dengan benar.');
            }

            $newImage = uploadProductImage($_FILES['image'] ?? null);

            $pdo->beginTransaction();

            $stmt = $pdo->prepare("
                INSERT INTO products
                (store_id, name, description, category, price, stock, image_url, status)
                VALUES (?, ?, ?, ?, ?, 0, ?, 'active')
            ");

            $stmt->execute([
                $store_id,
                $name,
                $description,
                $category,
                $price,
                $newImage
            ]);

            $product_id = $pdo->lastInsertId();

            saveProductVariants(
                $pdo,
                $product_id,
                $_POST['variations'] ?? [],
                $_POST['stocks'] ?? []
            );

            $pdo->commit();

            flash('success', 'Produk berhasil ditambahkan.');
        }

        // ==================================
        // EDIT PRODUK
        // ==================================

        elseif ($action === 'update') {

            $id = (int)($_POST['id'] ?? 0);

            $stmt = $pdo->prepare("
                SELECT * FROM products
                WHERE id = ? AND store_id = ?
            ");

            $stmt->execute([$id, $store_id]);
            $oldProduct = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$oldProduct) {
                throw new Exception('Produk tidak ditemukan.');
            }

            $name = trim($_POST['name'] ?? '');
            $description = trim($_POST['description'] ?? '');
            $category = trim($_POST['category'] ?? '');
            $price = filter_var(
                $_POST['price'] ?? null,
                FILTER_VALIDATE_FLOAT
            );

            if ($name === '' || $price === false || $price <= 0) {
                throw new Exception('Nama dan harga produk wajib diisi dengan benar.');
            }

            $newImage = uploadProductImage($_FILES['image'] ?? null);

            $image = $newImage ?: $oldProduct['image_url'];

            $pdo->beginTransaction();

            $stmt = $pdo->prepare("
                UPDATE products
                SET name = ?,
                    description = ?,
                    category = ?,
                    price = ?,
                    image_url = ?
                WHERE id = ? AND store_id = ?
            ");

            $stmt->execute([
                $name,
                $description,
                $category,
                $price,
                $image,
                $id,
                $store_id
            ]);

            saveProductVariants(
                $pdo,
                $id,
                $_POST['variations'] ?? [],
                $_POST['stocks'] ?? []
            );

            $pdo->commit();

            if ($newImage) {
                deleteProductImage($oldProduct['image_url']);
            }

            flash('success', 'Produk berhasil diperbarui.');
        }

        // ==================================
        // NONAKTIFKAN PRODUK
        // ==================================

        elseif ($action === 'deactivate') {

            $id = (int)($_POST['id'] ?? 0);

            $stmt = $pdo->prepare("
                UPDATE products
                SET status = 'inactive'
                WHERE id = ? AND store_id = ?
            ");

            $stmt->execute([$id, $store_id]);

            flash('success', 'Produk berhasil dinonaktifkan.');
        }

        // ==================================
        // AKTIFKAN PRODUK
        // ==================================

        elseif ($action === 'activate') {

            $id = (int)($_POST['id'] ?? 0);

            $stmt = $pdo->prepare("
                UPDATE products
                SET status = 'active'
                WHERE id = ? AND store_id = ?
            ");

            $stmt->execute([$id, $store_id]);

            flash('success', 'Produk berhasil diaktifkan.');
        }

        // ==================================
        // HAPUS PRODUK
        // ==================================

        elseif ($action === 'delete') {

            $id = (int)($_POST['id'] ?? 0);

            $stmt = $pdo->prepare("
                SELECT * FROM products
                WHERE id = ? AND store_id = ?
            ");

            $stmt->execute([$id, $store_id]);
            $product = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$product) {
                throw new Exception('Produk tidak ditemukan.');
            }

            $pdo->beginTransaction();

            $stmt = $pdo->prepare("
                DELETE FROM products
                WHERE id = ? AND store_id = ?
            ");

            $stmt->execute([$id, $store_id]);

            $pdo->commit();

            deleteProductImage($product['image_url']);

            flash('success', 'Produk berhasil dihapus.');
        }

        else {
            throw new Exception('Aksi tidak dikenali.');
        }

        redirect('seller.php');

    } catch (Throwable $e) {

        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }

        if ($newImage) {
            deleteProductImage($newImage);
        }

        flash('error', $e->getMessage());
        redirect('seller.php');
    }
}

// ==========================================
// DATA EDIT PRODUK
// ==========================================

$edit = null;
$edit_variants = [];

if (isset($_GET['edit'])) {

    $id = (int)$_GET['edit'];

    $stmt = $pdo->prepare("
        SELECT * FROM products
        WHERE id = ? AND store_id = ?
    ");

    $stmt->execute([$id, $store_id]);
    $edit = $stmt->fetch(PDO::FETCH_ASSOC);

    if ($edit) {

        $stmt = $pdo->prepare("
            SELECT * FROM product_variants
            WHERE product_id = ?
            ORDER BY id ASC
        ");

        $stmt->execute([$id]);
        $edit_variants = $stmt->fetchAll(PDO::FETCH_ASSOC);
    }
}

// ==========================================
// STATISTIK PRODUK
// ==========================================

$stmt = $pdo->prepare("
    SELECT
        COUNT(*) AS total_produk,
        COALESCE(SUM(status = 'active'), 0) AS produk_aktif,
        COALESCE(SUM(status = 'inactive'), 0) AS produk_nonaktif,
        COALESCE(SUM(stock), 0) AS total_stok
    FROM products
    WHERE store_id = ?
");

$stmt->execute([$store_id]);
$stats = $stmt->fetch(PDO::FETCH_ASSOC);

// ==========================================
// DAFTAR PRODUK
// ==========================================

$stmt = $pdo->prepare("
    SELECT * FROM products
    WHERE store_id = ?
    ORDER BY created_at DESC
");

$stmt->execute([$store_id]);
$products = $stmt->fetchAll(PDO::FETCH_ASSOC);

include 'header.php';
?>

<div class="container py-4">

    <h3 class="fw-bold mb-1">Dashboard Penjual</h3>
    <p class="text-muted">Kelola produk, variasi, dan stok tokomu.</p>

    <?php show_flash(); ?>

    <!-- STATISTIK -->

    <div class="row g-3 mb-4">

        <div class="col-md-3">
            <div class="card border-0 shadow-sm p-3">
                <small class="text-muted">Total Produk</small>
                <h3><?= (int)$stats['total_produk'] ?></h3>
            </div>
        </div>

        <div class="col-md-3">
            <div class="card border-0 shadow-sm p-3">
                <small class="text-muted">Produk Aktif</small>
                <h3><?= (int)$stats['produk_aktif'] ?></h3>
            </div>
        </div>

        <div class="col-md-3">
            <div class="card border-0 shadow-sm p-3">
                <small class="text-muted">Produk Nonaktif</small>
                <h3><?= (int)$stats['produk_nonaktif'] ?></h3>
            </div>
        </div>

        <div class="col-md-3">
            <div class="card border-0 shadow-sm p-3">
                <small class="text-muted">Total Stok</small>
                <h3><?= (int)$stats['total_stok'] ?></h3>
            </div>
        </div>

    </div>

    <!-- FORM PRODUK -->

    <div class="card border-0 shadow-sm mb-4">

        <div class="card-header bg-white py-3">
            <h5 class="fw-bold mb-0">
                <?= $edit ? 'Edit Produk' : 'Tambah Produk' ?>
            </h5>
        </div>

        <div class="card-body">

            <form method="POST" enctype="multipart/form-data">

                <input type="hidden" name="csrf_token"
                    value="<?= e(csrf_token()) ?>">

                <input type="hidden" name="action"
                    value="<?= $edit ? 'update' : 'create' ?>">

                <?php if ($edit): ?>
                    <input type="hidden" name="id"
                        value="<?= (int)$edit['id'] ?>">
                <?php endif; ?>

                <div class="row g-3">

                    <div class="col-md-6">
                        <label class="form-label">Nama Produk</label>
                        <input type="text" name="name"
                            class="form-control" required
                            value="<?= e($edit['name'] ?? '') ?>">
                    </div>

                    <div class="col-md-6">
                        <label class="form-label">Kategori</label>
                        <input type="text" name="category"
                            class="form-control"
                            value="<?= e($edit['category'] ?? '') ?>">
                    </div>

                    <div class="col-md-6">
                        <label class="form-label">Harga Produk</label>
                        <input type="number" name="price"
                            class="form-control" min="1" step="0.01"
                            required
                            value="<?= e($edit['price'] ?? '') ?>">
                    </div>

                    <div class="col-md-6">
                        <label class="form-label">Gambar Produk</label>
                        <input type="file" name="image"
                            class="form-control"
                            accept="image/jpeg,image/png,image/webp">

                        <?php if (!empty($edit['image_url'])): ?>
                            <img src="<?= e($edit['image_url']) ?>"
                                width="80" class="mt-2 rounded">
                        <?php endif; ?>
                    </div>

                    <div class="col-12">
                        <label class="form-label">Deskripsi Produk</label>
                        <textarea name="description"
                            class="form-control"
                            rows="3"><?= e($edit['description'] ?? '') ?></textarea>
                    </div>

                </div>

                <hr class="my-4">

                <!-- VARIASI PRODUK -->

                <div class="d-flex justify-content-between align-items-center mb-3">

                    <div>
                        <h5 class="fw-bold mb-1">Variasi dan Stok</h5>
                        <small class="text-muted">
                            Masukkan nama variasi dan stok masing-masing.
                        </small>
                    </div>

                    <button type="button"
                        class="btn btn-outline-primary btn-sm"
                        onclick="addVariation()">
                        + Tambah Variasi
                    </button>

                </div>

                <div id="variationContainer">

                    <?php if ($edit && count($edit_variants) > 0): ?>

                        <?php foreach ($edit_variants as $variant): ?>

                            <div class="row g-2 mb-2 variation-row">

                                <div class="col-md-7">
                                    <input type="text"
                                        name="variations[]"
                                        class="form-control"
                                        placeholder="Contoh: Hitam - M"
                                        required
                                        value="<?= e($variant['variation_name']) ?>">
                                </div>

                                <div class="col-md-3">
                                    <input type="number"
                                        name="stocks[]"
                                        class="form-control"
                                        placeholder="Stok"
                                        min="0"
                                        required
                                        value="<?= (int)$variant['stock'] ?>">
                                </div>

                                <div class="col-md-2">
                                    <button type="button"
                                        class="btn btn-danger w-100"
                                        onclick="removeVariation(this)">
                                        Hapus
                                    </button>
                                </div>

                            </div>

                        <?php endforeach; ?>

                    <?php else: ?>

                        <div class="row g-2 mb-2 variation-row">

                            <div class="col-md-7">
                                <input type="text"
                                    name="variations[]"
                                    class="form-control"
                                    placeholder="Contoh: Hitam - M"
                                    required>
                            </div>

                            <div class="col-md-3">
                                <input type="number"
                                    name="stocks[]"
                                    class="form-control"
                                    placeholder="Stok"
                                    min="0"
                                    required>
                            </div>

                            <div class="col-md-2">
                                <button type="button"
                                    class="btn btn-danger w-100"
                                    onclick="removeVariation(this)">
                                    Hapus
                                </button>
                            </div>

                        </div>

                    <?php endif; ?>

                </div>

                <button type="submit" class="btn btn-primary mt-3">
                    <?= $edit ? 'Simpan Perubahan' : 'Tambah Produk' ?>
                </button>

                <?php if ($edit): ?>
                    <a href="seller.php" class="btn btn-secondary mt-3">
                        Batal
                    </a>
                <?php endif; ?>

            </form>

        </div>
    </div>

    <!-- DAFTAR PRODUK -->

    <div class="card border-0 shadow-sm">

        <div class="card-header bg-white py-3">
            <h5 class="fw-bold mb-0">Daftar Produk Saya</h5>
        </div>

        <div class="card-body">

            <div class="table-responsive">

                <table class="table table-hover align-middle">

                    <thead>
                        <tr>
                            <th>No</th>
                            <th>Produk</th>
                            <th>Kategori</th>
                            <th>Harga</th>
                            <th>Variasi dan Stok</th>
                            <th>Total Stok</th>
                            <th>Status</th>
                            <th>Aksi</th>
                        </tr>
                    </thead>

                    <tbody>

                    <?php if ($products): ?>

                        <?php $no = 1; ?>

                        <?php foreach ($products as $p): ?>

                            <?php
                            $stmt = $pdo->prepare("
                                SELECT variation_name, stock
                                FROM product_variants
                                WHERE product_id = ?
                            ");

                            $stmt->execute([$p['id']]);
                            $variants = $stmt->fetchAll(PDO::FETCH_ASSOC);
                            ?>

                            <tr>

                                <td><?= $no++ ?></td>

                                <td>
                                    <div class="d-flex align-items-center gap-2">

                                        <?php if (!empty($p['image_url'])): ?>
                                            <img src="<?= e($p['image_url']) ?>"
                                                width="55" height="55"
                                                class="rounded"
                                                style="object-fit:cover">
                                        <?php endif; ?>

                                        <strong><?= e($p['name']) ?></strong>

                                    </div>
                                </td>

                                <td><?= e($p['category']) ?></td>

                                <td><?= rupiah($p['price']) ?></td>

                                <td>
                                    <?php if ($variants): ?>

                                        <?php foreach ($variants as $v): ?>

                                            <span class="badge bg-light text-dark border mb-1">
                                                <?= e($v['variation_name']) ?>:
                                                <?= (int)$v['stock'] ?>
                                            </span>
                                            <br>

                                        <?php endforeach; ?>

                                    <?php else: ?>

                                        <span class="text-muted">
                                            Belum ada variasi
                                        </span>

                                    <?php endif; ?>
                                </td>

                                <td>
                                    <strong><?= (int)$p['stock'] ?></strong>
                                </td>

                                <td>
                                    <?php if ($p['status'] === 'active'): ?>
                                        <span class="badge bg-success">Aktif</span>
                                    <?php else: ?>
                                        <span class="badge bg-secondary">Nonaktif</span>
                                    <?php endif; ?>
                                </td>

                                <td>

                                    <div class="d-flex flex-wrap gap-1">

                                        <a href="seller.php?edit=<?= (int)$p['id'] ?>"
                                            class="btn btn-warning btn-sm">
                                            Edit
                                        </a>

                                        <form method="POST">

                                            <input type="hidden"
                                                name="csrf_token"
                                                value="<?= e(csrf_token()) ?>">

                                            <input type="hidden"
                                                name="id"
                                                value="<?= (int)$p['id'] ?>">

                                            <input type="hidden"
                                                name="action"
                                                value="<?= $p['status'] === 'active' ? 'deactivate' : 'activate' ?>">

                                            <button type="submit"
                                                class="btn btn-sm <?= $p['status'] === 'active' ? 'btn-secondary' : 'btn-success' ?>">

                                                <?= $p['status'] === 'active' ? 'Nonaktifkan' : 'Aktifkan' ?>

                                            </button>

                                        </form>

                                        <form method="POST"
                                            onsubmit="return confirm('Yakin ingin menghapus produk ini?')">

                                            <input type="hidden"
                                                name="csrf_token"
                                                value="<?= e(csrf_token()) ?>">

                                            <input type="hidden"
                                                name="id"
                                                value="<?= (int)$p['id'] ?>">

                                            <input type="hidden"
                                                name="action"
                                                value="delete">

                                            <button type="submit"
                                                class="btn btn-danger btn-sm">
                                                Hapus
                                            </button>

                                        </form>

                                    </div>

                                </td>

                            </tr>

                        <?php endforeach; ?>

                    <?php else: ?>

                        <tr>
                            <td colspan="8"
                                class="text-center text-muted py-4">
                                Belum ada produk.
                            </td>
                        </tr>

                    <?php endif; ?>

                    </tbody>

                </table>

            </div>

        </div>

    </div>

</div>

<script>
function addVariation() {

    const container = document.getElementById('variationContainer');

    const row = document.createElement('div');

    row.className = 'row g-2 mb-2 variation-row';

    row.innerHTML = `
        <div class="col-md-7">
            <input type="text"
                name="variations[]"
                class="form-control"
                placeholder="Contoh: Putih - L"
                required>
        </div>

        <div class="col-md-3">
            <input type="number"
                name="stocks[]"
                class="form-control"
                placeholder="Stok"
                min="0"
                required>
        </div>

        <div class="col-md-2">
            <button type="button"
                class="btn btn-danger w-100"
                onclick="removeVariation(this)">
                Hapus
            </button>
        </div>
    `;

    container.appendChild(row);
}

function removeVariation(button) {

    const rows = document.querySelectorAll('.variation-row');

    if (rows.length <= 1) {
        alert('Minimal harus ada satu variasi.');
        return;
    }

    button.closest('.variation-row').remove();
}
</script>

<?php include 'footer.php'; ?>
