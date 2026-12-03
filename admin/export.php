<?php
// Manual extra: download the item-report / claim history as a CSV file (opens in Excel).
require_once dirname(__DIR__) . '/config/config.php';
require_once dirname(__DIR__) . '/app/helpers/auth.php';

requireRole('admin');

$type = (string) ($_GET['type'] ?? 'items');
if (!in_array($type, ['items', 'claims'], true)) {
    http_response_code(400);
    exit('Unknown export.');
}

$validDate = static fn(string $d): bool => preg_match('/\A\d{4}-\d{2}-\d{2}\z/', $d) === 1 && strtotime($d) !== false;
$from = (string) ($_GET['from'] ?? '');
$to = (string) ($_GET['to'] ?? '');
$where = [];
$params = [];
if ($from !== '' && $validDate($from)) {
    $where[] = 'x.created_at >= :from';
    $params['from'] = $from . ' 00:00:00';
}
if ($to !== '' && $validDate($to)) {
    $where[] = 'x.created_at < (CAST(:to AS date) + 1)';
    $params['to'] = $to;
}
$cond = $where ? 'WHERE ' . implode(' AND ', $where) : '';

if ($type === 'items') {
    $sql = "SELECT x.kode_laporan, x.nama_barang, c.name_category, x.status_barang, x.tanggal_ditemukan,
                   x.detail_lokasi, l.tempat_ditemukan, x.ciri_umum, x.ciri_khusus, u.name_user, x.created_at
            FROM public.item x
            LEFT JOIN public.category c ON c.id_category = x.id_kategori
            LEFT JOIN public.location l ON l.id_location = x.locationid_location
            LEFT JOIN public.\"User\" u ON u.id_user = x.id_user_pelapor
            $cond ORDER BY x.created_at DESC";
    $head = ['Report code', 'Item', 'Category', 'Status', 'Date found', 'Location detail', 'Place', 'General features', 'Special features', 'Reported by', 'Created at'];
} else {
    $sql = "SELECT x.kode_klaim, x.id_item, i.nama_barang, u.name_user, x.status_klaim, x.lokasi_kehilangan,
                   x.terakhir_di_lihat, x.ciri_khusus_claim, x.catatan_admin, x.lokasi_pengambilan, x.created_at, x.updated_at
            FROM public.claim x
            LEFT JOIN public.item i ON i.id_item = x.id_item
            LEFT JOIN public.\"User\" u ON u.id_user = x.id_user_pengaju
            $cond ORDER BY x.created_at DESC";
    $head = ['Claim code', 'Item ID', 'Item', 'Claimant', 'Status', 'Lost at', 'Last seen', 'Claimant features', 'Admin note', 'Pickup location', 'Created at', 'Updated at'];
}

$stmt = $pdo->prepare($sql);
$stmt->execute($params);

// Spreadsheet programs run text that starts with = + - @ as a formula: neutralise it.
$safe = static function ($v): string {
    $v = (string) $v;
    return $v !== '' && strpos("=+-@\t\r", $v[0]) !== false ? "'" . $v : $v;
};

$file = 'findit_' . $type . '_history_' . date('Ymd_His') . '.csv';
while (ob_get_level() > 0) {
    ob_end_clean();
}
header('Content-Type: text/csv; charset=UTF-8');
header('Content-Disposition: attachment; filename="' . $file . '"');
header('Cache-Control: private, no-store');

$out = fopen('php://output', 'w');
fwrite($out, "\xEF\xBB\xBF"); // so Excel reads UTF-8 correctly
fputcsv($out, $head);
while ($row = $stmt->fetch()) {
    $row = Crypto::decryptRow($row);
    fputcsv($out, array_map($safe, array_values($row)));
}
fclose($out);
exit;
