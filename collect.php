<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("Script ini hanya dijalankan melalui CLI / Task Scheduler / Cron.\n");
}

require_once __DIR__ . '/lib/weather_service.php';

$opts = getopt('', ['scope::', 'adm3::', 'adm4::', 'export::', 'format::']);
$scope = is_string($opts['scope'] ?? null) ? $opts['scope'] : 'kecamatan';
$adm3 = is_string($opts['adm3'] ?? null) ? $opts['adm3'] : null;
$adm4 = is_string($opts['adm4'] ?? null) ? $opts['adm4'] : null;
$exportArg = is_string($opts['export'] ?? null) ? $opts['export'] : '';
$format = is_string($opts['format'] ?? null) ? strtolower($opts['format']) : 'csv';

if (!in_array($format, ['csv', 'xls', 'json'], true)) {
    $format = 'csv';
}

$targetCode = null;
if ($adm4 !== null) {
    $scope = 'single';
    $targetCode = $adm4;
} elseif ($adm3 !== null) {
    $scope = 'kecamatan_desa';
    $targetCode = $adm3;
}

echo '[' . date('Y-m-d H:i:s') . "] Mulai pengumpulan data BMKG Kabupaten Purbalingga (scope={$scope})...\n";
$result = collect_purbalingga($scope, $targetCode, 'cli');
echo "Selesai: {$result['success_adm4']}/{$result['total_adm4']} wilayah, {$result['total_rows']} baris diperbarui.\n";

if (!empty($result['errors'])) {
    foreach (array_slice($result['errors'], 0, 5) as $err) {
        fwrite(STDERR, "  ! {$err}\n");
    }
}

if ($exportArg !== '') {
    if (!is_dir(EXPORT_DIR)) {
        mkdir(EXPORT_DIR, 0775, true);
    }
    if ($exportArg === 'both') {
        $ranges = ['7d', '30d'];
    } elseif ($exportArg === 'past_both') {
        $ranges = ['past_7d', 'past_30d'];
    } else {
        $ranges = array_filter(array_map('trim', explode(',', $exportArg)));
    }
    $exportScope = $adm4 !== null ? 'desa' : ($adm3 !== null ? 'kecamatan' : 'kabupaten');
    foreach ($ranges as $r) {
        if (!in_array($r, ['3d', '7d', '30d', 'past_3d', 'past_7d', 'past_30d'], true)) {
            continue;
        }
        $payload = build_export_payload($format, [
            'range' => $r,
            'scope' => $exportScope,
            'adm3' => $adm3,
            'adm4' => $adm4,
        ]);
        $outPath = EXPORT_DIR . '/' . $payload['filename'];
        file_put_contents($outPath, $payload['body']);
        echo "Ekspor berkala disimpan: {$outPath} ({$payload['total']} baris)\n";
    }
}
