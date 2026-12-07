<?php
require_once __DIR__ . '/config.php';

function e($value) { return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8'); }
function rupiah($value) { return 'Rp' . number_format((float)$value, 0, ',', '.'); }
function redirect($url) { header("Location: $url"); exit; }
function current_user() { return $_SESSION['user'] ?? null; }
function require_login() {
    if (!current_user()) redirect('login.php');
}
function require_role($role) {
    require_login();
    if (current_user()['role'] !== $role) {
        http_response_code(403);
        exit('Akses ditolak.');
    }
}
function flash($message, $type='success') {
    $_SESSION['flash'] = ['message'=>$message, 'type'=>$type];
}
function show_flash() {
    if (!empty($_SESSION['flash'])) {
        $f = $_SESSION['flash']; unset($_SESSION['flash']);
        echo '<div class="alert alert-'.e($f['type']).'">'.e($f['message']).'</div>';
    }
}
function csrf_token() {
    if (empty($_SESSION['csrf'])) $_SESSION['csrf'] = bin2hex(random_bytes(32));
    return $_SESSION['csrf'];
}
function verify_csrf() {
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $sent = $_POST['csrf'] ?? '';
        $known = $_SESSION['csrf'] ?? '';
        // Reject when the session has no token yet: hash_equals('', '') would otherwise pass.
        if ($known === '' || !is_string($sent) || !hash_equals($known, $sent)) {
            http_response_code(419); exit('Permintaan tidak valid. Muat ulang halaman.');
        }
    }
}
function cart_count() {
    return array_sum($_SESSION['cart'] ?? []);
}

// =====================================================
// VOUCHER
// =====================================================

/**
 * Status voucher untuk tampilan seller/admin.
 * Mengembalikan ['valid' => bool, 'label' => 'Berlaku'|'Tidak berlaku', 'reason' => string].
 */
function voucher_status(array $v, ?string $today = null): array {
    $today = $today ?? date('Y-m-d');

    if ((int)$v['is_active'] !== 1) {
        return ['valid' => false, 'label' => 'Tidak berlaku', 'reason' => 'Dinonaktifkan'];
    }
    if (!empty($v['start_date']) && $v['start_date'] > $today) {
        return ['valid' => false, 'label' => 'Tidak berlaku', 'reason' => 'Belum dimulai'];
    }
    if (!empty($v['valid_until']) && $v['valid_until'] < $today) {
        return ['valid' => false, 'label' => 'Tidak berlaku', 'reason' => 'Kedaluwarsa'];
    }
    if ((int)$v['used_count'] >= (int)$v['quota']) {
        return ['valid' => false, 'label' => 'Tidak berlaku', 'reason' => 'Kuota habis'];
    }
    return ['valid' => true, 'label' => 'Berlaku', 'reason' => ''];
}

/**
 * Mencari dan memvalidasi voucher untuk checkout.
 *
 * Voucher hanya cocok bila dibuat oleh toko yang produknya ada di keranjang
 * ($storeSubtotals: store_id => subtotal item toko itu). Kode yang sama milik
 * toko lain TIDAK pernah cocok.
 *
 * Hasil:
 *  ['status' => 'ok',     'voucher' => row, 'discount' => float]
 *  ['status' => 'choose', 'choices' => [row...]]   (kode cocok >1 toko, pembeli harus memilih)
 *  ['status' => 'error',  'message' => string]
 *
 * $lock = true (di dalam transaksi) mengunci baris voucher agar kuota aman.
 */
function resolve_voucher(PDO $pdo, string $code, array $storeSubtotals, ?int $chosenStoreId, int $userId, bool $lock = false): array {
    $code = strtoupper(trim($code));
    $storeIds = array_map('intval', array_keys($storeSubtotals));

    $notFound = [
        'status' => 'error',
        'message' => 'Kode voucher tidak berlaku untuk toko di keranjang Anda.',
    ];

    if ($code === '' || !$storeIds) {
        return $notFound;
    }

    $in = implode(',', array_fill(0, count($storeIds), '?'));
    $sql = "
        SELECT v.*, s.store_name
        FROM vouchers v
        JOIN stores s ON s.id = v.store_id
        WHERE v.code = ?
        AND v.store_id IN ($in)
        ORDER BY s.store_name ASC
    ";
    if ($lock) {
        $sql .= ' FOR UPDATE';
    }

    $st = $pdo->prepare($sql);
    $st->execute(array_merge([$code], $storeIds));
    $matches = $st->fetchAll(PDO::FETCH_ASSOC);

    if (!$matches) {
        return $notFound;
    }

    if (count($matches) === 1) {
        $voucher = $matches[0];
    } else {
        $voucher = null;
        foreach ($matches as $m) {
            if ($chosenStoreId !== null && (int)$m['store_id'] === $chosenStoreId) {
                $voucher = $m;
                break;
            }
        }
        if ($voucher === null) {
            return ['status' => 'choose', 'choices' => $matches];
        }
    }

    $storeSubtotal = (float)($storeSubtotals[(int)$voucher['store_id']] ?? 0);
    $today = (string)$pdo->query('SELECT CURDATE()')->fetchColumn();
    $state = voucher_status($voucher, $today);

    if (!$state['valid']) {
        $messages = [
            'Dinonaktifkan' => 'Voucher ini sedang tidak berlaku.',
            'Belum dimulai' => 'Voucher ini belum dimulai.',
            'Kedaluwarsa'   => 'Voucher ini sudah berakhir.',
            'Kuota habis'   => 'Kuota voucher ini sudah habis.',
        ];
        return ['status' => 'error', 'message' => $messages[$state['reason']] ?? 'Voucher tidak berlaku.'];
    }

    $minPurchase = (float)$voucher['min_purchase'];
    if ($storeSubtotal < $minPurchase) {
        return [
            'status' => 'error',
            'message' => 'Subtotal produk toko ' . $voucher['store_name'] .
                ' belum mencapai minimum ' . rupiah($minPurchase) . ' untuk voucher ini.',
        ];
    }

    $used = $pdo->prepare('SELECT COUNT(*) FROM voucher_usages WHERE voucher_id = ? AND user_id = ?');
    $used->execute([(int)$voucher['id'], $userId]);
    if ((int)$used->fetchColumn() >= (int)$voucher['limit_per_user']) {
        return ['status' => 'error', 'message' => 'Batas pemakaian voucher ini untuk akun Anda sudah tercapai.'];
    }

    $discount = min((float)$voucher['discount_value'], $storeSubtotal);

    return ['status' => 'ok', 'voucher' => $voucher, 'discount' => $discount];
}

/**
 * Mengembalikan pemakaian voucher saat pesanan dibatalkan.
 * Idempoten: aman dipanggil berulang untuk pesanan yang sama.
 * Riwayat pesanan (orders.voucher_code / discount_amount) tidak diubah.
 */
function release_voucher_usage(PDO $pdo, int $orderId): void {
    $st = $pdo->prepare('SELECT voucher_id FROM voucher_usages WHERE order_id = ?');
    $st->execute([$orderId]);
    $voucherId = $st->fetchColumn();

    if ($voucherId === false) {
        return;
    }

    $del = $pdo->prepare('DELETE FROM voucher_usages WHERE order_id = ?');
    $del->execute([$orderId]);

    if ($del->rowCount() > 0) {
        $pdo->prepare('UPDATE vouchers SET used_count = GREATEST(used_count - 1, 0) WHERE id = ?')
            ->execute([(int)$voucherId]);
    }
}
