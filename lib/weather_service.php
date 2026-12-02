<?php
declare(strict_types=1);

date_default_timezone_set('Asia/Jakarta');

const APP_ROOT = __DIR__ . '/..';
const WILAYAH_PATH = APP_ROOT . '/wilayah_purbalingga.json';
const DB_PATH = APP_ROOT . '/data/cuaca_purbalingga.sqlite';
const EXPORT_DIR = APP_ROOT . '/exports';
const DEFAULT_ADM4 = '33.03.05.1001'; // Kel. Bojong, Kec. Purbalingga

/**
 * Load daftar 18 kecamatan & 239 desa/kelurahan Kabupaten Purbalingga.
 * @return array<int, array{code:string, name:string, villages:array<int, array{code:string, name:string}>}>
 */
function get_wilayah_purbalingga(): array
{
    static $cache = null;
    if ($cache !== null) {
        return $cache;
    }
    if (!is_file(WILAYAH_PATH)) {
        throw new RuntimeException('Berkas referensi wilayah Purbalingga tidak ditemukan.');
    }
    $decoded = json_decode((string) file_get_contents(WILAYAH_PATH), true);
    if (!is_array($decoded)) {
        throw new RuntimeException('Berkas wilayah Purbalingga tidak valid.');
    }
    $cache = $decoded;
    return $cache;
}

/**
 * Lookup cepat metadata wilayah berdasarkan kode adm4 atau adm3.
 * @return array{adm3:string, kecamatan:string, adm4:string, desa:string}|null
 */
function find_wilayah_by_adm4(string $adm4): ?array
{
    foreach (get_wilayah_purbalingga() as $kec) {
        foreach ($kec['villages'] as $desa) {
            if ($desa['code'] === $adm4) {
                return [
                    'adm3' => $kec['code'],
                    'kecamatan' => $kec['name'],
                    'adm4' => $desa['code'],
                    'desa' => $desa['name'],
                ];
            }
        }
    }
    return null;
}

function find_first_adm4_in_kecamatan(string $adm3): ?string
{
    foreach (get_wilayah_purbalingga() as $kec) {
        if ($kec['code'] === $adm3 && !empty($kec['villages'][0]['code'])) {
            return $kec['villages'][0]['code'];
        }
    }
    return null;
}

/**
 * Koneksi PDO SQLite dengan skema arsip cuaca & log sinkronisasi.
 */
