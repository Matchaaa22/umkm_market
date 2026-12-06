<?php
// QRIS SIMULASI - BUKAN KODE PEMBAYARAN ASLI
header('Content-Type: image/svg+xml');
?>
<svg xmlns="http://www.w3.org/2000/svg" width="320" height="380" viewBox="0 0 320 380">
    <rect width="320" height="380" rx="15" fill="white"/>

    <text x="160" y="30" text-anchor="middle"
          font-size="20" font-weight="bold" fill="#222">
        QRIS
    </text>

    <rect x="35" y="45" width="250" height="250"
          fill="white" stroke="#ddd" stroke-width="2"/>

    <g fill="#111">
        <?php
        // Pola kotak dekoratif, bukan QR yang dapat dipindai
        mt_srand(123);
        for ($y = 0; $y < 25; $y++) {
            for ($x = 0; $x < 25; $x++) {
                $finder = (
                    ($x < 8 && $y < 8) ||
                    ($x >= 17 && $y < 8) ||
                    ($x < 8 && $y >= 17)
                );

                if (!$finder && mt_rand(0, 100) > 48) {
                    echo '<rect x="' . (45 + $x * 9) .
                         '" y="' . (55 + $y * 9) .
                         '" width="7" height="7"/>';
                }
            }
        }
        ?>
    </g>

    <?php
    // Tiga pola kotak sudut dekoratif
    foreach ([[45,55],[216,55],[45,226]] as $pos) {
        echo '<rect x="'.$pos[0].'" y="'.$pos[1].'"
              width="63" height="63" fill="black"/>';
        echo '<rect x="'.($pos[0]+9).'" y="'.($pos[1]+9).'"
              width="45" height="45" fill="white"/>';
        echo '<rect x="'.($pos[0]+18).'" y="'.($pos[1]+18).'"
              width="27" height="27" fill="black"/>';
    }
    ?>

    <text x="160" y="325" text-anchor="middle"
          font-size="15" font-weight="bold" fill="#dc3545">
        QRIS SIMULASI
    </text>

    <text x="160" y="350" text-anchor="middle"
          font-size="11" fill="#666">
        Tidak berlaku untuk pembayaran
    </text>
</svg>
