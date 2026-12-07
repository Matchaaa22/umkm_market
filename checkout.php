<?php
require_once 'functions.php';
require_login();

if (current_user()['role'] !== 'customer') {
    exit('Checkout hanya untuk akun pembeli.');
}

$cart = $_SESSION['cart'] ?? [];
$cartVariants = $_SESSION['cart_variants'] ?? [];

if (!$cart) {
    redirect('cart.php');
}

// ==========================================
// PILIHAN PENGIRIMAN
// ==========================================

$shippingOptions = [
    'regular' => [
        'name' => 'Reguler',
        'cost' => 10000,
        'description' => 'Estimasi 2-4 hari'
    ],
    'express' => [
        'name' => 'Express',
        'cost' => 20000,
        'description' => 'Estimasi 1-2 hari'
    ],
    'pickup' => [
        'name' => 'Ambil di Toko',
        'cost' => 0,
        'description' => 'Ambil langsung di toko penjual'
    ]
];

// ==========================================
// PILIHAN PEMBAYARAN
// ==========================================

$paymentOptions = [
    'cod' => 'COD (Bayar di Tempat)',
    'transfer_bca' => 'Transfer Bank BCA',
    'transfer_bri' => 'Transfer Bank BRI',
    'transfer_mandiri' => 'Transfer Bank Mandiri',
    'qris' => 'QRIS',
    'dana' => 'DANA',
    'ovo' => 'OVO',
    'gopay' => 'GoPay'
];

// ==========================================
// DATA FORM
// ==========================================

$old = [
    'recipient_name' => current_user()['name'] ?? '',
    'address' => '',
    'phone' => '',
    'shipping_method' => 'regular',
    'payment_method' => 'cod',
    'voucher_code' => '',
    'voucher_store_id' => '',
    'notes' => ''
];

$error = '';
$items = [];
$storeSubtotals = [];
$subtotal = 0;
$shippingCost = 10000;
$discount = 0;
$total = 0;

// ==========================================
// FUNGSI MENGAMBIL DATA KERANJANG
// ==========================================

$loadItems = function ($lock = false) use (
    $pdo,
    $cart,
    $cartVariants
) {
    $result = [];
    $subtotalValue = 0;
    $storeSubtotalsValue = [];

    foreach ($cart as $productId => $quantity) {

        $productId = (int)$productId;
        $quantity = max(1, (int)$quantity);

        $sql = "
            SELECT id, store_id, name, price, stock, status
            FROM products
            WHERE id = ?
        ";

        if ($lock) {
            $sql .= " FOR UPDATE";
        }

        $st = $pdo->prepare($sql);
        $st->execute([$productId]);

        $product = $st->fetch(PDO::FETCH_ASSOC);

        if (!$product || $product['status'] !== 'active') {
            throw new Exception(
                'Ada produk yang sudah tidak tersedia. Periksa keranjang.'
            );
        }

        // Ambil variasi produk
        $variantSql = "
            SELECT id, variation_name, stock
            FROM product_variants
            WHERE product_id = ?
        ";

        if ($lock) {
            $variantSql .= " FOR UPDATE";
        }

        $vs = $pdo->prepare($variantSql);
        $vs->execute([$productId]);

        $variants = $vs->fetchAll(PDO::FETCH_ASSOC);

        $variantId = null;
        $variationName = null;
        $availableStock = (int)$product['stock'];

        if (count($variants) > 0) {

            $selectedVariantId = (int)(
                $cartVariants[$productId] ?? 0
            );

            $selectedVariant = null;

            foreach ($variants as $variant) {
                if ((int)$variant['id'] === $selectedVariantId) {
                    $selectedVariant = $variant;
                    break;
                }
            }

            if (!$selectedVariant) {
                throw new Exception(
                    'Variasi produk "' . $product['name'] .
                    '" belum dipilih atau tidak tersedia.'
                );
            }

            $variantId = (int)$selectedVariant['id'];
            $variationName = $selectedVariant['variation_name'];
            $availableStock = (int)$selectedVariant['stock'];
        }

        if ($quantity > $availableStock) {
            throw new Exception(
                'Stok produk "' . $product['name'] .
                '" tidak mencukupi.'
            );
        }

        $price = (float)$product['price'];
        $itemSubtotal = $price * $quantity;

        $storeId = (int)$product['store_id'];
        $storeSubtotalsValue[$storeId] =
            ($storeSubtotalsValue[$storeId] ?? 0) + $itemSubtotal;

        $result[] = [
            'product_id' => $productId,
            'store_id' => $storeId,
            'name' => $product['name'],
            'price' => $price,
            'quantity' => $quantity,
            'subtotal' => $itemSubtotal,
            'variant_id' => $variantId,
            'variation_name' => $variationName
        ];

        $subtotalValue += $itemSubtotal;
    }

    return [
        'items' => $result,
        'subtotal' => $subtotalValue,
        'store_subtotals' => $storeSubtotalsValue
    ];
};