function get_weather_db(string $dbPath = DB_PATH): PDO
{
    static $connections = [];
    if (isset($connections[$dbPath])) {
        return $connections[$dbPath];
    }

    $dir = dirname($dbPath);
    if (!is_dir($dir)) {
        mkdir($dir, 0775, true);
    }

    $pdo = new PDO('sqlite:' . $dbPath, null, null, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
    $pdo->exec('PRAGMA journal_mode = WAL;');
    $pdo->exec('PRAGMA busy_timeout = 5000;');

    $pdo->exec('
        CREATE TABLE IF NOT EXISTS forecasts (
            adm4 TEXT NOT NULL,
            local_datetime TEXT NOT NULL,
            fetched_at TEXT NOT NULL,
            analysis_date TEXT,
            adm3 TEXT,
            kecamatan TEXT,
            desa TEXT,
            lat REAL,
            lon REAL,
            timezone TEXT,
            t REAL,
            hu INTEGER,
            ws REAL,
            wd TEXT,
            wd_deg INTEGER,
            tcc INTEGER,
            tp REAL,
            weather INTEGER,
            weather_desc TEXT,
            vs_text TEXT,
            image TEXT,
            PRIMARY KEY (adm4, local_datetime)
        );
        CREATE INDEX IF NOT EXISTS idx_forecasts_dt ON forecasts (local_datetime);
        CREATE INDEX IF NOT EXISTS idx_forecasts_adm3_dt ON forecasts (adm3, local_datetime);

        CREATE TABLE IF NOT EXISTS sync_logs (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            run_at TEXT NOT NULL,
            mode TEXT NOT NULL,
            scope TEXT NOT NULL,
            total_adm4 INTEGER NOT NULL,
            total_rows INTEGER NOT NULL,
            status TEXT NOT NULL,
            message TEXT
        );
    ');

    $connections[$dbPath] = $pdo;
    return $pdo;
}

function http_get_bmkg_multi(array $urlsByKey, int $concurrency = 5, int $delayMs = 350): array
{
    if (!function_exists('curl_multi_init')) {
        $results = [];
        foreach ($urlsByKey as $key => $url) {
            $results[$key] = http_get_bmkg($url);
        }
        return $results;
    }

    $ua = 'CekCuacaPurbalingga/1.0 (+https://api.bmkg.go.id)';
    $results = [];
    $chunks = array_chunk($urlsByKey, max(1, $concurrency), true);

    foreach ($chunks as $idx => $chunk) {
        if ($idx > 0 && $delayMs > 0) {
            usleep($delayMs * 1000);
        }
        $mh = curl_multi_init();
        $handles = [];
        foreach ($chunk as $key => $url) {
            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_FOLLOWLOCATION => true,
                CURLOPT_TIMEOUT => 18,
                CURLOPT_CONNECTTIMEOUT => 8,
                CURLOPT_HTTPHEADER => [
                    'User-Agent: ' . $ua,
                    'Accept: application/json',
                ],
            ]);
            curl_multi_add_handle($mh, $ch);
            $handles[$key] = $ch;
        }

        do {
            $status = curl_multi_exec($mh, $active);
            if ($active) {
                curl_multi_select($mh, 0.5);
            }
        } while ($active && $status === CURLM_OK);

        foreach ($handles as $key => $ch) {
            $body = curl_multi_getcontent($ch);
            $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $results[$key] = (is_string($body) && $body !== '' && $code >= 200 && $code < 300) ? $body : null;
            curl_multi_remove_handle($mh, $ch);
            curl_close($ch);
        }
        curl_multi_close($mh);
    }

    return $results;
}

/**
 * Ambil dan simpan payload BMKG mentah untuk satu adm4.
 */
function parse_and_store_bmkg_raw(string $adm4, ?string $raw, PDO $pdo): array
{
    $wilayah = find_wilayah_by_adm4($adm4);
    if ($wilayah === null) {
        return ['ok' => false, 'error' => 'Kode wilayah (adm4) tidak terdaftar di Kabupaten Purbalingga.'];
    }
    if ($raw === null) {
        return ['ok' => false, 'error' => 'Gagal menghubungi server BMKG. Periksa koneksi internet atau coba beberapa saat lagi.'];
    }

    $data = json_decode($raw, true);
    if (!is_array($data) || json_last_error() !== JSON_ERROR_NONE) {
        return ['ok' => false, 'error' => 'Respons BMKG bukan JSON yang valid: ' . json_last_error_msg()];
    }

    if (!isset($data['data'][0]['cuaca']) || !is_array($data['data'][0]['cuaca'])) {
        return ['ok' => false, 'error' => 'Struktur data prakiraan cuaca BMKG tidak tersedia untuk wilayah ini.'];
    }

    $lokasi = $data['lokasi'] ?? ($data['data'][0]['lokasi'] ?? []);
    $days = $data['data'][0]['cuaca'];
    $fetchedAt = date('Y-m-d H:i:s');
    $savedRows = upsert_bmkg_days($pdo, $wilayah, $lokasi, $days, $fetchedAt);

    return [
        'ok' => true,
        'lokasi' => [
            'adm3' => $wilayah['adm3'],
            'adm4' => $wilayah['adm4'],
            'desa' => (string) ($lokasi['desa'] ?? $wilayah['desa']),
            'kecamatan' => (string) ($lokasi['kecamatan'] ?? $wilayah['kecamatan']),
            'kotkab' => (string) ($lokasi['kotkab'] ?? 'Purbalingga'),
            'provinsi' => (string) ($lokasi['provinsi'] ?? 'Jawa Tengah'),
            'lat' => $lokasi['lat'] ?? null,
            'lon' => $lokasi['lon'] ?? null,
            'timezone' => (string) ($lokasi['timezone'] ?? 'Asia/Jakarta'),
        ],
        'days' => $days,
        'saved_rows' => $savedRows,
        'fetched_at' => $fetchedAt,
    ];
}

