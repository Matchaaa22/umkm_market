
<?php
require_once 'functions.php';
require_role('seller');

$st = $pdo->prepare(
    "SELECT id FROM stores WHERE user_id = ?"
);
$st->execute([current_user()['id']]);
$store = $st->fetch();

if (!$store) exit('Toko tidak ditemukan.');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();

    $name = trim($_POST['campaign_name']);
    $channel = trim($_POST['channel']);

    $impressions = max(0, (int)$_POST['impressions']);
    $clicks = max(0, (int)$_POST['clicks']);
    $conversions = max(0, (int)$_POST['conversions']);

    $spend = max(0, (float)$_POST['ad_spend']);
    $revenue = max(0, (float)$_POST['revenue']);
    $profit = max(0, (float)$_POST['profit_amount']);

    if (
        $name === '' ||
        $clicks > $impressions ||
        $conversions > $clicks
    ) {
        flash('Data kampanye tidak valid.', 'danger');
        redirect('campaign.php');
    }

    $sql = "INSERT INTO marketing_campaigns
    (store_id, campaign_name, channel,
    start_date, end_date, impressions,
    clicks, conversions, ad_spend,
    revenue, profit_amount)
    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)";

    $stmt = $pdo->prepare($sql);

    $stmt->execute([
        $store['id'],
        $name,
        $channel,
        $_POST['start_date'] ?: null,
        $_POST['end_date'] ?: null,
        $impressions,
        $clicks,
        $conversions,
        $spend,
        $revenue,
        $profit
    ]);

    flash('Kampanye berhasil disimpan.');
    redirect('campaign.php');
}

$page_title = 'Kelola Kampanye';
include 'header.php';
?>

<h2>Kelola Kampanye Digital</h2>

<div class="card card-body shadow-sm mb-4">
<form method="POST">
<input type="hidden" name="csrf"
value="<?= e(csrf_token()) ?>">

<div class="mb-3">
<label>Nama Kampanye</label>
<input name="campaign_name"
class="form-control" required>
</div>

<div class="mb-3">
<label>Saluran Pemasaran</label>
<select name="channel" class="form-select">
<option>SEO</option>
<option>SEM / Google Ads</option>
<option>Instagram</option>
<option>TikTok</option>
<option>Facebook</option>
<option>Email Marketing</option>
<option>Influencer Marketing</option>
<option>Marketplace</option>
</select>
</div>

<div class="row">
<div class="col-md-6 mb-3">
<label>Tanggal Mulai</label>
<input type="date" name="start_date"
class="form-control">
</div>

<div class="col-md-6 mb-3">
<label>Tanggal Selesai</label>
<input type="date" name="end_date"
class="form-control">
</div>
</div>

<div class="mb-3">
<label>Jumlah Tayangan</label>
<input type="number" name="impressions"
class="form-control" min="0" required>
</div>

<div class="mb-3">
<label>Jumlah Klik</label>
<input type="number" name="clicks"
class="form-control" min="0" required>
</div>

<div class="mb-3">
<label>Jumlah Konversi</label>
<input type="number" name="conversions"
class="form-control" min="0" required>
</div>

<div class="mb-3">
<label>Biaya Iklan (Rp)</label>
<input type="number" name="ad_spend"
class="form-control" min="0" step="0.01"
required>
</div>

<div class="mb-3">
<label>Pendapatan (Rp)</label>
<input type="number" name="revenue"
class="form-control" min="0" step="0.01"
required>
</div>

<div class="mb-3">
<label>Keuntungan (Rp)</label>
<input type="number" name="profit_amount"
class="form-control" min="0" step="0.01"
required>
</div>

<button class="btn btn-primary">
Simpan Kampanye
</button>

<a href="analytics.php"
class="btn btn-outline-secondary">
Lihat Analitik
</a>

</form>
</div>

<?php include 'footer.php'; ?>
