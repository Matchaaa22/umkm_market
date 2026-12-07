<?php
require_once 'functions.php';
require_role('seller');

$st = $pdo->prepare('SELECT id, store_name FROM stores WHERE user_id = ?');
$st->execute([current_user()['id']]);
$store = $st->fetch();

if (!$store) exit('Toko tidak ditemukan.');

$storeId = (int)$store['id'];

// Ambil voucher milik toko ini (selalu difilter store_id: cegah akses voucher toko lain)
$loadOwn = function (int $id) use ($pdo, $storeId) {
    $q = $pdo->prepare('SELECT * FROM vouchers WHERE id = ? AND store_id = ?');
    $q->execute([$id, $storeId]);
    return $q->fetch();
};

// =====================================================
// PROSES FORM
// =====================================================

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();

    $action = $_POST['action'] ?? '';

    // ---- Aktif / nonaktif ----
    if ($action === 'toggle') {
        $v = $loadOwn((int)($_POST['id'] ?? 0));
        if (!$v) {
            flash('Voucher tidak ditemukan.', 'danger');
            redirect('seller_vouchers.php');
        }
        $pdo->prepare('UPDATE vouchers SET is_active = ? WHERE id = ? AND store_id = ?')
            ->execute([(int)$v['is_active'] === 1 ? 0 : 1, $v['id'], $storeId]);
        flash('Status voucher diperbarui.');
        redirect('seller_vouchers.php');
    }

    // ---- Buat / ubah ----
    if ($action === 'save') {
        $id = (int)($_POST['id'] ?? 0);
        $existing = null;

        if ($id > 0) {
            $existing = $loadOwn($id);
            if (!$existing) {
                flash('Voucher tidak ditemukan.', 'danger');
                redirect('seller_vouchers.php');
            }
        }

        $code = strtoupper(trim($_POST['code'] ?? ''));
        $title = trim($_POST['title'] ?? '');
        $value = (float)($_POST['discount_value'] ?? 0);
        $min = (float)($_POST['min_purchase'] ?? 0);
        $quota = (int)($_POST['quota'] ?? 0);
        $perUser = (int)($_POST['limit_per_user'] ?? 0);
        $start = trim($_POST['start_date'] ?? '');
        $end = trim($_POST['valid_until'] ?? '');
        $active = isset($_POST['is_active']) ? 1 : 0;

        if ($existing) {
            $code = $existing['code']; // kode tidak dapat diubah
        }

        $err = '';
        $dateOk = fn($d) => (bool)preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) && strtotime($d) !== false;

        if (!preg_match('/^[A-Z0-9-]{3,50}$/', $code)) {
            $err = 'Kode harus 3-50 karakter: huruf, angka, atau tanda hubung.';
        } elseif ($title === '' || mb_strlen($title) > 150) {
            $err = 'Judul wajib diisi (maksimal 150 karakter).';
        } elseif ($value <= 0) {
            $err = 'Potongan harus lebih dari 0.';
        } elseif ($min < 0) {
            $err = 'Minimal subtotal tidak boleh negatif.';
        } elseif ($min > 0 && $value > $min) {
            $err = 'Potongan tidak boleh lebih besar dari minimal subtotal.';
        } elseif ($quota < 1) {
            $err = 'Kuota minimal 1.';
        } elseif ($existing && $quota < (int)$existing['used_count']) {
            $err = 'Kuota tidak boleh di bawah jumlah pemakaian (' . (int)$existing['used_count'] . ').';
        } elseif ($perUser < 1 || $perUser > $quota) {
            $err = 'Batas pakai per pembeli minimal 1 dan tidak boleh melebihi kuota.';
        } elseif (!$dateOk($start) || !$dateOk($end)) {
            $err = 'Tanggal mulai dan berakhir wajib diisi.';
        } elseif ($end < $start) {
            $err = 'Tanggal berakhir tidak boleh sebelum tanggal mulai.';
        }

        if ($err === '') {
            try {
                if ($existing) {
                    $pdo->prepare('
                        UPDATE vouchers
                        SET title = ?, discount_value = ?, min_purchase = ?, quota = ?,
                            limit_per_user = ?, start_date = ?, valid_until = ?, is_active = ?
                        WHERE id = ? AND store_id = ?
                    ')->execute([$title, $value, $min, $quota, $perUser, $start, $end, $active, $id, $storeId]);
                    flash('Voucher berhasil diperbarui.');
                } else {
                    $pdo->prepare('
                        INSERT INTO vouchers
                        (store_id, code, title, discount_value, min_purchase, quota,
                         limit_per_user, start_date, valid_until, is_active)
                        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
                    ')->execute([$storeId, $code, $title, $value, $min, $quota, $perUser, $start, $end, $active]);
                    flash('Voucher berhasil dibuat.');
                }
                redirect('seller_vouchers.php');
            } catch (PDOException $e) {
                if ($e->getCode() === '23000') {
                    $err = 'Kode voucher "' . $code . '" sudah kamu gunakan di toko ini.';
                } else {
                    throw $e;
                }
            }
        }

        flash($err, 'danger');
        $_SESSION['voucher_old'] = $_POST;
        redirect('seller_vouchers.php' . ($existing ? '?edit=' . $id : ''));
    }

    redirect('seller_vouchers.php');
}