/**
 * Ambil JSON dari endpoint terbuka BMKG dan simpan otomatis ke arsip SQLite.
 * @return array{ok:bool, error?:string, lokasi?:array, days?:array, saved_rows?:int, fetched_at?:string}
 */
function fetch_and_store_bmkg(string $adm4, ?PDO $pdo = null): array
{
    $wilayah = find_wilayah_by_adm4($adm4);
    if ($wilayah === null) {
        return ['ok' => false, 'error' => 'Kode wilayah (adm4) tidak terdaftar di Kabupaten Purbalingga.'];
    }

    $url = 'https://api.bmkg.go.id/publik/prakiraan-cuaca?adm4=' . rawurlencode($adm4);
    $raw = http_get_bmkg($url);
    $pdo = $pdo ?? get_weather_db();
    return parse_and_store_bmkg_raw($adm4, $raw, $pdo);
}

function http_get_bmkg(string $url): ?string
{
    $ua = 'CekCuacaPurbalingga/1.0 (+https://api.bmkg.go.id)';
    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_TIMEOUT => 15,
            CURLOPT_CONNECTTIMEOUT => 8,
            CURLOPT_HTTPHEADER => [
                'User-Agent: ' . $ua,
                'Accept: application/json',
            ],
        ]);
        $body = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        if (is_string($body) && $body !== '' && $code >= 200 && $code < 300) {
            return $body;
        }
    }

    $ctx = stream_context_create([
        'http' => [
            'method' => 'GET',
            'timeout' => 15,
            'header' => "User-Agent: {$ua}\r\nAccept: application/json\r\n",
        ],
    ]);
    $body = @file_get_contents($url, false, $ctx);
    return is_string($body) && $body !== '' ? $body : null;
}

/**
 * Upsert baris prakiraan ke SQLite (idempoten pada kunci adm4 + local_datetime).
 */
