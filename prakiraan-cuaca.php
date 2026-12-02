<?php
declare(strict_types=1);

require_once __DIR__ . '/lib/weather_service.php';

$action = (string) ($_GET['action'] ?? '');

// Endpoint JSON: Sinkronisasi BMKG ke SQLite (patuh kuota 60 req/menit BMKG)
if ($action === 'sync') {
    header('Content-Type: application/json; charset=utf-8');
    set_time_limit(90);
    $scope = (string) ($_GET['scope'] ?? 'kecamatan_desa');
    $adm3 = isset($_GET['adm3']) ? (string) $_GET['adm3'] : null;
    $adm4 = isset($_GET['adm4']) ? (string) $_GET['adm4'] : null;
    if (!in_array($scope, ['single', 'kecamatan', 'kecamatan_desa'], true)) {
        $scope = 'kecamatan_desa';
    }
    $target = $scope === 'kecamatan_desa' ? $adm3 : $adm4;
    try {
        $res = collect_purbalingga($scope, $target, 'web');
        echo json_encode($res, JSON_UNESCAPED_UNICODE);
    } catch (Throwable $e) {
        http_response_code(500);
        echo json_encode(['ok' => false, 'error' => $e->getMessage()], JSON_UNESCAPED_UNICODE);
    }
    exit;
}

// Endpoint JSON: Pratinjau Arsip 7/30 Hari
if ($action === 'preview') {
    header('Content-Type: application/json; charset=utf-8');
    try {
        $data = query_archive_rows([
            'range' => (string) ($_GET['range'] ?? '7d'),
            'scope' => (string) ($_GET['scope'] ?? 'kabupaten'),
            'adm3' => (string) ($_GET['adm3'] ?? ''),
            'adm4' => (string) ($_GET['adm4'] ?? ''),
            'start' => (string) ($_GET['start'] ?? ''),
            'end' => (string) ($_GET['end'] ?? ''),
        ], null, 40);
        echo json_encode(['ok' => true] + $data, JSON_UNESCAPED_UNICODE);
    } catch (Throwable $e) {
        http_response_code(500);
        echo json_encode(['ok' => false, 'error' => $e->getMessage()], JSON_UNESCAPED_UNICODE);
    }
    exit;
}

// Endpoint Download: Ekspor CSV, Excel (.xls), atau JSON
if ($action === 'export') {
    $format = strtolower((string) ($_GET['format'] ?? 'csv'));
    if (!in_array($format, ['csv', 'xls', 'json'], true)) {
        $format = 'csv';
    }
    $payload = build_export_payload($format, [
        'range' => (string) ($_GET['range'] ?? '7d'),
        'scope' => (string) ($_GET['scope'] ?? 'kabupaten'),
        'adm3' => (string) ($_GET['adm3'] ?? ''),
        'adm4' => (string) ($_GET['adm4'] ?? ''),
        'start' => (string) ($_GET['start'] ?? ''),
        'end' => (string) ($_GET['end'] ?? ''),
    ]);

    header('Content-Type: ' . $payload['content_type']);
    header('Content-Disposition: attachment; filename="' . $payload['filename'] . '"');
    header('X-Content-Type-Options: nosniff');
    echo $payload['body'];
    exit;
}

// Endpoint Download: Berkas .bat siap pakai untuk Windows Task Scheduler
if ($action === 'download-bat') {
    $phpExe = PHP_BINARY ?: 'php';
    $collectPath = realpath(__DIR__ . '/collect.php') ?: (__DIR__ . '\\collect.php');
    $targetAdm4 = isset($_GET['adm4']) ? (string) $_GET['adm4'] : '';
    $targetWil = $targetAdm4 !== '' ? find_wilayah_by_adm4($targetAdm4) : null;

    if ($targetWil !== null) {
        $slug = strtolower((string) preg_replace('/[^a-z0-9]+/i', '-', $targetWil['desa']));
        $fileName = 'sinkron-ekspor-desa-' . trim($slug, '-') . '.bat';
        $bat = "@echo off\r\n"
            . "REM Sinkronisasi data BMKG Desa {$targetWil['desa']} (Kec. {$targetWil['kecamatan']}) & ekspor 7 hari / 30 hari\r\n"
            . "\"{$phpExe}\" \"{$collectPath}\" --adm4={$targetWil['adm4']} --export=both --format=csv\r\n";
    } else {
        $fileName = 'sinkron-ekspor-purbalingga-239desa.bat';
        $bat = "@echo off\r\n"
            . "REM Sinkronisasi data BMKG seluruh 239 desa Kabupaten Purbalingga & ekspor 7 hari / 30 hari\r\n"
            . "\"{$phpExe}\" \"{$collectPath}\" --scope=all --export=both --format=csv\r\n";
    }

    header('Content-Type: application/octet-stream');
    header('Content-Disposition: attachment; filename="' . $fileName . '"');
    echo $bat;
    exit;
}

