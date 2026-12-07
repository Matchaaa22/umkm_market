<?php
require_once 'functions.php';
require_role('admin');

$user = current_user();

/* =====================================================
   SESSION TOKEN
===================================================== */
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

if (empty($_SESSION['admin_token'])) {
    $_SESSION['admin_token'] = bin2hex(random_bytes(32));
}

$token = $_SESSION['admin_token'];

function adminRedirect($tab, $message, $type = 'success') {
    header("Location: admin.php?tab=" . urlencode($tab) .
        "&message=" . urlencode($message) .
        "&type=" . urlencode($type));
    exit;
}

function adminCheckToken() {
    if (
        empty($_POST['admin_token']) ||
        empty($_SESSION['admin_token']) ||
        !hash_equals($_SESSION['admin_token'], $_POST['admin_token'])
    ) {
        die('Permintaan tidak valid. Silakan kembali dan coba lagi.');
    }
}

/* =====================================================
   PROSES FORM ADMIN
===================================================== */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    adminCheckToken();

    $action = $_POST['action'] ?? '';

    // Admin hanya boleh MELIHAT voucher (read-only): tolak semua aksi voucher.
    if (stripos($action, 'voucher') !== false) {
        http_response_code(403);
        exit('Akses ditolak. Admin hanya dapat melihat voucher.');
    }

    try {

        /* EDIT PENGGUNA */
        if ($action === 'edit_user') {

            $id = (int)($_POST['id'] ?? 0);
            $name = trim($_POST['name'] ?? '');
            $email = trim($_POST['email'] ?? '');
            $role = $_POST['role'] ?? '';

            if ($id <= 0 || $name === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
                throw new Exception('Data pengguna tidak valid.');
            }

            if (!in_array($role, ['admin', 'seller', 'customer'], true)) {
                throw new Exception('Role tidak valid.');
            }

            if ($id === (int)$user['id'] && $role !== 'admin') {
                throw new Exception('Role akun admin yang sedang digunakan tidak dapat diubah.');
            }

            $stmt = $pdo->prepare("
                UPDATE users
                SET name = ?, email = ?, role = ?
                WHERE id = ?
            ");

            $stmt->execute([$name, $email, $role, $id]);

            adminRedirect('users', 'Data pengguna berhasil diperbarui.');

        }

        /* HAPUS PENGGUNA */
        elseif ($action === 'delete_user') {

            $id = (int)($_POST['id'] ?? 0);

            if ($id === (int)$user['id']) {
                throw new Exception('Akun admin yang sedang digunakan tidak dapat dihapus.');
            }

            $stmt = $pdo->prepare("DELETE FROM users WHERE id = ?");
            $stmt->execute([$id]);

            adminRedirect('users', 'Pengguna berhasil dihapus.');

        }

        /* AKTIFKAN / NONAKTIFKAN PRODUK */
        elseif ($action === 'toggle_product') {

            $id = (int)($_POST['id'] ?? 0);

            $stmt = $pdo->prepare("
                UPDATE products
                SET status = IF(status = 'active', 'inactive', 'active')
                WHERE id = ?
            ");

            $stmt->execute([$id]);

            adminRedirect('products', 'Status produk berhasil diperbarui.');

        }

        /* HAPUS PRODUK */
        elseif ($action === 'delete_product') {

            $id = (int)($_POST['id'] ?? 0);

            $stmt = $pdo->prepare("DELETE FROM products WHERE id = ?");
            $stmt->execute([$id]);

            adminRedirect('products', 'Produk berhasil dihapus.');

        }

        /* UBAH STATUS PESANAN */
        elseif ($action === 'update_order') {

            $id = (int)($_POST['id'] ?? 0);
            $status = $_POST['status'] ?? '';

            $allowed = [
                'pending',
                'paid',
                'processing',
                'shipped',
                'completed',
                'cancelled'
            ];

            if (!in_array($status, $allowed, true)) {
                throw new Exception('Status pesanan tidak valid.');
            }

            $stmt = $pdo->prepare("
                UPDATE orders
                SET status = ?
                WHERE id = ?
            ");

            $stmt->execute([$status, $id]);

            // Pesanan dibatalkan: kembalikan kuota & jatah pakai voucher
            if ($status === 'cancelled') {
                release_voucher_usage($pdo, $id);
            }

            adminRedirect('orders', 'Status pesanan berhasil diperbarui.');

        }

    } catch (PDOException $e) {

        $message = 'Operasi gagal. Data mungkin masih digunakan oleh transaksi lain.';

        if ($action === 'edit_user') {
            $message = 'Gagal memperbarui pengguna. Pastikan email belum digunakan.';
        }

        adminRedirect(
            $_POST['return_tab'] ?? 'dashboard',
            $message,
            'danger'
        );

    } catch (Exception $e) {

        adminRedirect(
            $_POST['return_tab'] ?? 'dashboard',
            $e->getMessage(),
            'danger'
        );

    }
}

/* =====================================================
   DASHBOARD STATISTIK
===================================================== */
$users = (int)$pdo->query("
    SELECT COUNT(*) FROM users
")->fetchColumn();

$sellers = (int)$pdo->query("
    SELECT COUNT(*) FROM users WHERE role = 'seller'
")->fetchColumn();

$customers = (int)$pdo->query("
    SELECT COUNT(*) FROM users WHERE role = 'customer'
")->fetchColumn();

$stores = (int)$pdo->query("
    SELECT COUNT(*) FROM stores
")->fetchColumn();

$products = (int)$pdo->query("
    SELECT COUNT(*) FROM products WHERE status = 'active'
")->fetchColumn();

$orders = (int)$pdo->query("
    SELECT COUNT(*) FROM orders
")->fetchColumn();

$revenue = (float)$pdo->query("
    SELECT COALESCE(SUM(total_amount), 0)
    FROM orders
    WHERE status IN ('paid','processing','shipped','completed')
")->fetchColumn();

/* =====================================================
   GRAFIK PENJUALAN 6 BULAN TERAKHIR
===================================================== */
$chartLabels = [];
$chartValues = [];

$chartData = $pdo->query("
    SELECT
        DATE_FORMAT(created_at, '%Y-%m') AS month,
        SUM(total_amount) AS total
    FROM orders
    WHERE status IN ('paid','processing','shipped','completed')
      AND created_at >= DATE_SUB(CURDATE(), INTERVAL 5 MONTH)
    GROUP BY DATE_FORMAT(created_at, '%Y-%m')
    ORDER BY month ASC
")->fetchAll(PDO::FETCH_ASSOC);

$months = [];

foreach ($chartData as $row) {
    $months[$row['month']] = (float)$row['total'];
}

for ($i = 5; $i >= 0; $i--) {
    $month = date('Y-m', strtotime("-$i months"));

    $chartLabels[] = date('M Y', strtotime($month . '-01'));
    $chartValues[] = $months[$month] ?? 0;
}

/* =====================================================
   PRODUK TERLARIS
===================================================== */
$topProducts = $pdo->query("
    SELECT
        p.name,
        SUM(oi.quantity) AS sold
    FROM order_items oi
    JOIN products p ON p.id = oi.product_id
    JOIN orders o ON o.id = oi.order_id
    WHERE o.status IN ('paid','processing','shipped','completed')
    GROUP BY p.id, p.name
    ORDER BY sold DESC
    LIMIT 5
")->fetchAll(PDO::FETCH_ASSOC);

/* =====================================================
   PESANAN TERBARU
===================================================== */
$recentOrders = $pdo->query("
    SELECT
        o.*,
        u.name AS customer_name
    FROM orders o
    JOIN users u ON u.id = o.user_id
    ORDER BY o.created_at DESC
    LIMIT 5
")->fetchAll(PDO::FETCH_ASSOC);

/* =====================================================
   PENGGUNA TERBARU
===================================================== */
$recentUsers = $pdo->query("
    SELECT id, name, email, role, created_at
    FROM users
    ORDER BY created_at DESC
    LIMIT 5
")->fetchAll(PDO::FETCH_ASSOC);

/* =====================================================
   MENU DAN PENCARIAN
===================================================== */
$tab = $_GET['tab'] ?? 'dashboard';

$allowedTabs = [
    'dashboard',
    'users',
    'stores',
    'products',
    'orders',
    'vouchers'
];

if (!in_array($tab, $allowedTabs, true)) {
    $tab = 'dashboard';
}

$q = trim($_GET['q'] ?? '');

$page_title = 'Dashboard Admin';
include 'header.php';

?>

<style>
.admin-layout {
    display: flex;
    gap: 20px;
    align-items: flex-start;
}

.admin-sidebar {
    width: 235px;
    flex-shrink: 0;
    background: #212529;
    border-radius: 12px;
    padding: 18px 12px;
    color: white;
    position: sticky;
    top: 20px;
}

.admin-sidebar .brand {
    font-size: 19px;
    font-weight: 700;
    padding: 8px 12px 20px;
}

.admin-sidebar a {
    display: block;
    padding: 11px 13px;
    color: #ced4da;
    text-decoration: none;
    border-radius: 7px;
    margin-bottom: 5px;
}

.admin-sidebar a:hover,
.admin-sidebar a.active {
    background: #0d6efd;
    color: white;
}

.admin-content {
    flex: 1;
    min-width: 0;
}

.admin-card {
    border: 0;
    border-radius: 12px;
    box-shadow: 0 2px 12px rgba(0,0,0,.05);
}

.admin-number {
    font-size: 25px;
    font-weight: 700;
}

.admin-table th {
    white-space: nowrap;
    background: #f8f9fa;
}

.admin-table td {
    vertical-align: middle;
}

.admin-search {
    max-width: 330px;
}

@media(max-width: 768px) {
    .admin-layout {
        display: block;
    }

    .admin-sidebar {
        width: 100%;
        position: static;
        margin-bottom: 20px;
    }

    .admin-sidebar a {
        display: inline-block;
        margin: 2px;
    }
}
</style>

<div class="admin-layout">

    <!-- SIDEBAR -->
    <aside class="admin-sidebar">

        <div class="brand">
            <i class="bi bi-shop"></i> UMKM MARKET
            <div class="small text-secondary fw-normal">
                Administrator Panel
            </div>
        </div>

        <a href="admin.php" class="<?= $tab === 'dashboard' ? 'active' : '' ?>">
            <i class="bi bi-speedometer2 me-2"></i> Dashboard
        </a>

        <a href="admin.php?tab=users" class="<?= $tab === 'users' ? 'active' : '' ?>">
            <i class="bi bi-people me-2"></i> Kelola Pengguna
        </a>

        <a href="admin.php?tab=stores" class="<?= $tab === 'stores' ? 'active' : '' ?>">
            <i class="bi bi-shop me-2"></i> Kelola Toko
        </a>

        <a href="admin.php?tab=products" class="<?= $tab === 'products' ? 'active' : '' ?>">
            <i class="bi bi-box-seam me-2"></i> Kelola Produk
        </a>

        <a href="admin.php?tab=orders" class="<?= $tab === 'orders' ? 'active' : '' ?>">
            <i class="bi bi-cart-check me-2"></i> Kelola Transaksi
        </a>

        <a href="admin.php?tab=vouchers" class="<?= $tab === 'vouchers' ? 'active' : '' ?>">
            <i class="bi bi-ticket-perforated me-2"></i> Voucher
        </a>

        <hr class="border-secondary">

        <a href="index.php">
            <i class="bi bi-house me-2"></i> Lihat Marketplace
        </a>

    </aside>

    <!-- KONTEN -->
    <main class="admin-content">

        <?php if (!empty($_GET['message'])): ?>
            <div class="alert alert-<?= e($_GET['type'] ?? 'success') ?> alert-dismissible fade show">
                <?= e($_GET['message']) ?>
                <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
            </div>
        <?php endif; ?>

        <?php if ($tab === 'dashboard'): ?>

            <h1 class="h3 mb-1">Dashboard Admin</h1>
            <p class="text-muted mb-4">
                Ringkasan aktivitas marketplace UMKM Market.
            </p>

            <!-- STATISTIK -->
            <div class="row g-3 mb-4">

                <?php
                $metrics = [
                    ['Total Pengguna', $users, 'bi-people', 'primary'],
                    ['Penjual', $sellers, 'bi-shop', 'success'],
                    ['Pembeli', $customers, 'bi-person', 'info'],
                    ['Toko UMKM', $stores, 'bi-shop-window', 'warning'],
                    ['Produk Aktif', $products, 'bi-box-seam', 'success'],
                    ['Total Pesanan', $orders, 'bi-cart-check', 'primary']
                ];
                ?>

                <?php foreach ($metrics as $m): ?>
                    <div class="col-6 col-xl-4">
                        <div class="card admin-card h-100">
                            <div class="card-body">
                                <div class="d-flex justify-content-between align-items-center">
                                    <div>
                                        <div class="text-muted small">
                                            <?= e($m[0]) ?>
                                        </div>
                                        <div class="admin-number">
                                            <?= number_format($m[1]) ?>
                                        </div>
                                    </div>
                                    <i class="bi <?= e($m[2]) ?> fs-2 text-<?= e($m[3]) ?>"></i>
                                </div>
                            </div>
                        </div>
                    </div>
                <?php endforeach; ?>

                <div class="col-12">
                    <div class="card admin-card">
                        <div class="card-body">
                            <div class="text-muted small">Pendapatan Tercatat</div>
                            <div class="admin-number text-success">
                                <?= rupiah($revenue) ?>
                            </div>
                            <small class="text-muted">
                                Berdasarkan pesanan paid, processing, shipped, dan completed.
                            </small>
                        </div>
                    </div>
                </div>

            </div>

            <!-- GRAFIK -->
            <div class="card admin-card mb-4">
                <div class="card-body">
                    <h2 class="h5 mb-3">Grafik Penjualan 6 Bulan Terakhir</h2>
                    <canvas id="salesChart" height="100"></canvas>
                </div>
            </div>

            <div class="row g-3">

                <!-- PRODUK TERLARIS -->
                <div class="col-lg-6">
                    <div class="card admin-card h-100">
                        <div class="card-body">
                            <h2 class="h5 mb-3">Produk Terlaris</h2>

                            <div class="table-responsive">
                                <table class="table table-sm">
                                    <thead>
                                        <tr>
                                            <th>Produk</th>
                                            <th>Terjual</th>
                                        </tr>
                                    </thead>
                                    <tbody>

                                        <?php if (!$topProducts): ?>
                                            <tr>
                                                <td colspan="2" class="text-center text-muted">
                                                    Belum ada data penjualan.
                                                </td>
                                            </tr>
                                        <?php endif; ?>

                                        <?php foreach ($topProducts as $p): ?>
                                            <tr>
                                                <td><?= e($p['name']) ?></td>
                                                <td><?= number_format($p['sold']) ?></td>
                                            </tr>
                                        <?php endforeach; ?>

                                    </tbody>
                                </table>
                            </div>

                        </div>
                    </div>
                </div>

                <!-- PENGGUNA TERBARU -->
                <div class="col-lg-6">
                    <div class="card admin-card h-100">
                        <div class="card-body">
                            <h2 class="h5 mb-3">Pengguna Terbaru</h2>

                            <?php foreach ($recentUsers as $u): ?>
                                <div class="d-flex justify-content-between border-bottom py-2">
                                    <div>
                                        <div class="fw-semibold"><?= e($u['name']) ?></div>
                                        <small class="text-muted"><?= e($u['email']) ?></small>
                                    </div>

                                    <span class="badge bg-secondary align-self-center">
                                        <?= e($u['role']) ?>
                                    </span>
                                </div>
                            <?php endforeach; ?>

                        </div>
                    </div>
                </div>

            </div>

            <!-- TRANSAKSI TERBARU -->
            <div class="card admin-card mt-4">
                <div class="card-body">
                    <div class="d-flex justify-content-between mb-3">
                        <h2 class="h5">Transaksi Terbaru</h2>
                        <a href="admin.php?tab=orders" class="btn btn-sm btn-outline-primary">
                            Lihat Semua
                        </a>
                    </div>

                    <div class="table-responsive">
                        <table class="table admin-table">
                            <thead>
                                <tr>
                                    <th>ID</th>
                                    <th>Pembeli</th>
                                    <th>Total</th>
                                    <th>Status</th>
                                    <th>Tanggal</th>
                                </tr>
                            </thead>
                            <tbody>

                                <?php foreach ($recentOrders as $o): ?>
                                    <tr>
                                        <td>#<?= (int)$o['id'] ?></td>
                                        <td><?= e($o['customer_name']) ?></td>
                                        <td><?= rupiah($o['total_amount']) ?></td>
                                        <td>
                                            <span class="badge bg-secondary">
                                                <?= e($o['status']) ?>
                                            </span>
                                        </td>
                                        <td><?= date('d-m-Y', strtotime($o['created_at'])) ?></td>
                                    </tr>
                                <?php endforeach; ?>

                                <?php if (!$recentOrders): ?>
                                    <tr>
                                        <td colspan="5" class="text-center text-muted">
                                            Belum ada transaksi.
                                        </td>
                                    </tr>
                                <?php endif; ?>

                            </tbody>
                        </table>
                    </div>
                </div>
            </div>

        <?php elseif ($tab === 'users'): ?>

            <h1 class="h3 mb-1">Kelola Pengguna</h1>
            <p class="text-muted mb-4">Kelola akun pembeli, penjual, dan admin.</p>

            <?php
            $sql = "
                SELECT id, name, email, role, created_at
                FROM users
            ";

            $params = [];

            if ($q !== '') {
                $sql .= " WHERE name LIKE ? OR email LIKE ?";
                $params = ["%$q%", "%$q%"];
            }

            $sql .= " ORDER BY created_at DESC";

            $stmt = $pdo->prepare($sql);
            $stmt->execute($params);
            $userList = $stmt->fetchAll(PDO::FETCH_ASSOC);

            $editUser = null;

            if (!empty($_GET['edit'])) {
                $stmt = $pdo->prepare("SELECT * FROM users WHERE id = ?");
                $stmt->execute([(int)$_GET['edit']]);
                $editUser = $stmt->fetch(PDO::FETCH_ASSOC);
            }
            ?>

            <?php if ($editUser): ?>
                <div class="card admin-card mb-4">
                    <div class="card-body">
                        <h2 class="h5 mb-3">Edit Pengguna</h2>

                        <form method="post">
                            <input type="hidden" name="admin_token" value="<?= e($token) ?>">
                            <input type="hidden" name="action" value="edit_user">
                            <input type="hidden" name="return_tab" value="users">
                            <input type="hidden" name="id" value="<?= (int)$editUser['id'] ?>">

                            <div class="mb-3">
                                <label class="form-label">Nama</label>
                                <input type="text" name="name" class="form-control"
                                    value="<?= e($editUser['name']) ?>" required>
                            </div>

                            <div class="mb-3">
                                <label class="form-label">Email</label>
                                <input type="email" name="email" class="form-control"
                                    value="<?= e($editUser['email']) ?>" required>
                            </div>

                            <div class="mb-3">
                                <label class="form-label">Role</label>
                                <select name="role" class="form-select">
                                    <option value="customer" <?= $editUser['role'] === 'customer' ? 'selected' : '' ?>>Customer</option>
                                    <option value="seller" <?= $editUser['role'] === 'seller' ? 'selected' : '' ?>>Seller</option>
                                    <option value="admin" <?= $editUser['role'] === 'admin' ? 'selected' : '' ?>>Admin</option>
                                </select>
                            </div>

                            <button class="btn btn-primary">Simpan Perubahan</button>
                            <a href="admin.php?tab=users" class="btn btn-secondary">Batal</a>
                        </form>
                    </div>
                </div>
            <?php endif; ?>

            <form class="d-flex gap-2 mb-3" method="get">
                <input type="hidden" name="tab" value="users">
                <input type="search" name="q" class="form-control admin-search"
                    placeholder="Cari nama atau email..." value="<?= e($q) ?>">
                <button class="btn btn-primary">Cari</button>
            </form>

            <div class="card admin-card">
                <div class="card-body">
                    <div class="table-responsive">
                        <table class="table admin-table">
                            <thead>
                                <tr>
                                    <th>ID</th>
                                    <th>Nama</th>
                                    <th>Email</th>
                                    <th>Role</th>
                                    <th>Tanggal Daftar</th>
                                    <th>Aksi</th>
                                </tr>
                            </thead>
                            <tbody>

                                <?php foreach ($userList as $u): ?>
                                    <tr>
                                        <td><?= (int)$u['id'] ?></td>
                                        <td><?= e($u['name']) ?></td>
                                        <td><?= e($u['email']) ?></td>
                                        <td>
                                            <span class="badge bg-secondary">
                                                <?= e($u['role']) ?>
                                            </span>
                                        </td>
                                        <td><?= date('d-m-Y', strtotime($u['created_at'])) ?></td>
                                        <td>
                                            <a href="admin.php?tab=users&edit=<?= (int)$u['id'] ?>"
                                                class="btn btn-sm btn-warning">
                                                Edit
                                            </a>

                                            <?php if ((int)$u['id'] !== (int)$user['id']): ?>
                                                <form method="post" class="d-inline"
                                                    onsubmit="return confirm('Yakin ingin menghapus pengguna ini?')">

                                                    <input type="hidden" name="admin_token" value="<?= e($token) ?>">
                                                    <input type="hidden" name="action" value="delete_user">
                                                    <input type="hidden" name="return_tab" value="users">
                                                    <input type="hidden" name="id" value="<?= (int)$u['id'] ?>">

                                                    <button class="btn btn-sm btn-danger">Hapus</button>
                                                </form>
                                            <?php endif; ?>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>

                                <?php if (!$userList): ?>
                                    <tr>
                                        <td colspan="6" class="text-center text-muted">
                                            Pengguna tidak ditemukan.
                                        </td>
                                    </tr>
                                <?php endif; ?>

                            </tbody>
                        </table>
                    </div>
                </div>
            </div>

        <?php elseif ($tab === 'stores'): ?>

            <h1 class="h3 mb-1">Kelola Toko</h1>
            <p class="text-muted mb-4">Pantau seluruh toko yang terdaftar di marketplace.</p>

            <?php
            $sql = "
                SELECT
                    s.*,
                    u.name AS owner_name,
                    u.email AS owner_email,
                    COUNT(p.id) AS total_products
                FROM stores s
                JOIN users u ON u.id = s.user_id
                LEFT JOIN products p ON p.store_id = s.id
            ";

            $params = [];

            if ($q !== '') {
                $sql .= " WHERE s.store_name LIKE ? OR u.name LIKE ?";
                $params = ["%$q%", "%$q%"];
            }

            $sql .= "
                GROUP BY s.id, s.user_id, s.store_name, s.description,
                         s.created_at, u.name, u.email
                ORDER BY s.created_at DESC
            ";

            $stmt = $pdo->prepare($sql);
            $stmt->execute($params);
            $storeList = $stmt->fetchAll(PDO::FETCH_ASSOC);
            ?>

            <form method="get" class="d-flex gap-2 mb-3">
                <input type="hidden" name="tab" value="stores">
                <input type="search" name="q" class="form-control admin-search"
                    placeholder="Cari nama toko atau pemilik..." value="<?= e($q) ?>">
                <button class="btn btn-primary">Cari</button>
            </form>

            <div class="card admin-card">
                <div class="card-body">
                    <div class="table-responsive">
                        <table class="table admin-table">
                            <thead>
                                <tr>
                                    <th>ID</th>
                                    <th>Nama Toko</th>
                                    <th>Pemilik</th>
                                    <th>Email</th>
                                    <th>Produk</th>
                                    <th>Tanggal Dibuat</th>
                                </tr>
                            </thead>
                            <tbody>

                                <?php foreach ($storeList as $s): ?>
                                    <tr>
                                        <td><?= (int)$s['id'] ?></td>
                                        <td>
                                            <strong><?= e($s['store_name']) ?></strong>
                                            <div class="small text-muted">
                                                <?= e($s['description'] ?? '') ?>
                                            </div>
                                        </td>
                                        <td><?= e($s['owner_name']) ?></td>
                                        <td><?= e($s['owner_email']) ?></td>
                                        <td><?= (int)$s['total_products'] ?></td>
                                        <td><?= date('d-m-Y', strtotime($s['created_at'])) ?></td>
                                    </tr>
                                <?php endforeach; ?>

                                <?php if (!$storeList): ?>
                                    <tr>
                                        <td colspan="6" class="text-center text-muted">
                                            Belum ada toko.
                                        </td>
                                    </tr>
                                <?php endif; ?>

                            </tbody>
                        </table>
                    </div>
                </div>
            </div>

        <?php elseif ($tab === 'products'): ?>

            <h1 class="h3 mb-1">Kelola Produk</h1>
            <p class="text-muted mb-4">Pantau dan kelola produk seluruh penjual.</p>

            <?php
            $sql = "
                SELECT
                    p.*,
                    s.store_name
                FROM products p
                JOIN stores s ON s.id = p.store_id
            ";

            $params = [];

            if ($q !== '') {
                $sql .= " WHERE p.name LIKE ? OR s.store_name LIKE ?";
                $params = ["%$q%", "%$q%"];
            }

            $sql .= " ORDER BY p.created_at DESC";

            $stmt = $pdo->prepare($sql);
            $stmt->execute($params);
            $productList = $stmt->fetchAll(PDO::FETCH_ASSOC);
            ?>

            <form method="get" class="d-flex gap-2 mb-3">
                <input type="hidden" name="tab" value="products">
                <input type="search" name="q" class="form-control admin-search"
                    placeholder="Cari produk atau toko..." value="<?= e($q) ?>">
                <button class="btn btn-primary">Cari</button>
            </form>

            <div class="card admin-card">
                <div class="card-body">
                    <div class="table-responsive">
                        <table class="table admin-table">
                            <thead>
                                <tr>
                                    <th>Produk</th>
                                    <th>Toko</th>
                                    <th>Kategori</th>
                                    <th>Harga</th>
                                    <th>Stok</th>
                                    <th>Status</th>
                                    <th>Aksi</th>
                                </tr>
                            </thead>
                            <tbody>

                                <?php foreach ($productList as $p): ?>
                                    <tr>
                                        <td>
                                            <strong><?= e($p['name']) ?></strong>
                                        </td>
                                        <td><?= e($p['store_name']) ?></td>
                                        <td><?= e($p['category'] ?? '-') ?></td>
                                        <td><?= rupiah($p['price']) ?></td>
                                        <td><?= (int)$p['stock'] ?></td>
                                        <td>
                                            <?php if ($p['status'] === 'active'): ?>
                                                <span class="badge bg-success">Aktif</span>
                                            <?php else: ?>
                                                <span class="badge bg-secondary">Nonaktif</span>
                                            <?php endif; ?>
                                        </td>
                                        <td>
                                            <form method="post" class="d-inline">
                                                <input type="hidden" name="admin_token" value="<?= e($token) ?>">
                                                <input type="hidden" name="action" value="toggle_product">
                                                <input type="hidden" name="return_tab" value="products">
                                                <input type="hidden" name="id" value="<?= (int)$p['id'] ?>">

                                                <button class="btn btn-sm btn-warning">
                                                    <?= $p['status'] === 'active' ? 'Nonaktifkan' : 'Aktifkan' ?>
                                                </button>
                                            </form>

                                            <form method="post" class="d-inline"
                                                onsubmit="return confirm('Yakin ingin menghapus produk ini?')">

                                                <input type="hidden" name="admin_token" value="<?= e($token) ?>">
                                                <input type="hidden" name="action" value="delete_product">
                                                <input type="hidden" name="return_tab" value="products">
                                                <input type="hidden" name="id" value="<?= (int)$p['id'] ?>">

                                                <button class="btn btn-sm btn-danger">Hapus</button>
                                            </form>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>

                                <?php if (!$productList): ?>
                                    <tr>
                                        <td colspan="7" class="text-center text-muted">
                                            Produk tidak ditemukan.
                                        </td>
                                    </tr>
                                <?php endif; ?>

                            </tbody>
                        </table>
                    </div>
                </div>
            </div>

        <?php elseif ($tab === 'orders'): ?>

            <h1 class="h3 mb-1">Kelola Transaksi</h1>
            <p class="text-muted mb-4">Pantau seluruh pesanan marketplace.</p>

            <?php
            $sql = "
                SELECT
                    o.*,
                    u.name AS customer_name,
                    u.email AS customer_email
                FROM orders o
                JOIN users u ON u.id = o.user_id
            ";

            $params = [];

            if ($q !== '') {
                $sql .= " WHERE u.name LIKE ? OR o.id = ?";
                $params = ["%$q%", ctype_digit($q) ? (int)$q : 0];
            }

            $sql .= " ORDER BY o.created_at DESC";

            $stmt = $pdo->prepare($sql);
            $stmt->execute($params);
            $orderList = $stmt->fetchAll(PDO::FETCH_ASSOC);
            ?>

            <form method="get" class="d-flex gap-2 mb-3">
                <input type="hidden" name="tab" value="orders">
                <input type="search" name="q" class="form-control admin-search"
                    placeholder="Cari nama pembeli atau ID pesanan..." value="<?= e($q) ?>">
                <button class="btn btn-primary">Cari</button>
            </form>

            <div class="card admin-card">
                <div class="card-body">
                    <div class="table-responsive">
                        <table class="table admin-table">
                            <thead>
                                <tr>
                                    <th>ID Pesanan</th>
                                    <th>Pembeli</th>
                                    <th>Telepon</th>
                                    <th>Total</th>
                                    <th>Voucher</th>
                                    <th>Status</th>
                                    <th>Tanggal</th>
                                    <th>Ubah Status</th>
                                </tr>
                            </thead>
                            <tbody>

                                <?php foreach ($orderList as $o): ?>
                                    <tr>
                                        <td>#<?= (int)$o['id'] ?></td>
                                        <td>
                                            <?= e($o['customer_name']) ?>
                                            <div class="small text-muted">
                                                <?= e($o['customer_email']) ?>
                                            </div>
                                        </td>
                                        <td><?= e($o['phone']) ?></td>
                                        <td><?= rupiah($o['total_amount']) ?></td>
                                        <td>
                                            <?php if (!empty($o['voucher_code'])): ?>
                                                <strong><?= e($o['voucher_code']) ?></strong>
                                                <div class="small text-success">
                                                    -<?= rupiah($o['discount_amount']) ?>
                                                </div>
                                            <?php else: ?>
                                                <span class="text-muted">-</span>
                                            <?php endif; ?>
                                        </td>
                                        <td>
                                            <span class="badge bg-secondary">
                                                <?= e($o['status']) ?>
                                            </span>
                                        </td>
                                        <td><?= date('d-m-Y', strtotime($o['created_at'])) ?></td>
                                        <td>
                                            <form method="post" class="d-flex gap-1">
                                                <input type="hidden" name="admin_token" value="<?= e($token) ?>">
                                                <input type="hidden" name="action" value="update_order">
                                                <input type="hidden" name="return_tab" value="orders">
                                                <input type="hidden" name="id" value="<?= (int)$o['id'] ?>">

                                                <select name="status" class="form-select form-select-sm">
                                                    <?php foreach ([
                                                        'pending',
                                                        'paid',
                                                        'processing',
                                                        'shipped',
                                                        'completed',
                                                        'cancelled'
                                                    ] as $st): ?>
                                                        <option value="<?= e($st) ?>"
                                                            <?= $o['status'] === $st ? 'selected' : '' ?>>
                                                            <?= e(ucfirst($st)) ?>
                                                        </option>
                                                    <?php endforeach; ?>
                                                </select>

                                                <button class="btn btn-sm btn-primary">Simpan</button>
                                            </form>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>

                                <?php if (!$orderList): ?>
                                    <tr>
                                        <td colspan="8" class="text-center text-muted">
                                            Transaksi tidak ditemukan.
                                        </td>
                                    </tr>
                                <?php endif; ?>

                            </tbody>
                        </table>
                    </div>
                </div>
            </div>

        <?php elseif ($tab === 'vouchers'): ?>

            <h1 class="h3 mb-1">Voucher</h1>
            <p class="text-muted mb-4">
                Daftar voucher yang dibuat seller (hanya lihat, admin tidak dapat membuat atau mengubah voucher).
            </p>

            <?php
            $vStatus = $_GET['status'] ?? '';
            $vSql = "
                SELECT v.*, s.store_name
                FROM vouchers v
                JOIN stores s ON s.id = v.store_id
            ";
            $vParams = [];

            if ($q !== '') {
                $vSql .= " WHERE (v.code LIKE ? OR s.store_name LIKE ? OR v.title LIKE ?)";
                $vParams = ["%$q%", "%$q%", "%$q%"];
            }

            $vSql .= " ORDER BY v.created_at DESC, v.id DESC";

            $vStmt = $pdo->prepare($vSql);
            $vStmt->execute($vParams);
            $voucherList = $vStmt->fetchAll(PDO::FETCH_ASSOC);
            $vToday = (string)$pdo->query('SELECT CURDATE()')->fetchColumn();

            if (in_array($vStatus, ['valid', 'invalid'], true)) {
                $voucherList = array_values(array_filter(
                    $voucherList,
                    fn($v) => voucher_status($v, $vToday)['valid'] === ($vStatus === 'valid')
                ));
            }
            ?>

            <form method="get" class="d-flex gap-2 mb-3">
                <input type="hidden" name="tab" value="vouchers">
                <input type="search" name="q" class="form-control admin-search"
                    placeholder="Cari kode, judul, atau nama toko..." value="<?= e($q) ?>">
                <select name="status" class="form-select" style="max-width:180px">
                    <option value="">Semua status</option>
                    <option value="valid" <?= $vStatus === 'valid' ? 'selected' : '' ?>>Berlaku</option>
                    <option value="invalid" <?= $vStatus === 'invalid' ? 'selected' : '' ?>>Tidak berlaku</option>
                </select>
                <button class="btn btn-primary">Cari</button>
            </form>

            <div class="card admin-card">
                <div class="card-body">
                    <div class="table-responsive">
                        <table class="table admin-table">
                            <thead>
                                <tr>
                                    <th>Toko</th>
                                    <th>Kode</th>
                                    <th>Potongan</th>
                                    <th>Min. Subtotal</th>
                                    <th>Periode</th>
                                    <th>Terpakai / Kuota</th>
                                    <th>Per Pembeli</th>
                                    <th>Status</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($voucherList as $v): $vs = voucher_status($v, $vToday); ?>
                                    <tr>
                                        <td><?= e($v['store_name']) ?></td>
                                        <td>
                                            <strong><?= e($v['code']) ?></strong>
                                            <div class="small text-muted"><?= e($v['title']) ?></div>
                                        </td>
                                        <td><?= rupiah($v['discount_value']) ?></td>
                                        <td><?= rupiah($v['min_purchase']) ?></td>
                                        <td class="small">
                                            <?= $v['start_date'] ? e(date('d-m-Y', strtotime($v['start_date']))) : '-' ?>
                                            s/d
                                            <?= $v['valid_until'] ? e(date('d-m-Y', strtotime($v['valid_until']))) : '-' ?>
                                        </td>
                                        <td><?= (int)$v['used_count'] ?> / <?= (int)$v['quota'] ?></td>
                                        <td><?= (int)$v['limit_per_user'] ?>x</td>
                                        <td>
                                            <span class="badge bg-<?= $vs['valid'] ? 'success' : 'secondary' ?>">
                                                <?= e($vs['label']) ?>
                                            </span>
                                            <?php if ($vs['reason']): ?>
                                                <div class="small text-muted"><?= e($vs['reason']) ?></div>
                                            <?php endif; ?>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>

                                <?php if (!$voucherList): ?>
                                    <tr>
                                        <td colspan="8" class="text-center text-muted">
                                            Voucher tidak ditemukan.
                                        </td>
                                    </tr>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>

        <?php endif; ?>

    </main>
</div>

<?php if ($tab === 'dashboard'): ?>
    <script src="https://cdn.jsdelivr.net/npm/chart.js"></script>

    <script>
    const salesCanvas = document.getElementById('salesChart');

    new Chart(salesCanvas, {
        type: 'line',
        data: {
            labels: <?= json_encode($chartLabels) ?>,
            datasets: [{
                label: 'Penjualan',
                data: <?= json_encode($chartValues) ?>,
                borderWidth: 3,
                tension: 0.3,
                fill: true
            }]
        },
        options: {
            responsive: true,
            plugins: {
                legend: {
                    display: true
                }
            },
            scales: {
                y: {
                    beginAtZero: true,
                    ticks: {
                        callback: function(value) {
                            return 'Rp ' + Number(value).toLocaleString('id-ID');
                        }
                    }
                }
            }
        }
    });
    </script>
<?php endif; ?>

<?php include 'footer.php'; ?>