function upsert_bmkg_days(PDO $pdo, array $wilayah, array $lokasi, array $days, string $fetchedAt): int
{
    $stmt = $pdo->prepare('
        INSERT INTO forecasts (
            adm4, local_datetime, fetched_at, analysis_date, adm3, kecamatan, desa,
            lat, lon, timezone, t, hu, ws, wd, wd_deg, tcc, tp, weather, weather_desc, vs_text, image
        ) VALUES (
            :adm4, :local_datetime, :fetched_at, :analysis_date, :adm3, :kecamatan, :desa,
            :lat, :lon, :timezone, :t, :hu, :ws, :wd, :wd_deg, :tcc, :tp, :weather, :weather_desc, :vs_text, :image
        )
        ON CONFLICT(adm4, local_datetime) DO UPDATE SET
            fetched_at = excluded.fetched_at,
            analysis_date = excluded.analysis_date,
            kecamatan = excluded.kecamatan,
            desa = excluded.desa,
            lat = excluded.lat,
            lon = excluded.lon,
            timezone = excluded.timezone,
            t = excluded.t,
            hu = excluded.hu,
            ws = excluded.ws,
            wd = excluded.wd,
            wd_deg = excluded.wd_deg,
            tcc = excluded.tcc,
            tp = excluded.tp,
            weather = excluded.weather,
            weather_desc = excluded.weather_desc,
            vs_text = excluded.vs_text,
            image = excluded.image
    ');

    $count = 0;
    $pdo->beginTransaction();
    try {
        foreach ($days as $dayList) {
            if (!is_array($dayList)) {
                continue;
            }
            foreach ($dayList as $item) {
                if (!is_array($item) || empty($item['local_datetime'])) {
                    continue;
                }
                $rawImg = isset($item['image']) ? str_replace(' ', '%20', (string) $item['image']) : '';
                $stmt->execute([
                    ':adm4' => $wilayah['adm4'],
                    ':local_datetime' => (string) $item['local_datetime'],
                    ':fetched_at' => $fetchedAt,
                    ':analysis_date' => isset($item['analysis_date']) ? (string) $item['analysis_date'] : null,
                    ':adm3' => $wilayah['adm3'],
                    ':kecamatan' => (string) ($lokasi['kecamatan'] ?? $wilayah['kecamatan']),
                    ':desa' => (string) ($lokasi['desa'] ?? $wilayah['desa']),
                    ':lat' => isset($lokasi['lat']) ? (float) $lokasi['lat'] : null,
                    ':lon' => isset($lokasi['lon']) ? (float) $lokasi['lon'] : null,
                    ':timezone' => (string) ($lokasi['timezone'] ?? 'Asia/Jakarta'),
                    ':t' => isset($item['t']) ? (float) $item['t'] : null,
                    ':hu' => isset($item['hu']) ? (int) $item['hu'] : null,
                    ':ws' => isset($item['ws']) ? (float) $item['ws'] : null,
                    ':wd' => isset($item['wd']) ? (string) $item['wd'] : null,
                    ':wd_deg' => isset($item['wd_deg']) ? (int) $item['wd_deg'] : null,
                    ':tcc' => isset($item['tcc']) ? (int) $item['tcc'] : null,
                    ':tp' => isset($item['tp']) ? (float) $item['tp'] : null,
                    ':weather' => isset($item['weather']) ? (int) $item['weather'] : null,
                    ':weather_desc' => isset($item['weather_desc']) ? (string) $item['weather_desc'] : null,
                    ':vs_text' => isset($item['vs_text']) ? (string) $item['vs_text'] : null,
                    ':image' => $rawImg !== '' ? $rawImg : null,
                ]);
                $count++;
            }
        }
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }

    return $count;
}

/**
 * Kumpulkan data secara berkala untuk 1 desa, semua desa dalam 1 kecamatan,
 * 18 perwakilan kecamatan, atau seluruh 239 desa (dengan jeda rate-limit BMKG 60 req/menit).
 * @return array{ok:bool, total_adm4:int, success_adm4:int, total_rows:int, errors:array<int,string>}
 */
function collect_purbalingga(string $scope = 'kecamatan', ?string $targetCode = null, string $mode = 'web', ?PDO $pdo = null): array
{
    $pdo = $pdo ?? get_weather_db();
    $targets = [];

    if ($scope === 'single' && $targetCode !== null) {
        $targets[] = $targetCode;
    } elseif ($scope === 'kecamatan_desa' && $targetCode !== null) {
        foreach (get_wilayah_purbalingga() as $kec) {
            if ($kec['code'] === $targetCode) {
                foreach ($kec['villages'] as $desa) {
                    $targets[] = $desa['code'];
                }
                break;
            }
        }
    } elseif ($scope === 'all') {
        foreach (get_wilayah_purbalingga() as $kec) {
            foreach ($kec['villages'] as $desa) {
                $targets[] = $desa['code'];
            }
        }
    } else {
        $scope = 'kecamatan';
        foreach (get_wilayah_purbalingga() as $kec) {
            if (!empty($kec['villages'][0]['code'])) {
                $targets[] = $kec['villages'][0]['code'];
            }
        }
        if ($targetCode !== null && find_wilayah_by_adm4($targetCode) !== null && !in_array($targetCode, $targets, true)) {
            $targets[] = $targetCode;
        }
    }

    $success = 0;
    $totalRows = 0;
    $errors = [];

    if (count($targets) === 1) {
        $adm4 = $targets[0];
        $res = fetch_and_store_bmkg($adm4, $pdo);
        if ($res['ok']) {
            $success++;
            $totalRows += (int) ($res['saved_rows'] ?? 0);
        } else {
            $errors[] = $adm4 . ': ' . ($res['error'] ?? 'Gagal');
        }
    } else {
        // ponytail: BMKG publik membatasi 60 req/menit per IP; pecah batch 50 req + jeda 62 detik jika > 50 target
        $waveSize = 50;
        $waves = array_chunk($targets, $waveSize);
        foreach ($waves as $waveIdx => $waveTargets) {
            if ($waveIdx > 0) {
                sleep(62);
            }
            $urls = [];
            foreach ($waveTargets as $adm4) {
                $urls[$adm4] = 'https://api.bmkg.go.id/publik/prakiraan-cuaca?adm4=' . rawurlencode($adm4);
            }
            $responses = http_get_bmkg_multi($urls, 4, 250);
            foreach ($waveTargets as $adm4) {
                $res = parse_and_store_bmkg_raw($adm4, $responses[$adm4] ?? null, $pdo);
                if ($res['ok']) {
                    $success++;
                    $totalRows += (int) ($res['saved_rows'] ?? 0);
                } else {
                    $errors[] = $adm4 . ': ' . ($res['error'] ?? 'Gagal');
                }
            }
        }
    }

    $status = $success === count($targets) ? 'berhasil' : ($success > 0 ? 'sebagian' : 'gagal');
    $msg = $success . '/' . count($targets) . ' wilayah tersimpan (' . $totalRows . ' baris)';
    if (!empty($errors)) {
        $msg .= '. Kendala: ' . implode('; ', array_slice($errors, 0, 3));
    }

    $log = $pdo->prepare('INSERT INTO sync_logs (run_at, mode, scope, total_adm4, total_rows, status, message) VALUES (:run_at, :mode, :scope, :total_adm4, :total_rows, :status, :message)');
    $log->execute([
        ':run_at' => date('Y-m-d H:i:s'),
        ':mode' => $mode,
        ':scope' => $scope,
        ':total_adm4' => $success,
        ':total_rows' => $totalRows,
        ':status' => $status,
        ':message' => $msg,
    ]);

    return [
        'ok' => $success > 0,
        'total_adm4' => count($targets),
        'success_adm4' => $success,
        'total_rows' => $totalRows,
        'errors' => $errors,
    ];
}

/**
 * Ambil data prakiraan tersimpan dari SQLite apabila live API sedang tidak tersedia.
 * @return array{lokasi:array, days:array, fetched_at:string}|null
 */
function load_cached_forecast(string $adm4, ?PDO $pdo = null): ?array
{
    $pdo = $pdo ?? get_weather_db();
    $wilayah = find_wilayah_by_adm4($adm4);
    if ($wilayah === null) {
        return null;
    }

    $todayStart = date('Y-m-d 00:00:00');
    $stmt = $pdo->prepare('SELECT * FROM forecasts WHERE adm4 = :adm4 AND local_datetime >= :start ORDER BY local_datetime ASC');
    $stmt->execute([':adm4' => $adm4, ':start' => $todayStart]);
    $rows = $stmt->fetchAll();

    if (empty($rows)) {
        $stmt = $pdo->prepare('SELECT * FROM forecasts WHERE adm4 = :adm4 ORDER BY local_datetime DESC LIMIT 24');
        $stmt->execute([':adm4' => $adm4]);
        $rows = array_reverse($stmt->fetchAll());
    }
    if (empty($rows)) {
        return null;
    }

    $grouped = [];
    foreach ($rows as $row) {
        $dateKey = substr((string) $row['local_datetime'], 0, 10);
        $grouped[$dateKey][] = $row;
    }

    $first = $rows[0];
    return [
        'lokasi' => [
            'adm3' => $wilayah['adm3'],
            'adm4' => $wilayah['adm4'],
            'desa' => (string) ($first['desa'] ?? $wilayah['desa']),
            'kecamatan' => (string) ($first['kecamatan'] ?? $wilayah['kecamatan']),
            'kotkab' => 'Purbalingga',
            'provinsi' => 'Jawa Tengah',
            'lat' => $first['lat'],
            'lon' => $first['lon'],
            'timezone' => (string) ($first['timezone'] ?? 'Asia/Jakarta'),
        ],
        'days' => array_values($grouped),
        'fetched_at' => (string) $first['fetched_at'],
    ];
}

/**
 * Ringkasan cakupan arsip SQLite untuk membantu pengguna memahami ketersediaan data 7/30 hari.
 */
function get_archive_summary(?PDO $pdo = null, ?string $adm4 = null): array
{
    $pdo = $pdo ?? get_weather_db();
    $sql = 'SELECT MIN(substr(local_datetime, 1, 10)) AS min_date, MAX(substr(local_datetime, 1, 10)) AS max_date, COUNT(DISTINCT substr(local_datetime, 1, 10)) AS distinct_days, COUNT(*) AS total_rows, COUNT(DISTINCT adm4) AS total_villages, MAX(fetched_at) AS last_fetched FROM forecasts';
    $params = [];
    if ($adm4 !== null && $adm4 !== '') {
        $sql .= ' WHERE adm4 = :adm4';
        $params[':adm4'] = $adm4;
    }
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $summary = $stmt->fetch() ?: [];

    $logs = $pdo->query('SELECT * FROM sync_logs ORDER BY id DESC LIMIT 8')->fetchAll();

    return [
        'min_date' => $summary['min_date'] ?? null,
        'max_date' => $summary['max_date'] ?? null,
        'distinct_days' => (int) ($summary['distinct_days'] ?? 0),
        'total_rows' => (int) ($summary['total_rows'] ?? 0),
        'total_villages' => (int) ($summary['total_villages'] ?? 0),
        'last_fetched' => $summary['last_fetched'] ?? null,
        'logs' => $logs,
    ];
}

/**
 * Hitung rentang tanggal query arsip.
 * @return array{start_date:string, end_date:string, label:string}
 */
function resolve_date_range(string $range, ?string $customStart = null, ?string $customEnd = null): array
{
    $today = date('Y-m-d');
    $yesterday = date('Y-m-d', strtotime('-1 day'));
    $futureLimit = date('Y-m-d', strtotime('+3 days'));

    if ($range === 'past_3d') {
        return [
            'start_date' => date('Y-m-d', strtotime('-3 days')),
            'end_date' => $yesterday,
            'label' => '3 Hari Sebelumnya (H-3 s/d Kemarin)',
            'past_only' => true,
        ];
    }
    if ($range === 'past_7d') {
        return [
            'start_date' => date('Y-m-d', strtotime('-7 days')),
            'end_date' => $yesterday,
            'label' => '7 Hari Sebelumnya (H-7 s/d Kemarin)',
            'past_only' => true,
        ];
    }
    if ($range === 'past_30d') {
        return [
            'start_date' => date('Y-m-d', strtotime('-30 days')),
            'end_date' => $yesterday,
            'label' => '30 Hari Sebelumnya (H-30 s/d Kemarin)',
            'past_only' => true,
        ];
    }
    if ($range === '3d') {
        return [
            'start_date' => $today,
            'end_date' => $futureLimit,
            'label' => '3 Hari Prakiraan BMKG',
            'past_only' => false,
        ];
    }
    if ($range === '30d') {
        return [
            'start_date' => date('Y-m-d', strtotime('-27 days')),
            'end_date' => $futureLimit,
            'label' => 'Rentang 30 Hari (Gabungan Arsip & Prakiraan)',
            'past_only' => false,
        ];
    }
    if ($range === 'custom' && $customStart && $customEnd && preg_match('/^\d{4}-\d{2}-\d{2}$/', $customStart) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $customEnd)) {
        if ($customStart > $customEnd) {
            [$customStart, $customEnd] = [$customEnd, $customStart];
        }
        return [
            'start_date' => $customStart,
            'end_date' => $customEnd,
            'label' => "Kustom ({$customStart} s/d {$customEnd})",
            'past_only' => $customEnd < $today,
        ];
    }

    // Default: 7d (seminggu gabungan)
    return [
        'start_date' => date('Y-m-d', strtotime('-4 days')),
        'end_date' => $futureLimit,
        'label' => 'Rentang 7 Hari (Gabungan Arsip & Prakiraan)',
        'past_only' => false,
    ];
}