// Muat wilayah & pilihan pengguna
$wilayahList = get_wilayah_purbalingga();
$requestedAdm4 = isset($_GET['adm4']) ? (string) $_GET['adm4'] : '';
$requestedAdm3 = isset($_GET['adm3']) ? (string) $_GET['adm3'] : '';

$selectedWilayah = $requestedAdm4 !== '' ? find_wilayah_by_adm4($requestedAdm4) : null;
if ($selectedWilayah === null && $requestedAdm3 !== '') {
    $fallbackAdm4 = find_first_adm4_in_kecamatan($requestedAdm3);
    if ($fallbackAdm4 !== null) {
        $selectedWilayah = find_wilayah_by_adm4($fallbackAdm4);
    }
}
if ($selectedWilayah === null) {
    $selectedWilayah = find_wilayah_by_adm4(DEFAULT_ADM4) ?? [
        'adm3' => $wilayahList[0]['code'],
        'kecamatan' => $wilayahList[0]['name'],
        'adm4' => $wilayahList[0]['villages'][0]['code'],
        'desa' => $wilayahList[0]['villages'][0]['name'],
    ];
}

// Jika kecamatan diganti di form tanpa ganti desa yang cocok, sesuaikan ke desa pertama kecamatan tsb
if ($requestedAdm3 !== '' && $selectedWilayah['adm3'] !== $requestedAdm3) {
    $firstAdm4 = find_first_adm4_in_kecamatan($requestedAdm3);
    if ($firstAdm4 !== null) {
        $selectedWilayah = find_wilayah_by_adm4($firstAdm4) ?? $selectedWilayah;
    }
}

$selectedAdm3 = $selectedWilayah['adm3'];
$selectedAdm4 = $selectedWilayah['adm4'];

$currentKecVillages = [];
foreach ($wilayahList as $kec) {
    if ($kec['code'] === $selectedAdm3) {
        $currentKecVillages = $kec['villages'];
        break;
    }
}

// Ambil prakiraan live dari BMKG & simpan ke SQLite; fallback ke cache SQLite jika offline
$forecastResult = fetch_and_store_bmkg($selectedAdm4);
$isCachedFallback = false;
$forecastError = null;
$lokasi = null;
$days = [];
$fetchedAt = null;

if ($forecastResult['ok']) {
    $lokasi = $forecastResult['lokasi'];
    $days = $forecastResult['days'];
    $fetchedAt = $forecastResult['fetched_at'];
} else {
    $cached = load_cached_forecast($selectedAdm4);
    if ($cached !== null) {
        $isCachedFallback = true;
        $forecastError = $forecastResult['error'] ?? 'Koneksi BMKG gagal.';
        $lokasi = $cached['lokasi'];
        $days = $cached['days'];
        $fetchedAt = $cached['fetched_at'];
    } else {
        $forecastError = $forecastResult['error'] ?? 'Data BMKG tidak dapat diambil saat ini.';
    }
}

// Tentukan slot fokus (jam terdekat saat ini)
$focalSlot = null;
$nowTs = time();
$closestDiff = PHP_INT_MAX;
foreach ($days as $dayList) {
    if (!is_array($dayList)) {
        continue;
    }
    foreach ($dayList as $slot) {
        if (!is_array($slot) || empty($slot['local_datetime'])) {
            continue;
        }
        $slotTs = strtotime((string) $slot['local_datetime']);
        if ($slotTs === false) {
            continue;
        }
        $diff = abs($slotTs - $nowTs);
        if ($diff < $closestDiff) {
            $closestDiff = $diff;
            $focalSlot = $slot;
        }
    }
}

