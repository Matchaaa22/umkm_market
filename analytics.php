
<?php
require_once 'functions.php';
require_role('seller');

$st = $pdo->prepare(
    "SELECT id FROM stores WHERE user_id = ?"
);
$st->execute([current_user()['id']]);
$store = $st->fetch();

if (!$store) exit('Toko tidak ditemukan.');

$store_id = $store['id'];

$sql = "SELECT
    COALESCE(SUM(impressions),0) AS impressions,
    COALESCE(SUM(clicks),0) AS clicks,
    COALESCE(SUM(conversions),0) AS conversions,
    COALESCE(SUM(ad_spend),0) AS ad_spend,
    COALESCE(SUM(revenue),0) AS revenue,
    COALESCE(SUM(profit_amount),0) AS profit
    FROM marketing_campaigns
    WHERE store_id = ?";

$stmt = $pdo->prepare($sql);
$stmt->execute([$store_id]);
$data = $stmt->fetch();

$impressions = (int)$data['impressions'];
$clicks = (int)$data['clicks'];
$conversions = (int)$data['conversions'];
$ad_spend = (float)$data['ad_spend'];
$revenue = (float)$data['revenue'];
$profit = (float)$data['profit'];

$ctr = $impressions > 0
    ? ($clicks / $impressions) * 100 : 0;

$cr = $clicks > 0
    ? ($conversions / $clicks) * 100 : 0;

$cpa = $conversions > 0
    ? $ad_spend / $conversions : 0;

$roas = $ad_spend > 0
    ? $revenue / $ad_spend : 0;

$roi = $ad_spend > 0
    ? (($profit - $ad_spend) / $ad_spend) * 100 : 0;

$campaigns = $pdo->prepare(
    "SELECT * FROM marketing_campaigns
     WHERE store_id = ?
     ORDER BY created_at DESC"
);
$campaigns->execute([$store_id]);

$page_title = 'Analitik Pemasaran';
include 'header.php';
?>

<h2>Dashboard Analitik Pemasaran</h2>
<p class="text-muted">
    Pantau efektivitas strategi pemasaran toko kamu.
</p>

<div class="row g-3 mb-4">

<?php
$metrics = [
    ['Total Tayangan', number_format($impressions)],
    ['Total Klik', number_format($clicks)],
    ['Konversi', number_format($conversions)],
    ['Biaya Iklan', rupiah($ad_spend)],
    ['CTR', number_format($ctr,2).'%'],
    ['Conversion Rate', number_format($cr,2).'%'],
    ['CPA', rupiah($cpa)],
    ['ROAS', number_format($roas,2).'x'],
    ['ROI', number_format($roi,2).'%']
];

foreach ($metrics as $m):
?>

<div class="col-6 col-md-4 col-lg-3">
    <div class="card card-body shadow-sm h-100">
        <div class="text-muted small">
            <?= e($m[0]) ?>
        </div>
        <div class="fs-4 fw-bold">
            <?= e($m[1]) ?>
        </div>
    </div>
</div>

<?php endforeach; ?>
</div>

<div class="card card-body shadow-sm mb-4">
    <h5>Grafik Performa Kampanye</h5>
    <canvas id="campaignChart"></canvas>
</div>

<div class="card card-body shadow-sm">
    <h5>Riwayat Kampanye</h5>
    <div class="table-responsive">
    <table class="table table-striped">
        <thead>
            <tr>
                <th>Kampanye</th>
                <th>Channel</th>
                <th>Tayangan</th>
                <th>Klik</th>
                <th>Konversi</th>
                <th>Pendapatan</th>
            </tr>
        </thead>
        <tbody>
        <?php foreach ($campaigns as $c): ?>
            <tr>
                <td><?= e($c['campaign_name']) ?></td>
                <td><?= e($c['channel']) ?></td>
                <td><?= number_format($c['impressions']) ?></td>
                <td><?= number_format($c['clicks']) ?></td>
                <td><?= number_format($c['conversions']) ?></td>
                <td><?= rupiah($c['revenue']) ?></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/chart.js"></script>
<script>
const labels = <?= json_encode(
    array_column($campaigns->fetchAll(), 'campaign_name')
) ?>;
</script>

<?php
// Ambil ulang data untuk grafik.
$campaigns->execute([$store_id]);
$chartData = $campaigns->fetchAll();
?>

<script>
const campaignLabels = <?= json_encode(
    array_column($chartData, 'campaign_name')
) ?>;

const campaignRevenue = <?= json_encode(
    array_map('floatval', array_column($chartData, 'revenue'))
) ?>;

new Chart(document.getElementById('campaignChart'), {
    type: 'bar',
    data: {
        labels: campaignLabels,
        datasets: [{
            label: 'Pendapatan Kampanye (Rp)',
            data: campaignRevenue
        }]
    },
    options: {
        responsive: true,
        scales: {
            y: { beginAtZero: true }
        }
    }
});
</script>

<?php include 'footer.php'; ?>