// ==========================================
// HITUNG TOTAL AWAL
// ==========================================

try {
    $data = $loadItems();

    $items = $data['items'];
    $subtotal = $data['subtotal'];
    $storeSubtotals = $data['store_subtotals'];

    $shippingCost = $shippingOptions['regular']['cost'];
    $total = $subtotal + $shippingCost;

} catch (Throwable $e) {
    $error = $e->getMessage();
}

// ==========================================
// PROSES CHECKOUT
// ==========================================

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    verify_csrf();

    foreach ($old as $key => $value) {
        $old[$key] = trim($_POST[$key] ?? $value);
    }

    $shippingMethod = $old['shipping_method'];
    $paymentMethod = $old['payment_method'];
    $voucherCode = strtoupper($old['voucher_code']);
    $old['voucher_code'] = $voucherCode;
    $chosenStoreId = ctype_digit($old['voucher_store_id'])
        ? (int)$old['voucher_store_id']
        : null;

    // "claim" hanya memeriksa voucher (tanpa membuat pesanan); hasilnya ditampilkan di bawah.
    $action = ($_POST['action'] ?? 'order') === 'claim' ? 'claim' : 'order';

    if ($action === 'claim') {
        // tidak ada validasi data penerima pada klaim voucher
    } elseif ($old['recipient_name'] === '') {
        $error = 'Nama penerima wajib diisi.';
    } elseif ($old['address'] === '') {
        $error = 'Alamat pengiriman wajib diisi.';
    } elseif ($old['phone'] === '') {
        $error = 'Nomor telepon wajib diisi.';
    } elseif (!isset($shippingOptions[$shippingMethod])) {
        $error = 'Metode pengiriman tidak valid.';
    } elseif (!isset($paymentOptions[$paymentMethod])) {
        $error = 'Metode pembayaran tidak valid.';
    }

    if ($error === '' && $action === 'order') {

        try {

            $pdo->beginTransaction();

            // Ambil stok terbaru
            $data = $loadItems(true);

            $items = $data['items'];
            $subtotal = $data['subtotal'];
            $storeSubtotals = $data['store_subtotals'];

            $shippingCost = $shippingOptions[$shippingMethod]['cost'];
            $discount = 0;
            $voucher = null;

            // ==================================
            // VALIDASI VOUCHER (ulang di server)
            // ==================================
            // Voucher hanya cocok dengan toko yang produknya ada di keranjang.
            // Baris voucher dikunci (FOR UPDATE) agar kuota tidak terlewati.

            if ($voucherCode !== '') {

                $vres = resolve_voucher(
                    $pdo,
                    $voucherCode,
                    $storeSubtotals,
                    $chosenStoreId,
                    (int)current_user()['id'],
                    true
                );

                if ($vres['status'] === 'choose') {
                    throw new Exception(
                        'Kode voucher dipakai beberapa toko di keranjang. ' .
                        'Pilih toko untuk voucher, lalu klik Klaim.'
                    );
                }

                if ($vres['status'] === 'error') {
                    throw new Exception($vres['message']);
                }

                $voucher = $vres['voucher'];
                $discount = $vres['discount'];
            }

            $total = $subtotal + $shippingCost - $discount;

            // ==================================
            // SIMPAN PESANAN
            // ==================================

            $insertOrder = $pdo->prepare("
                INSERT INTO orders (
                    user_id,
                    recipient_name,
                    total_amount,
                    shipping_address,
                    phone,
                    status,
                    shipping_method,
                    shipping_cost,
                    payment_method,
                    voucher_code,
                    voucher_id,
                    discount_amount,
                    notes
                )
                VALUES (
                    ?, ?, ?, ?, ?, 'pending',
                    ?, ?, ?, ?, ?, ?, ?
                )
            ");

            $insertOrder->execute([
                current_user()['id'],
                $old['recipient_name'],
                $total,
                $old['address'],
                $old['phone'],
                $shippingMethod,
                $shippingCost,
                $paymentMethod,
                $voucher ? $voucher['code'] : null,
                $voucher ? (int)$voucher['id'] : null,
                $discount,
                $old['notes']
            ]);

            $orderId = (int)$pdo->lastInsertId();

            // Catat pemakaian voucher (jejak per pembeli + penghitung kuota)
            if ($voucher) {

                $pdo->prepare("
                    INSERT INTO voucher_usages
                    (voucher_id, user_id, order_id, discount_amount)
                    VALUES (?, ?, ?, ?)
                ")->execute([
                    (int)$voucher['id'],
                    current_user()['id'],
                    $orderId,
                    $discount
                ]);

                $pdo->prepare("
                    UPDATE vouchers
                    SET used_count = used_count + 1
                    WHERE id = ?
                ")->execute([(int)$voucher['id']]);
            }

            // ==================================
            // SIMPAN DETAIL DAN KURANGI STOK
            // ==================================

            foreach ($items as $item) {

                $productId = $item['product_id'];
                $qty = $item['quantity'];

                if ($item['variant_id'] !== null) {

                    // Kurangi stok variasi
                    $updateVariant = $pdo->prepare("
                        UPDATE product_variants
                        SET stock = stock - ?
                        WHERE id = ?
                        AND product_id = ?
                        AND stock >= ?
                    ");

                    $updateVariant->execute([
                        $qty,
                        $item['variant_id'],
                        $productId,
                        $qty
                    ]);

                    if ($updateVariant->rowCount() !== 1) {
                        throw new Exception(
                            'Stok variasi berubah. Silakan ulangi checkout.'
                        );
                    }
                }

                // Kurangi stok produk
                $updateProduct = $pdo->prepare("
                    UPDATE products
                    SET stock = stock - ?
                    WHERE id = ?
                    AND stock >= ?
                ");

                $updateProduct->execute([
                    $qty,
                    $productId,
                    $qty
                ]);

                if ($updateProduct->rowCount() !== 1) {
                    throw new Exception(
                        'Stok produk tidak mencukupi.'
                    );
                }

                // Simpan detail pesanan
                $insertItem = $pdo->prepare("
                    INSERT INTO order_items (
                        order_id,
                        product_id,
                        variant_id,
                        variation_name,
                        quantity,
                        price
                    )
                    VALUES (?, ?, ?, ?, ?, ?)
                ");

                $insertItem->execute([
                    $orderId,
                    $productId,
                    $item['variant_id'],
                    $item['variation_name'],
                    $qty,
                    $item['price']
                ]);
            }

            $pdo->commit();

            unset($_SESSION['cart']);
            unset($_SESSION['cart_variants']);

            flash(
                'Pesanan berhasil dibuat. Silakan tunggu konfirmasi penjual.'
            );

            redirect('orders.php');

        } catch (Throwable $e) {

            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }

            $error = $e->getMessage();
        }
    }
}

// ==========================================
// DATA TAMPILAN
// ==========================================

if (isset($shippingOptions[$old['shipping_method']])) {
    $shippingCost =
        $shippingOptions[$old['shipping_method']]['cost'];
}

// Status voucher untuk ditampilkan (tanpa mengunci / mengubah data).
// Rincian diskon hanya muncul bila voucher dipakai.
$voucherView = null;
$discount = 0;

if ($items && $old['voucher_code'] !== '') {
    $chosen = ctype_digit($old['voucher_store_id'])
        ? (int)$old['voucher_store_id']
        : null;

    $voucherView = resolve_voucher(
        $pdo,
        $old['voucher_code'],
        $storeSubtotals,
        $chosen,
        (int)current_user()['id']
    );

    if ($voucherView['status'] === 'ok') {
        $discount = $voucherView['discount'];
    }
}

$total = $subtotal + $shippingCost - $discount;

$page_title = 'Checkout';
include 'header.php';
?>

<div class="container py-4">

    <h1 class="h3 mb-4">Checkout</h1>

    <?php if ($error !== ''): ?>
        <div class="alert alert-danger">
            <?= e($error) ?>
        </div>
    <?php endif; ?>

    <?php if (!$items): ?>

        <div class="alert alert-warning">
            Keranjang tidak dapat diproses.
            <a href="cart.php">Kembali ke keranjang</a>
        </div>

    <?php else: ?>

    <form method="post">

        <input type="hidden" name="csrf"
               value="<?= e(csrf_token()) ?>">

        <!-- Tombol bawaan saat tekan Enter: buat pesanan (bukan klaim voucher) -->
        <button type="submit" name="action" value="order"
                class="d-none" tabindex="-1" aria-hidden="true"></button>

        <div class="row g-4">

            <!-- BAGIAN KIRI -->
            <div class="col-lg-7">

                <!-- DATA PENERIMA -->
                <div class="card border-0 shadow-sm mb-4">
                    <div class="card-body p-4">

                        <h2 class="h5 mb-3">
                            <i class="bi bi-person-circle me-2"></i>
                            Data Penerima
                        </h2>

                        <div class="mb-3">
                            <label class="form-label">Nama Penerima</label>
                            <input type="text"
                                   name="recipient_name"
                                   class="form-control"
                                   value="<?= e($old['recipient_name']) ?>"
                                   required>
                        </div>

                        <div class="mb-3">
                            <label class="form-label">Nomor Telepon</label>
                            <input type="tel"
                                   name="phone"
                                   class="form-control"
                                   placeholder="Contoh: 081234567890"
                                   value="<?= e($old['phone']) ?>"
                                   required>
                        </div>

                        <div class="mb-3">
                            <label class="form-label">Alamat Lengkap</label>
                            <textarea name="address"
                                      class="form-control"
                                      rows="3"
                                      placeholder="Jalan, nomor rumah, RT/RW, kecamatan, kota..."
                                      required><?= e($old['address']) ?></textarea>
                        </div>

                        <div class="mb-0">
                            <label class="form-label">
                                Catatan untuk Penjual
                            </label>

                            <textarea name="notes"
                                      class="form-control"
                                      rows="2"
                                      placeholder="Contoh: Tolong dikemas dengan aman."><?= e($old['notes']) ?></textarea>
                        </div>

                    </div>
                </div>

                <!-- PENGIRIMAN -->
                <div class="card border-0 shadow-sm mb-4">
                    <div class="card-body p-4">

                        <h2 class="h5 mb-3">
                            <i class="bi bi-truck me-2"></i>
                            Metode Pengiriman
                        </h2>

                        <?php foreach ($shippingOptions as $key => $option): ?>

                            <label class="border rounded p-3 mb-2 d-flex align-items-center gap-3">

                                <input type="radio"
                                       name="shipping_method"
                                       value="<?= e($key) ?>"
                                       <?= $old['shipping_method'] === $key ? 'checked' : '' ?>
                                       required>

                                <div class="flex-grow-1">
                                    <strong><?= e($option['name']) ?></strong>

                                    <div class="small text-muted">
                                        <?= e($option['description']) ?>
                                    </div>
                                </div>

                                <strong>
                                    <?= $option['cost'] == 0
                                        ? 'Gratis'
                                        : rupiah($option['cost']) ?>
                                </strong>

                            </label>

                        <?php endforeach; ?>

                        <small class="text-muted">
                            Biaya pengiriman merupakan simulasi untuk demo akademik.
                        </small>

                    </div>
                </div>

                <!-- PEMBAYARAN -->
                <div class="card border-0 shadow-sm mb-4">
                    <div class="card-body p-4">

                        <h2 class="h5 mb-4">
                            <i class="bi bi-credit-card me-2"></i>
                            Metode Pembayaran
                        </h2>

                        <!-- COD -->
                        <h6 class="text-muted mb-2">Bayar di Tempat</h6>

                        <label class="payment-option border rounded p-3 mb-3 d-flex align-items-center gap-3">
                            <input type="radio"
                                   name="payment_method"
                                   value="cod"
                                   <?= $old['payment_method'] === 'cod' ? 'checked' : '' ?>
                                   required>

                            <div class="flex-grow-1">
                                <strong>COD</strong>
                                <div class="small text-muted">
                                    Bayar ketika pesanan diterima.
                                </div>
                            </div>

                            <i class="bi bi-cash-stack fs-3 text-success"></i>
                        </label>

                        <!-- TRANSFER BANK -->
                        <h6 class="text-muted mb-2 mt-3">Transfer Bank</h6>

                        <?php
                        $banks = [
                            'transfer_bca' => [
                                'name' => 'Bank BCA',
                                'icon' => 'bi-bank'
                            ],
                            'transfer_bri' => [
                                'name' => 'Bank BRI',
                                'icon' => 'bi-bank'
                            ],
                            'transfer_mandiri' => [
                                'name' => 'Bank Mandiri',
                                'icon' => 'bi-bank'
                            ]
                        ];
                        ?>

                        <?php foreach ($banks as $key => $bank): ?>

                            <label class="payment-option border rounded p-3 mb-2 d-flex align-items-center gap-3">

                                <input type="radio"
                                       name="payment_method"
                                       value="<?= e($key) ?>"
                                       <?= $old['payment_method'] === $key ? 'checked' : '' ?>>

                                <div class="flex-grow-1">
                                    <strong><?= e($bank['name']) ?></strong>
                                    <div class="small text-muted">
                                        Pembayaran melalui transfer bank.
                                    </div>
                                </div>

                                <i class="bi <?= e($bank['icon']) ?> fs-3 text-primary"></i>

                            </label>

                        <?php endforeach; ?>

                        <!-- E-WALLET DAN QRIS -->
                        <h6 class="text-muted mb-2 mt-3">
                            E-Wallet dan Pembayaran Digital
                        </h6>

                        <?php
                        $digitalPayments = [
                            'qris' => [
                                'name' => 'QRIS',
                                'icon' => 'bi-qr-code'
                            ],
                            'dana' => [
                                'name' => 'DANA',
                                'icon' => 'bi-wallet2'
                            ],
                            'ovo' => [
                                'name' => 'OVO',
                                'icon' => 'bi-wallet2'
                            ],
                            'gopay' => [
                                'name' => 'GoPay',
                                'icon' => 'bi-wallet2'
                            ]
                        ];
                        ?>

                        <?php foreach ($digitalPayments as $key => $method): ?>

                            <label class="payment-option border rounded p-3 mb-2 d-flex align-items-center gap-3">

                                <input type="radio"
                                       name="payment_method"
                                       value="<?= e($key) ?>"
                                       <?= $old['payment_method'] === $key ? 'checked' : '' ?>>

                                <div class="flex-grow-1">
                                    <strong><?= e($method['name']) ?></strong>
                                    <div class="small text-muted">
                                        Pembayaran digital.
                                    </div>
                                </div>

                                <i class="bi <?= e($method['icon']) ?> fs-3 text-primary"></i>

                            </label>

                        <?php endforeach; ?>

                        <!-- INFORMASI PEMBAYARAN -->
                        <div id="paymentInfo"
                             class="alert alert-info mt-3 mb-0">

                            Pilih metode pembayaran yang diinginkan.

                        </div>

                    </div>
                </div>

            </div>

            <!-- BAGIAN KANAN -->
            <div class="col-lg-5">

                <div class="card border-0 shadow-sm">
                    <div class="card-body p-4">

                        <h2 class="h5 mb-4">
                            <i class="bi bi-receipt me-2"></i>
                            Ringkasan Pesanan
                        </h2>

                        <?php foreach ($items as $item): ?>

                            <div class="d-flex justify-content-between gap-3 mb-3">

                                <div>
                                    <strong><?= e($item['name']) ?></strong>

                                    <?php if ($item['variation_name']): ?>
                                        <div class="small text-muted">
                                            Variasi:
                                            <?= e($item['variation_name']) ?>
                                        </div>
                                    <?php endif; ?>

                                    <div class="small text-muted">
                                        <?= $item['quantity'] ?> ×
                                        <?= rupiah($item['price']) ?>
                                    </div>
                                </div>

                                <strong>
                                    <?= rupiah($item['subtotal']) ?>
                                </strong>

                            </div>

                        <?php endforeach; ?>

                        <hr>

                        <div class="d-flex justify-content-between mb-2">
                            <span>Subtotal (jumlah item &times; harga)</span>
                            <strong><?= rupiah($subtotal) ?></strong>
                        </div>

                        <div class="d-flex justify-content-between mb-2">
                            <span>Ongkos Kirim</span>
                            <strong id="shippingDisplay">
                                <?= rupiah($shippingCost) ?>
                            </strong>
                        </div>

                        <?php if ($discount > 0): ?>
                            <div class="d-flex justify-content-between mb-2 text-success">
                                <span>
                                    Diskon voucher
                                    (<?= e($voucherView['voucher']['code']) ?>,
                                    <?= e($voucherView['voucher']['store_name']) ?>)
                                </span>
                                <strong id="discountDisplay">
                                    -<?= rupiah($discount) ?>
                                </strong>
                            </div>
                        <?php endif; ?>

                        <hr>

                        <div class="mb-3">
                            <label class="form-label">
                                <i class="bi bi-ticket-perforated me-1"></i>
                                Kode Voucher
                            </label>

                            <div class="input-group">
                                <input type="text"
                                       name="voucher_code"
                                       id="voucherCode"
                                       class="form-control text-uppercase"
                                       placeholder="Contoh: RAMADHANSALE"
                                       maxlength="50"
                                       value="<?= e($old['voucher_code']) ?>">

                                <button type="submit"
                                        name="action"
                                        value="claim"
                                        id="claimBtn"
                                        formnovalidate
                                        class="btn btn-outline-primary">
                                    Klaim
                                </button>
                            </div>

                            <?php if ($voucherView && $voucherView['status'] === 'choose'): ?>
                                <div class="mt-2">
                                    <label class="form-label small mb-1">
                                        Kode ini dipakai beberapa toko di keranjang.
                                        Pilih toko untuk voucher:
                                    </label>
                                    <select name="voucher_store_id"
                                            class="form-select form-select-sm">
                                        <option value="">-- Pilih toko --</option>
                                        <?php foreach ($voucherView['choices'] as $choice): ?>
                                            <option value="<?= (int)$choice['store_id'] ?>">
                                                <?= e($choice['store_name']) ?>
                                                (potongan <?= rupiah($choice['discount_value']) ?>)
                                            </option>
                                        <?php endforeach; ?>
                                    </select>
                                    <small class="text-muted">
                                        Setelah memilih, klik Klaim.
                                    </small>
                                </div>
                            <?php elseif ($voucherView && $voucherView['status'] === 'ok'): ?>
                                <input type="hidden" name="voucher_store_id"
                                       value="<?= (int)$voucherView['voucher']['store_id'] ?>">
                                <div class="small text-success mt-1">
                                    <i class="bi bi-check-circle me-1"></i>
                                    Voucher dari <?= e($voucherView['voucher']['store_name']) ?>
                                    diklaim: potongan <?= rupiah($discount) ?>.
                                </div>
                            <?php elseif ($voucherView && $voucherView['status'] === 'error'
                                          && $voucherView['message'] !== $error): ?>
                                <div class="small text-danger mt-1">
                                    <?= e($voucherView['message']) ?>
                                </div>
                            <?php endif; ?>

                            <?php if (!$voucherView): ?>
                                <small class="text-muted">
                                    Masukkan kode voucher dari toko produk yang kamu beli, lalu klik Klaim.
                                </small>
                            <?php endif; ?>
                        </div>

                        <div class="bg-light rounded p-3 mb-3">

                            <div class="d-flex justify-content-between">
                                <strong>Total Pembayaran</strong>

                                <strong class="text-primary fs-5"
                                        id="totalDisplay">
                                    <?= rupiah($total) ?>
                                </strong>
                            </div>

                            <?php if ($discount > 0): ?>
                                <small class="text-muted">
                                    Sudah dikurangi voucher.
                                </small>
                            <?php endif; ?>

                        </div>

                        <button type="submit"
                                name="action"
                                value="order"
                                class="btn btn-primary btn-lg w-100">
                            <i class="bi bi-bag-check me-2"></i>
                            Buat Pesanan
                        </button>

                        <a href="cart.php"
                           class="btn btn-outline-secondary w-100 mt-2">
                            Kembali ke Keranjang
                        </a>

                        <div class="text-center mt-3">
                            <small class="text-muted">
                                <i class="bi bi-shield-check me-1"></i>
                                Checkout aman dan tervalidasi
                            </small>
                        </div>

                    </div>
                </div>

            </div>

        </div>

    </form>

    <?php endif; ?>

</div>

<style>
.payment-option {
    cursor: pointer;
    transition: .2s;
    background: #fff;
}

.payment-option:hover {
    border-color: #0d6efd !important;
    background: #f8faff;
}

.payment-option:has(input:checked) {
    border-color: #0d6efd !important;
    background: #f0f6ff;
}

.payment-option input {
    width: 18px;
    height: 18px;
    cursor: pointer;
}
</style>

<script>
document.addEventListener('DOMContentLoaded', function () {

    // ==================================
    // INFORMASI METODE PEMBAYARAN
    // ==================================

    const paymentInfo = document.getElementById('paymentInfo');

    const paymentInstructions = {
        cod: `
            <strong>COD (Bayar di Tempat)</strong>
            <p class="mb-0 mt-1">
                Silakan siapkan pembayaran ketika pesanan diterima.
            </p>
        `,

        transfer_bca: `
            <strong>Transfer Bank BCA</strong>
            <p class="mb-0 mt-1">
                Silakan lakukan transfer melalui BCA.
                Informasi rekening akan diberikan oleh penjual.
                Fitur konfirmasi transfer masih berupa simulasi.
            </p>
        `,

        transfer_bri: `
            <strong>Transfer Bank BRI</strong>
            <p class="mb-0 mt-1">
                Silakan lakukan transfer melalui BRI.
                Informasi rekening akan diberikan oleh penjual.
                Fitur konfirmasi transfer masih berupa simulasi.
            </p>
        `,

        transfer_mandiri: `
            <strong>Transfer Bank Mandiri</strong>
            <p class="mb-0 mt-1">
                Silakan lakukan transfer melalui Mandiri.
                Informasi rekening akan diberikan oleh penjual.
                Fitur konfirmasi transfer masih berupa simulasi.
            </p>
        `,

        qris: `
    <div class="text-center">
        <h5 class="fw-bold mb-2">
            <i class="bi bi-qr-code me-2"></i>
            Pembayaran QRIS
        </h5>

        <p class="small text-muted">
            Silakan scan QR Code berikut.
        </p>

        <div class="bg-white border rounded p-3 d-inline-block">
            <img src="qris.php"
                 alt="QRIS Simulasi"
                 class="img-fluid"
                 style="width:230px; max-width:100%;">

            <div class="mt-2">
                <span class="badge bg-warning text-dark">
                    QRIS DEMO
                </span>
            </div>
        </div>

        <p class="small text-danger mt-3 mb-0">
            QR Code ini hanya untuk demonstrasi dan
            tidak dapat digunakan untuk pembayaran asli.
        </p>
    </div>
        `,

        dana: `
            <strong>Pembayaran DANA</strong>
            <p class="mb-0 mt-1">
                Pembayaran menggunakan dompet digital DANA.
                Transaksi masih berupa simulasi.
            </p>
        `,

        ovo: `
            <strong>Pembayaran OVO</strong>
            <p class="mb-0 mt-1">
                Pembayaran menggunakan dompet digital OVO.
                Transaksi masih berupa simulasi.
            </p>
        `,

        gopay: `
            <strong>Pembayaran GoPay</strong>
            <p class="mb-0 mt-1">
                Pembayaran menggunakan GoPay.
                Transaksi masih berupa simulasi.
            </p>
        `
    };

    function updatePaymentInfo() {

        const selected = document.querySelector(
            'input[name="payment_method"]:checked'
        );

        if (selected) {
            paymentInfo.innerHTML =
                paymentInstructions[selected.value] ||
                'Pilih metode pembayaran.';
        }
    }

    document.querySelectorAll(
        'input[name="payment_method"]'
    ).forEach(function (radio) {

        radio.addEventListener('change', updatePaymentInfo);

    });

    updatePaymentInfo();


    // ==================================
    // PERHITUNGAN ONGKIR OTOMATIS
    // ==================================

    const shippingRadios = document.querySelectorAll(
        'input[name="shipping_method"]'
    );

    const subtotal = <?= json_encode((float)$subtotal) ?>;
    const discount = <?= json_encode((float)$discount) ?>;

    // Enter di kolom voucher = klaim voucher, bukan membuat pesanan
    const voucherInput = document.getElementById('voucherCode');
    if (voucherInput) {
        voucherInput.addEventListener('keydown', function (ev) {
            if (ev.key === 'Enter') {
                ev.preventDefault();
                document.getElementById('claimBtn').click();
            }
        });
    }

    const shippingCosts = {
        regular: 10000,
        express: 20000,
        pickup: 0
    };

    const shippingDisplay =
        document.getElementById('shippingDisplay');

    const totalDisplay =
        document.getElementById('totalDisplay');

    function formatRupiah(number) {

        return 'Rp' +
            new Intl.NumberFormat('id-ID').format(number);

    }

    function updateShippingTotal() {

        const selected = document.querySelector(
            'input[name="shipping_method"]:checked'
        );

        if (!selected) return;

        const cost = shippingCosts[selected.value] ?? 0;

        shippingDisplay.textContent = formatRupiah(cost);

        totalDisplay.textContent =
            formatRupiah(subtotal + cost - discount);
    }

    shippingRadios.forEach(function (radio) {

        radio.addEventListener('change', updateShippingTotal);

    });

    updateShippingTotal();

});
</script>

<?php include 'footer.php'; ?>