$initialScope = isset($_GET['adm4']) ? 'desa' : 'kabupaten';
$archiveSummary = get_archive_summary();
$initialPreview = query_archive_rows([
    'range' => '7d',
    'scope' => $initialScope,
    'adm3' => $selectedAdm3,
    'adm4' => $selectedAdm4,
], null, 40);

$phpCmd = PHP_BINARY ?: 'php';
$collectScriptPath = realpath(__DIR__ . '/collect.php') ?: (__DIR__ . '/collect.php');
$cronCmd = '0 */6 * * * ' . $phpCmd . ' ' . $collectScriptPath . ' --scope=all --export=both --format=csv';
$winCmd = '"' . $phpCmd . '" "' . $collectScriptPath . '" --scope=all --export=both --format=csv';

function h($value): string
{
    return htmlspecialchars((string) ($value ?? ''), ENT_QUOTES, 'UTF-8');
}

function format_indo_date(string $dateStr): string
{
    $ts = strtotime($dateStr);
    if ($ts === false) {
        return $dateStr;
    }
    $hari = ['Minggu', 'Senin', 'Selasa', 'Rabu', 'Kamis', 'Jumat', 'Sabtu'];
    $bulan = [1 => 'Januari', 'Februari', 'Maret', 'April', 'Mei', 'Juni', 'Juli', 'Agustus', 'September', 'Oktober', 'November', 'Desember'];
    $h = $hari[(int) date('w', $ts)];
    $b = $bulan[(int) date('n', $ts)];
    return $h . ', ' . date('j', $ts) . ' ' . $b . ' ' . date('Y', $ts);
}

header('Content-Type: text/html; charset=utf-8');
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Prakiraan Cuaca &amp; Arsip Berkala Kabupaten Purbalingga (BMKG)</title>
    <link rel="stylesheet" href="assets/style.css">
    <script src="assets/app.js" defer></script>