// =====================================================
// DATA TAMPILAN
// =====================================================

$editing = null;
if (isset($_GET['edit'])) {
    $editing = $loadOwn((int)$_GET['edit']);
}

$old = $_SESSION['voucher_old'] ?? null;
unset($_SESSION['voucher_old']);

$f = [
    'code' => '',
    'title' => '',
    'discount_value' => '',
    'min_purchase' => '0',
    'quota' => '100',
    'limit_per_user' => '1',
    'start_date' => date('Y-m-d'),
    'valid_until' => date('Y-m-d', strtotime('+30 days')),
    'is_active' => 1,
];

if ($editing) {
    foreach ($f as $k => $_) {
        $f[$k] = $editing[$k];
    }
}
if ($old) {
    foreach ($f as $k => $_) {
        if (array_key_exists($k, $old)) $f[$k] = $old[$k];
    }
    $f['is_active'] = isset($old['is_active']) ? 1 : 0;
}

$list = $pdo->prepare('SELECT * FROM vouchers WHERE store_id = ? ORDER BY created_at DESC, id DESC');
$list->execute([$storeId]);
$vouchers = $list->fetchAll();
$today = (string)$pdo->query('SELECT CURDATE()')->fetchColumn();

$page_title = 'Kelola Voucher';
include 'header.php';
?>

<h2>Kelola Voucher</h2>
<p class="text-muted">
    Voucher untuk toko <strong><?= e($store['store_name']) ?></strong>.
    Potongan berupa nominal rupiah dan hanya berlaku untuk produk tokomu.
</p>