/**
 * Ambil data arsip berdasarkan rentang tanggal dan cakupan wilayah.
 * @return array{range:array, total:int, rows:array<int, array<string, mixed>>}
 */
function query_archive_rows(array $filters, ?PDO $pdo = null, ?int $limit = null): array
{
    $pdo = $pdo ?? get_weather_db();
    $resolved = resolve_date_range(
        (string) ($filters['range'] ?? '7d'),
        $filters['start'] ?? null,
        $filters['end'] ?? null
    );

    $where = ['local_datetime >= :start_dt', 'local_datetime <= :end_dt'];
    $params = [
        ':start_dt' => $resolved['start_date'] . ' 00:00:00',
        ':end_dt' => $resolved['end_date'] . ' 23:59:59',
    ];

    $scope = (string) ($filters['scope'] ?? 'desa');
    if ($scope === 'desa' && !empty($filters['adm4'])) {
        $where[] = 'adm4 = :adm4';
        $params[':adm4'] = (string) $filters['adm4'];
    } elseif ($scope === 'kecamatan' && !empty($filters['adm3'])) {
        $where[] = 'adm3 = :adm3';
        $params[':adm3'] = (string) $filters['adm3'];
    }

    $whereSql = implode(' AND ', $where);
    $countStmt = $pdo->prepare("SELECT COUNT(*) FROM forecasts WHERE {$whereSql}");
    $countStmt->execute($params);
    $total = (int) $countStmt->fetchColumn();

    $sql = "SELECT adm4, adm3, kecamatan, desa, local_datetime, t, hu, ws, wd, wd_deg, tcc, tp, weather_desc, vs_text, lat, lon, fetched_at FROM forecasts WHERE {$whereSql} ORDER BY local_datetime DESC, kecamatan ASC, desa ASC";
    if ($limit !== null && $limit > 0) {
        $sql .= ' LIMIT ' . (int) $limit;
    }

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $rows = $stmt->fetchAll();

    return [
        'range' => $resolved,
        'total' => $total,
        'rows' => $rows,
    ];
}

