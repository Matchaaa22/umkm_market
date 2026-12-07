<?php
require_once __DIR__ . '/functions.php';

$nav_user = current_user();
?>
<!doctype html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">

    <title><?= e($page_title ?? 'UMKM Market') ?></title>

    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="assets/style.css" rel="stylesheet">
</head>

<body>

<nav class="navbar navbar-expand-lg navbar-dark bg-dark">
    <div class="container">

        <a class="navbar-brand fw-bold" href="index.php">
            UMKM Market
        </a>

        <button class="navbar-toggler"
                type="button"
                data-bs-toggle="collapse"
                data-bs-target="#nav">
            <span class="navbar-toggler-icon"></span>
        </button>

        <div class="collapse navbar-collapse" id="nav">

            <ul class="navbar-nav me-auto">

                <li class="nav-item">
                    <a class="nav-link" href="index.php">
                        Beranda
                    </a>
                </li>

                <li class="nav-item">
                    <a class="nav-link" href="index.php#produk">
                        Produk
                    </a>
                </li>

                <?php if ($nav_user && $nav_user['role'] === 'customer'): ?>

                    <li class="nav-item">
                        <a class="nav-link" href="orders.php">
                            <i class="bi bi-bag-check"></i>
                            Pesanan Saya
                        </a>
                    </li>

                <?php elseif ($nav_user && $nav_user['role'] === 'seller'): ?>

                    <li class="nav-item">
                        <a class="nav-link" href="seller.php">
                            Dashboard Penjual
                        </a>
                    </li>

                    <li class="nav-item">
                        <a class="nav-link" href="orders.php">
                            Pesanan Masuk
                        </a>
                    </li>

                    <li class="nav-item">
                        <a class="nav-link" href="campaign.php">
                            Kampanye
                        </a>
                    </li>

                    <li class="nav-item">
                        <a class="nav-link" href="seller_vouchers.php">
                            Voucher
                        </a>
                    </li>

                    <li class="nav-item">
                        <a class="nav-link" href="analytics.php">
                            Analitik
                        </a>
                    </li>

                <?php elseif ($nav_user && $nav_user['role'] === 'admin'): ?>

                    <li class="nav-item">
                        <a class="nav-link" href="admin.php">
                            Dashboard Admin
                        </a>
                    </li>

                <?php endif; ?>

            </ul>

            <div class="d-flex gap-2 align-items-center">

                <?php if ($nav_user && $nav_user['role'] === 'customer'): ?>

                    <a class="btn btn-outline-light btn-sm"
                       href="cart.php">
                        Keranjang (<?= cart_count() ?>)
                    </a>

                <?php endif; ?>

                <?php if ($nav_user): ?>

                    <a class="text-white small text-decoration-none"
                       href="account.php"
                       title="Akun saya / ganti password">
                        <?= e($nav_user['name']) ?>
                    </a>

                    <a class="btn btn-warning btn-sm"
                       href="logout.php">
                        Keluar
                    </a>

                <?php else: ?>

                    <a class="btn btn-outline-light btn-sm"
                       href="login.php">
                        Masuk
                    </a>

                    <a class="btn btn-warning btn-sm"
                       href="register.php">
                        Daftar
                    </a>

                <?php endif; ?>

            </div>

        </div>
    </div>
</nav>

<main class="container py-4">

    <?php show_flash(); ?>