<div class="card card-body shadow-sm mb-4">
    <h5 class="mb-3"><?= $editing ? 'Ubah Voucher' : 'Buat Voucher Baru' ?></h5>

    <form method="POST">
        <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
        <input type="hidden" name="action" value="save">
        <input type="hidden" name="id" value="<?= $editing ? (int)$editing['id'] : 0 ?>">

        <div class="row g-3">
            <div class="col-md-4">
                <label class="form-label">Kode Voucher</label>
                <input name="code" class="form-control text-uppercase"
                       maxlength="50" required
                       placeholder="Contoh: RAMADHANSALE"
                       value="<?= e($f['code']) ?>"
                       <?= $editing ? 'readonly' : '' ?>>
                <small class="text-muted">
                    <?= $editing
                        ? 'Kode tidak dapat diubah.'
                        : 'Boleh sama dengan kode toko lain, tetapi unik di tokomu.' ?>
                </small>
            </div>

            <div class="col-md-8">
                <label class="form-label">Judul</label>
                <input name="title" class="form-control" maxlength="150" required
                       placeholder="Contoh: Diskon Ramadhan"
                       value="<?= e($f['title']) ?>">
            </div>

            <div class="col-md-4">
                <label class="form-label">Potongan (Rp)</label>
                <input type="number" name="discount_value" class="form-control"
                       min="1" step="1" required
                       value="<?= e($f['discount_value']) ?>">
            </div>

            <div class="col-md-4">
                <label class="form-label">Minimal Subtotal (Rp)</label>
                <input type="number" name="min_purchase" class="form-control"
                       min="0" step="1" required
                       value="<?= e($f['min_purchase']) ?>">
                <small class="text-muted">Subtotal produk tokomu di keranjang. Isi 0 bila tanpa minimum.</small>
            </div>

            <div class="col-md-4">
                <label class="form-label">Kuota Total</label>
                <input type="number" name="quota" class="form-control"
                       min="1" step="1" required
                       value="<?= e($f['quota']) ?>">
            </div>

            <div class="col-md-4">
                <label class="form-label">Batas Pakai per Pembeli</label>
                <input type="number" name="limit_per_user" class="form-control"
                       min="1" step="1" required
                       value="<?= e($f['limit_per_user']) ?>">
            </div>

            <div class="col-md-4">
                <label class="form-label">Berlaku Mulai</label>
                <input type="date" name="start_date" class="form-control" required
                       value="<?= e($f['start_date']) ?>">
            </div>

            <div class="col-md-4">
                <label class="form-label">Berlaku Sampai</label>
                <input type="date" name="valid_until" class="form-control" required
                       value="<?= e($f['valid_until']) ?>">
            </div>

            <div class="col-12">
                <div class="form-check form-switch">
                    <input class="form-check-input" type="checkbox" role="switch"
                           name="is_active" id="is_active" value="1"
                           <?= (int)$f['is_active'] === 1 ? 'checked' : '' ?>>
                    <label class="form-check-label" for="is_active">
                        Voucher berlaku (aktif)
                    </label>
                </div>
            </div>
        </div>

        <div class="mt-3 d-flex gap-2">
            <button class="btn btn-primary">
                <?= $editing ? 'Simpan Perubahan' : 'Buat Voucher' ?>
            </button>
            <?php if ($editing): ?>
                <a href="seller_vouchers.php" class="btn btn-outline-secondary">Batal</a>
            <?php endif; ?>
        </div>
    </form>
</div>

<div class="card shadow-sm">
    <div class="card-header bg-white py-3">
        <strong>Daftar Voucher</strong>
    </div>
    <div class="table-responsive">
        <table class="table align-middle mb-0">
            <thead>
                <tr>
                    <th>Kode</th>
                    <th>Potongan</th>
                    <th>Min. Subtotal</th>
                    <th>Periode</th>
                    <th>Terpakai / Kuota</th>
                    <th>Per Pembeli</th>
                    <th>Status</th>
                    <th></th>
                </tr>
            </thead>
            <tbody>
            <?php foreach ($vouchers as $v): $s = voucher_status($v, $today); ?>
                <tr>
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
                        <span class="badge bg-<?= $s['valid'] ? 'success' : 'secondary' ?>">
                            <?= e($s['label']) ?>
                        </span>
                        <?php if ($s['reason']): ?>
                            <div class="small text-muted"><?= e($s['reason']) ?></div>
                        <?php endif; ?>
                    </td>
                    <td class="text-nowrap">
                        <a class="btn btn-sm btn-outline-primary"
                           href="seller_vouchers.php?edit=<?= (int)$v['id'] ?>">Ubah</a>

                        <form method="POST" class="d-inline">
                            <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
                            <input type="hidden" name="action" value="toggle">
                            <input type="hidden" name="id" value="<?= (int)$v['id'] ?>">
                            <button class="btn btn-sm btn-outline-<?= (int)$v['is_active'] === 1 ? 'danger' : 'success' ?>">
                                <?= (int)$v['is_active'] === 1 ? 'Nonaktifkan' : 'Aktifkan' ?>
                            </button>
                        </form>
                    </td>
                </tr>
            <?php endforeach; ?>

            <?php if (!$vouchers): ?>
                <tr>
                    <td colspan="8" class="text-center text-muted py-4">
                        Belum ada voucher.
                    </td>
                </tr>
            <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>

<?php include 'footer.php'; ?>
