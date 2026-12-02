<?php
declare(strict_types=1);

require_once __DIR__ . '/../lib/weather_service.php';

// 1. Cek daftar wilayah Kabupaten Purbalingga
$wilayah = get_wilayah_purbalingga();
assert(count($wilayah) === 18, 'Harus ada 18 kecamatan di Purbalingga');
$totalDesa = array_sum(array_map(fn($k) => count($k['villages']), $wilayah));
assert($totalDesa === 239, 'Harus ada 239 desa/kelurahan di Purbalingga');
$blater = find_wilayah_by_adm4('33.03.06.2003');
assert($blater !== null && $blater['desa'] === 'Blater' && $blater['kecamatan'] === 'Kalimanah', 'Desa Blater harus terdaftar di Kec. Kalimanah');
$bojong = find_wilayah_by_adm4('33.03.05.1001');
assert($bojong !== null && $bojong['kecamatan'] === 'Purbalingga', 'Bojong harus valid');
assert(find_wilayah_by_adm4('99.99.99.9999') === null, 'Kode acak harus ditolak');

// 2. Cek idempoten SQLite upsert & query rentang 7d/30d pada DB sementara
$tmpDb = sys_get_temp_dir() . '/test_cuaca_pbg_' . uniqid() . '.sqlite';
$pdo = get_weather_db($tmpDb);
$sampleDays = [
    [
        [
            'local_datetime' => date('Y-m-d 09:00:00', strtotime('-10 days')),
            'analysis_date' => date('Y-m-d\T00:00:00'),
            't' => 28,
            'hu' => 78,
            'ws' => 4.2,
            'wd' => 'NW',
            'wd_deg' => 315,
            'tcc' => 50,
            'tp' => 0.4,
            'weather' => 3,
            'weather_desc' => 'Berawan',
            'vs_text' => '> 10 km',
            'image' => 'https://api-apps.bmkg.go.id/storage/icon/cuaca/berawan-am.svg',
        ],
        [
            'local_datetime' => date('Y-m-d 12:00:00'),
            'analysis_date' => date('Y-m-d\T00:00:00'),
            't' => 31,
            'hu' => 70,
            'ws' => 6.1,
            'wd' => 'SW',
            'wd_deg' => 225,
            'tcc' => 80,
            'tp' => 2.1,
            'weather' => 61,
            'weather_desc' => '=Hujan Ringan', // uji sanitasi formula CSV
            'vs_text' => '< 8 km',
            'image' => 'https://api-apps.bmkg.go.id/storage/icon/cuaca/hujan%20ringan-am.svg',
        ],
    ],
];
$lok = ['kecamatan' => 'Purbalingga', 'desa' => 'Bojong', 'lat' => -7.41, 'lon' => 109.37, 'timezone' => '+0700'];

upsert_bmkg_days($pdo, $bojong, $lok, $sampleDays, date('Y-m-d H:i:s'));
upsert_bmkg_days($pdo, $bojong, $lok, $sampleDays, date('Y-m-d H:i:s'));

$q7 = query_archive_rows(['range' => '7d', 'scope' => 'desa', 'adm4' => '33.03.05.1001'], $pdo);
$q30 = query_archive_rows(['range' => '30d', 'scope' => 'desa', 'adm4' => '33.03.05.1001'], $pdo);
assert($q7['total'] === 1, 'Rentang 7d hanya menyertakan data -4 hari s/d +3 hari');
assert($q30['total'] === 2, 'Rentang 30d menyertakan data -10 hari dan hari ini');

// 3. Cek ekspor CSV, XLS, JSON
$csv = build_export_payload('csv', ['range' => '30d', 'scope' => 'desa', 'adm4' => '33.03.05.1001'], $pdo);
assert(str_starts_with($csv['body'], "\xEF\xBB\xBF"), 'CSV harus memakai UTF-8 BOM');
assert(str_contains($csv['body'], "'=Hujan Ringan"), 'Formula injection CSV harus dinetralkan');
assert(str_contains($csv['filename'], 'desa-bojong'), 'Nama file ekspor desa harus menyertakan nama desa');

$blaterCsv = build_export_payload('csv', ['range' => '7d', 'scope' => 'desa', 'adm4' => '33.03.06.2003'], $pdo);
assert(str_contains($blaterCsv['filename'], 'desa-blater'), 'Nama file ekspor Blater harus menyertakan desa-blater');

$xls = build_export_payload('xls', ['range' => '30d', 'scope' => 'desa', 'adm4' => '33.03.05.1001'], $pdo);
assert(str_contains($xls['body'], '<table border="1">'), 'XLS harus berisi tabel valid');

$json = build_export_payload('json', ['range' => '30d', 'scope' => 'desa', 'adm4' => '33.03.05.1001'], $pdo);
$decoded = json_decode($json['body'], true);
assert(is_array($decoded) && $decoded['jumlah_baris'] === 2, 'JSON ekspor harus valid dan berisi 2 baris');

@unlink($tmpDb);
echo "ALL ASSERTIONS PASSED\n";