</head>
<body>
    <a class="skip-link" href="#main-content">Langsung ke isi utama</a>

    <header class="site-header">
        <div class="container header-inner">
            <div class="brand-block">
                <span class="brand-kicker">Kabupaten Purbalingga (Kode Wilayah 33.03)</span>
                <h1 class="brand-title">Prakiraan Cuaca &amp; Arsip Data Berkala BMKG</h1>
            </div>
            <nav class="site-nav" aria-label="Navigasi utama">
                <a href="#prakiraan-harian">Prakiraan 3 Hari</a>
                <a href="#arsip-ekspor">Ekspor 7 &amp; 30 Hari</a>
                <a href="#jadwal-berkala">Jadwal Berkala</a>
            </nav>
        </div>
    </header>

    <main id="main-content" class="container main-content">
        <section id="prakiraan-harian" class="page-section" aria-labelledby="heading-prakiraan">
            <div class="section-head">
                <h2 id="heading-prakiraan">Prakiraan Cuaca Wilayah Purbalingga</h2>
                <span class="section-meta">Sumber langsung: API Terbuka BMKG</span>
            </div>

            <?php if ($isCachedFallback): ?>
                <div class="status-box status-warn" role="status">
                    Koneksi langsung ke BMKG gagal (<?= h($forecastError) ?>). Menampilkan arsip lokal tersimpan terakhir pada <?= h($fetchedAt) ?> WIB.
                </div>
            <?php elseif ($forecastError !== null): ?>
                <div class="status-box status-err" role="alert">
                    <?= h($forecastError) ?> Silakan pilih wilayah lain atau periksa koneksi internet server Anda.
                </div>
            <?php endif; ?>

            <div id="sync-status" class="status-box hidden" aria-live="polite"></div>

            <div class="forecast-grid">
                <div class="panel">
                    <form id="form-wilayah" method="get" action="prakiraan-cuaca.php">
                        <div class="form-grid">
                            <div class="field field-full">
                                <label for="search-desa">Cari Cepat Desa / Kelurahan (mis. Blater)</label>
                                <input type="search" id="search-desa" list="daftar-desa-pbg" placeholder="Ketik nama desa atau kelurahan...">
                                <datalist id="daftar-desa-pbg">
                                    <?php foreach ($wilayahList as $kec): ?>
                                        <?php foreach ($kec['villages'] as $desa): ?>
                                            <option value="<?= h($desa['name'] . ' (Kec. ' . $kec['name'] . ')') ?>"></option>
                                        <?php endforeach; ?>
                                    <?php endforeach; ?>
                                </datalist>
                            </div>
                            <div class="field">
                                <label for="select-kecamatan">Kecamatan (18 wilayah)</label>
                                <select id="select-kecamatan" name="adm3">
                                    <?php foreach ($wilayahList as $kec): ?>
                                        <option value="<?= h($kec['code']) ?>" <?= $kec['code'] === $selectedAdm3 ? 'selected' : '' ?>>
                                            <?= h($kec['name']) ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="field">
                                <label for="select-desa">Desa / Kelurahan (239 wilayah)</label>
                                <select id="select-desa" name="adm4">
                                    <?php foreach ($currentKecVillages as $desa): ?>
                                        <option value="<?= h($desa['code']) ?>" <?= $desa['code'] === $selectedAdm4 ? 'selected' : '' ?>>
                                            <?= h($desa['name']) ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                        </div>
                        <div class="btn-row">
                            <button type="submit" class="btn btn-primary">Tampilkan Prakiraan</button>
                            <button type="button" id="btn-sync-kec-desa" class="btn btn-secondary">Simpan Semua Desa di Kec. Ini</button>
                        </div>
                    </form>

                    <?php if ($lokasi !== null): ?>
                        <dl class="meta-dl">
                            <div>
                                <dt>Desa / Kelurahan</dt>
                                <dd><?= h($lokasi['desa']) ?></dd>
                            </div>
                            <div>
                                <dt>Kecamatan</dt>
                                <dd><?= h($lokasi['kecamatan']) ?></dd>
                            </div>
                            <div>
                                <dt>Koordinat</dt>
                                <dd><?= h($lokasi['lat'] ?? '-') ?>, <?= h($lokasi['lon'] ?? '-') ?></dd>
                            </div>
                            <div>
                                <dt>Pembaruan Arsip</dt>
                                <dd><?= h($fetchedAt ?? '-') ?> WIB</dd>
                            </div>
                        </dl>
                    <?php endif; ?>
                </div>

                <div class="panel panel-focal" aria-label="Ringkasan cuaca terdekat">
                    <?php if ($focalSlot !== null && $lokasi !== null): ?>
                        <?php
                        $focalImg = isset($focalSlot['image']) ? str_replace(' ', '%20', (string) $focalSlot['image']) : '';
                        $focalDesc = (string) ($focalSlot['weather_desc'] ?? 'Tidak tersedia');
                        ?>
                        <div class="focal-top">
                            <h3 class="focal-place"><?= h($lokasi['desa']) ?>, Kec. <?= h($lokasi['kecamatan']) ?></h3>
                            <span class="focal-time">Slot terdekat: <?= h($focalSlot['local_datetime']) ?> WIB</span>
                        </div>
                        <div class="focal-main">
                            <?php if ($focalImg !== '' && filter_var($focalImg, FILTER_VALIDATE_URL)): ?>
                                <img src="<?= h($focalImg) ?>" alt="Ikon cuaca <?= h($focalDesc) ?>" width="56" height="56" fetchpriority="high">
                            <?php endif; ?>
                            <div>
                                <div class="focal-temp"><?= h($focalSlot['t'] ?? '-') ?>°C</div>
                                <div class="focal-desc"><?= h($focalDesc) ?></div>
                            </div>
                        </div>
                        <div class="focal-metrics">
                            <div class="metric-item">
                                <span>Kelembapan</span>
                                <strong><?= h($focalSlot['hu'] ?? '-') ?>%</strong>
                            </div>
                            <div class="metric-item">
                                <span>Curah Hujan</span>
                                <strong><?= h($focalSlot['tp'] ?? '0') ?> mm</strong>
                            </div>
                            <div class="metric-item">
                                <span>Angin</span>
                                <strong><?= h($focalSlot['ws'] ?? '-') ?> km/j (<?= h($focalSlot['wd'] ?? '-') ?>)</strong>
                            </div>
                            <div class="metric-item">
                                <span>Tutupan Awan</span>
                                <strong><?= h($focalSlot['tcc'] ?? '-') ?>%</strong>
                            </div>
                        </div>
                    <?php else: ?>
                        <h3 class="focal-place">Data Prakiraan Belum Tersedia</h3>
                        <p class="help-text">Pilih kecamatan dan desa lain lalu tekan Tampilkan Prakiraan untuk mengunduh data BMKG.</p>
                    <?php endif; ?>
                </div>
            </div>

            <?php if (!empty($days)): ?>
                <?php foreach ($days as $dayIndex => $dayRows): ?>
                    <?php
                    $firstDate = isset($dayRows[0]['local_datetime']) ? substr((string) $dayRows[0]['local_datetime'], 0, 10) : '';
                    $headingText = 'Hari ke-' . ($dayIndex + 1) . ($firstDate !== '' ? ': ' . format_indo_date($firstDate) : '');
                    ?>
                    <article class="day-block">
                        <h3 class="day-title"><?= h($headingText) ?></h3>
                        <div class="table-wrap">
                            <table class="data-table responsive-stack">
                                <thead>
                                    <tr>
                                        <th>Jam (WIB)</th>
                                        <th>Kondisi Cuaca</th>
                                        <th>Suhu</th>
                                        <th>Kelembapan</th>
                                        <th>Hujan</th>
                                        <th>Awan</th>
                                        <th>Angin</th>
                                        <th>Pandang</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($dayRows as $row): ?>
                                        <?php
                                        $jam = isset($row['local_datetime']) ? substr((string) $row['local_datetime'], 11, 5) : '-';
                                        $desc = (string) ($row['weather_desc'] ?? '-');
                                        $img = isset($row['image']) ? str_replace(' ', '%20', (string) $row['image']) : '';
                                        ?>
                                        <tr>
                                            <td data-label="Jam (WIB)"><?= h($jam) ?></td>
                                            <td data-label="Kondisi Cuaca">
                                                <span class="weather-cell">
                                                    <?php if ($img !== '' && filter_var($img, FILTER_VALIDATE_URL)): ?>
                                                        <img src="<?= h($img) ?>" alt="<?= h($desc) ?>" width="24" height="24" loading="lazy">
                                                    <?php endif; ?>
                                                    <span><?= h($desc) ?></span>
                                                </span>
                                            </td>
                                            <td data-label="Suhu"><?= h($row['t'] ?? '-') ?>°C</td>
                                            <td data-label="Kelembapan"><?= h($row['hu'] ?? '-') ?>%</td>
                                            <td data-label="Hujan"><?= h($row['tp'] ?? '0') ?> mm</td>
                                            <td data-label="Awan"><?= h($row['tcc'] ?? '-') ?>%</td>
                                            <td data-label="Angin"><?= h($row['ws'] ?? '-') ?> km/j (<?= h($row['wd'] ?? '-') ?>)</td>
                                            <td data-label="Pandang"><?= h($row['vs_text'] ?? '-') ?></td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    </article>
                <?php endforeach; ?>
            <?php endif; ?>
        </section>

        <section id="arsip-ekspor" class="page-section" aria-labelledby="heading-arsip">
            <div class="section-head">
                <h2 id="heading-arsip">Ekspor &amp; Unduh Data (Rentang Mingguan / Bulanan)</h2>
                <span class="section-meta">Arsip lokal SQLite mengakumulasi riwayat BMKG harian</span>
            </div>

            <div class="archive-strip">
                <div class="stat-cell">
                    <div class="stat-label">Rentang Tanggal Tersimpan</div>
                    <div class="stat-value">
                        <?= $archiveSummary['min_date'] ? h($archiveSummary['min_date'] . ' s/d ' . $archiveSummary['max_date']) : 'Belum ada data' ?>
                    </div>
                </div>
                <div class="stat-cell">
                    <div class="stat-label">Jumlah Hari Terarsip</div>
                    <div class="stat-value"><?= h((string) $archiveSummary['distinct_days']) ?> hari</div>
                </div>
                <div class="stat-cell">
                    <div class="stat-label">Total Baris Prakiraan</div>
                    <div class="stat-value"><?= h((string) $archiveSummary['total_rows']) ?> baris</div>
                </div>
                <div class="stat-cell">
                    <div class="stat-label">Wilayah Tercatat</div>
                    <div class="stat-value"><?= h((string) $archiveSummary['total_villages']) ?> desa/kel.</div>
                </div>
            </div>

            <?php if ($archiveSummary['distinct_days'] < 7): ?>
                <div class="status-box status-info">
                    API publik BMKG hanya merilis prakiraan 3 hari ke depan per pengambilan. Saat ini arsip lokal baru memiliki <strong><?= h((string) $archiveSummary['distinct_days']) ?> hari</strong>. Jalankan sinkronisasi berkala (atau Task Scheduler di bawah) setiap hari agar ekspor <strong>7 hari</strong> dan <strong>30 hari</strong> terisi penuh dengan data nyata.
                </div>
            <?php endif; ?>

            <div class="export-panel">
                <div class="panel">
                    <h3>Filter &amp; Unduh Berkas</h3>
                    <form method="get" action="prakiraan-cuaca.php">
                        <input type="hidden" name="action" value="export">

                        <div class="form-grid">
                            <div class="field field-full">
                                <label for="export-range">Rentang Waktu Data</label>
                                <select id="export-range" name="range">
                                    <optgroup label="Data Hari Sebelumnya (Sudah Lewat, Tanpa Prakiraan ke Depan)">
                                        <option value="past_3d">3 Hari Sebelumnya (H-3 s/d Kemarin)</option>
                                        <option value="past_7d">7 Hari Sebelumnya (H-7 s/d Kemarin)</option>
                                        <option value="past_30d">30 Hari Sebelumnya (H-30 s/d Kemarin)</option>
                                    </optgroup>
                                    <optgroup label="Gabungan Arsip &amp; Prakiraan BMKG">
                                        <option value="7d" selected>7 Hari (4 Hari Lalu s/d +3 Hari)</option>
                                        <option value="30d">30 Hari (27 Hari Lalu s/d +3 Hari)</option>
                                        <option value="3d">3 Hari Prakiraan BMKG ke Depan</option>
                                        <option value="custom">Pilih Tanggal Kustom</option>
                                    </optgroup>
                                </select>
                                <p class="help-text">Pilihan <strong>Hari Sebelumnya</strong> hanya mengekspor catatan waktu yang sudah terlewati (sampai kemarin 23:59 WIB) dari arsip BMKG tersimpan.</p>
                            </div>

                            <div id="custom-date-wrap" class="field field-full hidden">
                                <div class="form-grid">
                                    <div class="field">
                                        <label for="export-start">Tanggal Mulai</label>
                                        <input type="date" id="export-start" name="start" value="<?= h(date('Y-m-d', strtotime('-7 days'))) ?>">
                                    </div>
                                    <div class="field">
                                        <label for="export-end">Tanggal Akhir</label>
                                        <input type="date" id="export-end" name="end" value="<?= h(date('Y-m-d', strtotime('+3 days'))) ?>">
                                    </div>
                                </div>
                            </div>

                            <div class="field">
                                <label for="export-scope">Cakupan Wilayah</label>
                                <select id="export-scope" name="scope">
                                    <option value="kabupaten" <?= $initialScope === 'kabupaten' ? 'selected' : '' ?>>Seluruh Kab. Purbalingga</option>
                                    <option value="kecamatan" <?= $initialScope === 'kecamatan' ? 'selected' : '' ?>>Per Kecamatan</option>
                                    <option value="desa" <?= $initialScope === 'desa' ? 'selected' : '' ?>>Per Desa / Kelurahan</option>
                                </select>
                            </div>

                            <div class="field">
                                <label for="export-format">Format Berkas</label>
                                <select id="export-format" name="format">
                                    <option value="csv">CSV (Excel / Spreadsheet)</option>
                                    <option value="xls">Excel (.xls)</option>
                                    <option value="json">JSON Terstruktur</option>
                                </select>
                            </div>

                            <div id="export-adm3-wrap" class="field field-full hidden">
                                <label for="export-adm3">Pilih Kecamatan untuk Ekspor</label>
                                <select id="export-adm3" name="adm3">
                                    <?php foreach ($wilayahList as $kec): ?>
                                        <option value="<?= h($kec['code']) ?>" <?= $kec['code'] === $selectedAdm3 ? 'selected' : '' ?>>
                                            <?= h($kec['name']) ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </div>

                            <div id="export-adm4-wrap" class="field field-full <?= $initialScope === 'desa' ? '' : 'hidden' ?>">
                                <label for="export-adm4">Pilih Desa / Kelurahan untuk Ekspor</label>
                                <select id="export-adm4" name="adm4">
                                    <?php foreach ($wilayahList as $kec): ?>
                                        <optgroup label="Kec. <?= h($kec['name']) ?>">
                                            <?php foreach ($kec['villages'] as $desa): ?>
                                                <option value="<?= h($desa['code']) ?>" <?= $desa['code'] === $selectedAdm4 ? 'selected' : '' ?>>
                                                    <?= h($desa['name']) ?> (Kec. <?= h($kec['name']) ?>)
                                                </option>
                                            <?php endforeach; ?>
                                        </optgroup>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                        </div>

                        <div class="btn-row">
                            <button type="submit" class="btn btn-accent">Unduh Data Arsip</button>
                            <button type="button" id="btn-preview-archive" class="btn btn-secondary">Muat Ulang Pratinjau</button>
                        </div>
                    </form>

                    <div class="auto-download-box">
                        <h3>Unduh Berkala Otomatis (Browser)</h3>
                        <div class="form-grid">
                            <div class="field">
                                <label for="auto-export-interval">Interval Unduh</label>
                                <select id="auto-export-interval">
                                    <option value="0">Nonaktif</option>
                                    <option value="24">Setiap 24 Jam (Harian)</option>
                                    <option value="168">Setiap 7 Hari (Mingguan)</option>
                                    <option value="720">Setiap 30 Hari (Bulanan)</option>
                                </select>
                            </div>
                            <div class="field" style="justify-content: flex-end;">
                                <button type="button" id="btn-save-auto-export" class="btn btn-primary">Aktifkan Jadwal</button>
                            </div>
                        </div>
                        <p id="auto-export-status" class="help-text" aria-live="polite"></p>
                    </div>
                </div>

                <div class="panel">
                    <div class="section-head" style="margin-bottom: 12px;">
                        <h3 style="margin: 0;">Pratinjau Data Ekspor</h3>
                        <span id="archive-preview-count" class="section-meta">
                            <?= h((string) $initialPreview['total']) ?> baris tersedia (<?= h($initialPreview['range']['start_date']) ?> s/d <?= h($initialPreview['range']['end_date']) ?>)
                        </span>
                    </div>

                    <div id="archive-preview-state" class="status-box status-warn <?= empty($initialPreview['rows']) ? '' : 'hidden' ?>" aria-live="polite">
                        <?= empty($initialPreview['rows']) ? 'Belum ada data arsip pada rentang ini. Pilih desa di atas lalu klik Tampilkan Prakiraan atau Simpan Semua Desa di Kec. Ini.' : '' ?>
                    </div>

                    <div id="archive-table-wrap" class="table-wrap <?= empty($initialPreview['rows']) ? 'hidden' : '' ?>">
                        <table class="data-table responsive-stack">
                            <thead>
                                <tr>
                                    <th>Waktu (WIB)</th>
                                    <th>Wilayah</th>
                                    <th>Cuaca</th>
                                    <th>Suhu</th>
                                    <th>Kelembapan</th>
                                    <th>Hujan</th>
                                    <th>Angin</th>
                                </tr>
                            </thead>
                            <tbody id="archive-preview-body">
                                <?php foreach ($initialPreview['rows'] as $row): ?>
                                    <tr>
                                        <td data-label="Waktu (WIB)"><?= h($row['local_datetime']) ?></td>
                                        <td data-label="Wilayah"><?= h($row['desa']) ?>, <?= h($row['kecamatan']) ?></td>
                                        <td data-label="Cuaca"><?= h($row['weather_desc']) ?></td>
                                        <td data-label="Suhu"><?= h($row['t']) ?> °C</td>
                                        <td data-label="Kelembapan"><?= h($row['hu']) ?>%</td>
                                        <td data-label="Hujan"><?= h($row['tp'] ?? '0') ?> mm</td>
                                        <td data-label="Angin"><?= h($row['ws']) ?> km/j (<?= h($row['wd']) ?>)</td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        </section>

        <section id="jadwal-berkala" class="page-section" aria-labelledby="heading-jadwal">
            <div class="section-head">
                <h2 id="heading-jadwal">Otomasi Pengumpulan &amp; Ekspor Berkala (Server / PC)</h2>
                <span class="section-meta">Menyimpan snapshot mingguan (7 hari) dan bulanan (30 hari) otomatis ke folder exports/</span>
            </div>

            <div class="schedule-grid">
                <div class="panel">
                    <h3>Jadwalkan Tanpa Membuka Browser</h3>
                    <p class="help-text" style="margin-top: 0;">
                        Gunakan skrip <code>collect.php</code> melalui Windows Task Scheduler atau Linux Cron setiap 6 jam agar arsip 7 hari hingga 30 hari terkumpul lengkap dan berkas CSV otomatis tersimpan di folder <code>exports/</code>. Mode <code>--scope=all</code> otomatis memberi jeda antar batch 50 desa sesuai batas 60 req/menit BMKG, atau gunakan <code>--adm4=<?= h($selectedAdm4) ?></code> khusus untuk Desa <?= h($selectedWilayah['desa']) ?>.
                    </p>

                    <label for="cmd-win">Perintah Windows Task Scheduler</label>
                    <pre id="cmd-win" class="code-block"><?= h($winCmd) ?></pre>
                    <div class="btn-row" style="margin-top: 8px; margin-bottom: 16px;">
                        <button type="button" class="btn btn-secondary" data-copy-target="cmd-win">Salin Perintah Windows</button>
                        <a href="prakiraan-cuaca.php?action=download-bat" class="btn btn-primary">Unduh .bat (239 Desa)</a>
                        <a href="prakiraan-cuaca.php?action=download-bat&amp;adm4=<?= h($selectedAdm4) ?>" class="btn btn-secondary">Unduh .bat (<?= h($selectedWilayah['desa']) ?>)</a>
                    </div>

                    <label for="cmd-cron">Perintah Linux Cron (Setiap 6 Jam)</label>
                    <pre id="cmd-cron" class="code-block"><?= h($cronCmd) ?></pre>
                    <div class="btn-row" style="margin-top: 8px;">
                        <button type="button" class="btn btn-secondary" data-copy-target="cmd-cron">Salin Perintah Cron</button>
                    </div>
                </div>

                <div class="panel">
                    <h3>Riwayat Sinkronisasi Terakhir</h3>
                    <?php if (empty($archiveSummary['logs'])): ?>
                        <div class="status-box status-info">
                            Belum ada riwayat sinkronisasi massal. Klik <strong>Simpan Semua Desa di Kec. Ini</strong> di atas atau jalankan <code>collect.php</code> untuk mencatat riwayat pertama.
                        </div>
                    <?php else: ?>
                        <div class="table-wrap">
                            <table class="data-table responsive-stack">
                                <thead>
                                    <tr>
                                        <th>Waktu</th>
                                        <th>Mode</th>
                                        <th>Status</th>
                                        <th>Ringkasan</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($archiveSummary['logs'] as $log): ?>
                                        <tr>
                                            <td data-label="Waktu"><?= h($log['run_at']) ?></td>
                                            <td data-label="Mode"><?= h($log['mode']) ?> (<?= h($log['scope']) ?>)</td>
                                            <td data-label="Status"><?= h($log['status']) ?></td>
                                            <td data-label="Ringkasan"><?= h($log['message']) ?></td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    <?php endif; ?>
                </div>
            </div>
        </section>
    </main>

    <footer class="site-footer">
        <div class="container footer-inner">
            <span>Portal Prakiraan Cuaca Kabupaten Purbalingga (18 Kecamatan, 239 Desa/Kelurahan)</span>
            <span>Data resmi BMKG API Terbuka. Arsip lokal tersimpan di <code>data/cuaca_purbalingga.sqlite</code></span>
        </div>
    </footer>

    <script id="wilayah-data" type="application/json"><?= json_encode($wilayahList, JSON_UNESCAPED_UNICODE) ?></script>
</body>
</html>