function safe_csv_cell($value): string
{
    $str = (string) ($value ?? '');
    if ($str !== '' && preg_match('/^[=+@]/', $str)) {
        return "'" . $str;
    }
    return $str;
}

/**
 * Bangun isi berkas ekspor (csv, xls, json) sebagai string agar bisa dipakai web download maupun CLI snapshot.
 * @return array{filename:string, content_type:string, body:string, total:int}
 */
function build_export_payload(string $format, array $filters, ?PDO $pdo = null): array
{
    $result = query_archive_rows($filters, $pdo, null);
    $rows = $result['rows'];
    $range = $result['range'];
    $scope = (string) ($filters['scope'] ?? 'desa');
    $scopeLabel = $scope;
    if ($scope === 'desa' && !empty($filters['adm4'])) {
        $wil = find_wilayah_by_adm4((string) $filters['adm4']);
        if ($wil !== null) {
            $desaSlug = strtolower((string) preg_replace('/[^a-z0-9]+/i', '-', $wil['desa']));
            $scopeLabel = 'desa-' . trim($desaSlug, '-');
        }
    }
    $stamp = date('Ymd-His');
    $rangeSlug = preg_replace('/[^a-z0-9_-]/i', '', (string) ($filters['range'] ?? '7d'));
    $baseName = "cuaca-purbalingga-{$scopeLabel}-{$rangeSlug}-{$stamp}";

    $headers = [
        'Waktu Lokal (WIB)',
        'Kecamatan',
        'Desa/Kelurahan',
        'Kode Wilayah (ADM4)',
        'Kondisi Cuaca',
        'Suhu (C)',
        'Kelembapan (%)',
        'Curah Hujan (mm)',
        'Tutupan Awan (%)',
        'Kecepatan Angin (km/j)',
        'Arah Angin',
        'Jarak Pandang',
        'Latitude',
        'Longitude',
        'Terakhir Diambil',
    ];

    if ($format === 'json') {
        $payload = [
            'kabupaten' => 'Kabupaten Purbalingga',
            'provinsi' => 'Jawa Tengah',
            'sumber' => 'BMKG API Terbuka',
            'rentang' => $range,
            'cakupan' => $scope,
            'dihasilkan_pada' => date('c'),
            'jumlah_baris' => count($rows),
            'data' => $rows,
        ];
        return [
            'filename' => $baseName . '.json',
            'content_type' => 'application/json; charset=utf-8',
            'body' => json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'total' => count($rows),
        ];
    }

    if ($format === 'xls') {
        $html = "<html xmlns:x=\"urn:schemas-microsoft-com:office:excel\"><head><meta charset=\"UTF-8\"></head><body>";
        $html .= '<table border="1">';
        $html .= '<tr><th colspan="15">Arsip Prakiraan Cuaca Kabupaten Purbalingga (' . htmlspecialchars($range['label']) . ')</th></tr>';
        $html .= '<tr>';
        foreach ($headers as $h) {
            $html .= '<th>' . htmlspecialchars($h) . '</th>';
        }
        $html .= '</tr>';
        foreach ($rows as $r) {
            $html .= '<tr>';
            $cells = [
                $r['local_datetime'],
                $r['kecamatan'],
                $r['desa'],
                $r['adm4'],
                $r['weather_desc'],
                $r['t'],
                $r['hu'],
                $r['tp'],
                $r['tcc'],
                $r['ws'],
                $r['wd'],
                $r['vs_text'] ?? '-',
                $r['lat'],
                $r['lon'],
                $r['fetched_at'],
            ];
            foreach ($cells as $c) {
                $html .= '<td>' . htmlspecialchars((string) ($c ?? '')) . '</td>';
            }
            $html .= '</tr>';
        }
        $html .= '</table></body></html>';

        return [
            'filename' => $baseName . '.xls',
            'content_type' => 'application/vnd.ms-excel; charset=utf-8',
            'body' => $html,
            'total' => count($rows),
        ];
    }

    // Default CSV (dengan UTF-8 BOM agar Excel Indonesia langsung terbaca rapi)
    $fp = fopen('php://temp', 'r+');
    fwrite($fp, "\xEF\xBB\xBF");
    fputcsv($fp, $headers);
    foreach ($rows as $r) {
        fputcsv($fp, [
            safe_csv_cell($r['local_datetime']),
            safe_csv_cell($r['kecamatan']),
            safe_csv_cell($r['desa']),
            safe_csv_cell($r['adm4']),
            safe_csv_cell($r['weather_desc']),
            safe_csv_cell($r['t']),
            safe_csv_cell($r['hu']),
            safe_csv_cell($r['tp']),
            safe_csv_cell($r['tcc']),
            safe_csv_cell($r['ws']),
            safe_csv_cell($r['wd']),
            safe_csv_cell($r['vs_text'] ?? '-'),
            safe_csv_cell($r['lat']),
            safe_csv_cell($r['lon']),
            safe_csv_cell($r['fetched_at']),
        ]);
    }
    rewind($fp);
    $csvBody = (string) stream_get_contents($fp);
    fclose($fp);

    return [
        'filename' => $baseName . '.csv',
        'content_type' => 'text/csv; charset=utf-8',
        'body' => $csvBody,
        'total' => count($rows),
    ];
}
