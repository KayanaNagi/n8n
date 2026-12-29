<?php
declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');

function respond(int $status, array $data): void
{
    http_response_code($status);
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function request_data(): array
{
    $raw = file_get_contents('php://input');
    $data = json_decode($raw === false ? '' : $raw, true);
    if (!is_array($data)) {
        respond(400, ['error' => 'Format request tidak valid.']);
    }
    return $data;
}

function save_image(string $dataUrl, int $sessionId, string $filename): string
{
    if (!preg_match('/^data:image\/(png|jpeg);base64,([A-Za-z0-9+\/=]+)$/', $dataUrl, $matches)) {
        respond(400, ['error' => 'Format gambar tidak didukung.']);
    }

    $contents = base64_decode($matches[2], true);
    if ($contents === false || strlen($contents) > 8 * 1024 * 1024) {
        respond(413, ['error' => 'Ukuran gambar melebihi batas 8 MB atau datanya tidak valid.']);
    }
    $imageInfo = getimagesizefromstring($contents);
    $expectedMime = $matches[1] === 'jpeg' ? 'image/jpeg' : 'image/png';
    if ($imageInfo === false || $imageInfo['mime'] !== $expectedMime) {
        respond(400, ['error' => 'Isi file bukan gambar yang valid.']);
    }

    $directory = __DIR__ . DIRECTORY_SEPARATOR . 'uploads' . DIRECTORY_SEPARATOR . 'session_' . $sessionId;
    if (!is_dir($directory) && !mkdir($directory, 0755, true) && !is_dir($directory)) {
        respond(500, ['error' => 'Folder penyimpanan foto tidak dapat dibuat.']);
    }
    $extension = $matches[1] === 'jpeg' ? 'jpg' : 'png';
    $path = $directory . DIRECTORY_SEPARATOR . $filename . '.' . $extension;
    if (file_put_contents($path, $contents, LOCK_EX) === false) {
        respond(500, ['error' => 'Foto tidak dapat disimpan ke folder uploads.']);
    }

    return 'uploads/session_' . $sessionId . '/' . $filename . '.' . $extension;
}

function get_session(PDO $db, int $sessionId): array
{
    $statement = $db->prepare(
        'SELECT id, payment_status, photo_count, strip_design, strip_path
         FROM photobooth_sessions WHERE id = ?'
    );
    $statement->execute([$sessionId]);
    $session = $statement->fetch(PDO::FETCH_ASSOC);
    if (!$session || $session['payment_status'] !== 'paid') {
        respond(404, ['error' => 'Sesi berbayar tidak ditemukan.']);
    }
    return $session;
}

function post_json_webhook(string $url, array $payload, string $integration): ?string
{
    if (!function_exists('curl_init')) {
        return 'Ekstensi cURL PHP belum aktif.';
    }

    $body = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if ($body === false) {
        return 'Data sesi tidak dapat disiapkan untuk dikirim.';
    }

    $curl = curl_init($url);
    if ($curl === false) {
        return 'Koneksi ke webhook n8n tidak dapat disiapkan.';
    }
    curl_setopt_array($curl, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => $body,
        CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_TIMEOUT => 30,
    ]);
    $response = curl_exec($curl);
    $curlError = curl_error($curl);
    $status = (int) curl_getinfo($curl, CURLINFO_HTTP_CODE);
    curl_close($curl);

    if ($response === false || $status < 200 || $status >= 300) {
        $responseDetail = is_string($response) ? trim(strip_tags($response)) : '';
        $responseDetail = substr($responseDetail, 0, 500);
        error_log('NakaStudio ' . $integration . ' webhook error: ' . ($curlError !== '' ? $curlError : 'HTTP ' . $status) . ($responseDetail !== '' ? ' | ' . $responseDetail : ''));
        $detail = $curlError !== ''
            ? 'cURL: ' . $curlError
            : 'HTTP ' . ($status > 0 ? (string) $status : 'tanpa respons');
        if ($responseDetail !== '') {
            $detail .= ' (' . $responseDetail . ')';
        }
        return 'Webhook n8n gagal menerima data (' . $detail . ').';
    }

    return null;
}

function public_url_for_path(string $path): ?string
{
    $configuredBaseUrl = trim((string) (getenv('PHOTOBOOTH_PUBLIC_BASE_URL') ?: ''));
    if ($configuredBaseUrl !== '') {
        $baseUrl = rtrim($configuredBaseUrl, '/') . '/';
        $encodedPath = implode('/', array_map(
            static fn (string $segment): string => rawurlencode($segment),
            explode('/', ltrim($path, '/'))
        ));
        $url = $baseUrl . $encodedPath;
        return filter_var($url, FILTER_VALIDATE_URL) === false ? null : $url;
    }

    $host = (string) ($_SERVER['HTTP_HOST'] ?? '');
    if (!preg_match('/^[A-Za-z0-9.-]+(?::\d{1,5})?$/D', $host)) {
        return null;
    }

    $scriptDirectory = str_replace('\\', '/', dirname((string) ($_SERVER['SCRIPT_NAME'] ?? '')));
    $basePath = $scriptDirectory === '/' || $scriptDirectory === '.'
        ? ''
        : implode('/', array_map(
            static fn (string $segment): string => rawurlencode($segment),
            array_filter(explode('/', trim($scriptDirectory, '/')), static fn (string $segment): bool => $segment !== '')
        ));
    $basePath = $basePath === '' ? '' : '/' . $basePath;
    $isHttps = !empty($_SERVER['HTTPS']) && strtolower((string) $_SERVER['HTTPS']) !== 'off';
    $encodedPath = implode('/', array_map(
        static fn (string $segment): string => rawurlencode($segment),
        explode('/', ltrim($path, '/'))
    ));
    $url = ($isHttps ? 'https://' : 'http://') . $host . $basePath . '/' . $encodedPath;

    return filter_var($url, FILTER_VALIDATE_URL) === false ? null : $url;
}

$databaseConfig = [
    'host' => '127.0.0.1',
    'database' => 'NakaStudio',
    'username' => 'root',
    'password' => '',
];
$databaseConfigPath = __DIR__ . DIRECTORY_SEPARATOR . 'database.config.php';
$hasLocalDatabaseConfig = is_file($databaseConfigPath);
if ($hasLocalDatabaseConfig) {
    $localDatabaseConfig = require $databaseConfigPath;
    if (!is_array($localDatabaseConfig)) {
        respond(500, ['error' => 'Format database.config.php tidak valid.']);
    }
    foreach (['host', 'database', 'username', 'password'] as $key) {
        if (!array_key_exists($key, $localDatabaseConfig) || !is_string($localDatabaseConfig[$key])) {
            respond(500, ['error' => 'Konfigurasi database.config.php belum lengkap.']);
        }
        $databaseConfig[$key] = $localDatabaseConfig[$key];
    }
}
$databaseEnvironmentVariables = [
    'host' => 'PHOTOBOOTH_DB_HOST',
    'database' => 'PHOTOBOOTH_DB_NAME',
    'username' => 'PHOTOBOOTH_DB_USER',
    'password' => 'PHOTOBOOTH_DB_PASS',
];
$hasCompleteEnvironmentConfig = true;
foreach ($databaseEnvironmentVariables as $environmentVariable) {
    $environmentValue = getenv($environmentVariable);
    if ($environmentValue === false || $environmentValue === '') {
        $hasCompleteEnvironmentConfig = false;
    }
}
foreach ([
    'host' => 'PHOTOBOOTH_DB_HOST',
    'database' => 'PHOTOBOOTH_DB_NAME',
    'username' => 'PHOTOBOOTH_DB_USER',
    'password' => 'PHOTOBOOTH_DB_PASS',
] as $key => $environmentVariable) {
    $environmentValue = getenv($environmentVariable);
    if ($environmentValue !== false && $environmentValue !== '') {
        $databaseConfig[$key] = $environmentValue;
    }
}
$requestHost = strtolower((string) ($_SERVER['HTTP_HOST'] ?? 'localhost'));
$requestHost = preg_replace('/:\d+$/', '', $requestHost);
$isLocalRequest = in_array($requestHost, ['localhost', '127.0.0.1'], true);
if (!$isLocalRequest && !$hasLocalDatabaseConfig && !$hasCompleteEnvironmentConfig) {
    respond(503, ['error' => 'File database.config.php belum ada di folder yang sama dengan api.php. Salin template database.config.example.php, isi detail InfinityFree, lalu upload sebagai database.config.php.']);
}
$host = $databaseConfig['host'];
$database = $databaseConfig['database'];
$username = $databaseConfig['username'];
$password = $databaseConfig['password'];
$n8nSheetsWebhookUrl = getenv('PHOTOBOOTH_N8N_SHEETS_WEBHOOK_URL')
    ?: 'https://riyadhi908.app.n8n.cloud/webhook-test/photobooth-transaksi';
$n8nEmailWebhookUrl = getenv('PHOTOBOOTH_N8N_EMAIL_WEBHOOK_URL')
    ?: 'https://riyadhi908.app.n8n.cloud/webhook-test/photobooth-kirim-foto';

try {
    $db = new PDO(
        'mysql:host=' . $host . ';dbname=' . $database . ';charset=utf8mb4',
        $username,
        $password,
        [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]
    );
    $db->exec(
        "CREATE TABLE IF NOT EXISTS photobooth_sessions (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            order_code VARCHAR(32) NOT NULL UNIQUE,
            payment_status VARCHAR(16) NOT NULL DEFAULT 'pending',
            payment_method VARCHAR(40) NOT NULL,
            amount INT UNSIGNED NOT NULL,
            strip_design VARCHAR(20) NOT NULL DEFAULT 'classic',
            photo_count TINYINT UNSIGNED NOT NULL DEFAULT 3,
            strip_path VARCHAR(255) NULL,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            paid_at TIMESTAMP NULL DEFAULT NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );
    $db->exec(
        "CREATE TABLE IF NOT EXISTS photobooth_photos (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            session_id BIGINT UNSIGNED NOT NULL,
            position TINYINT UNSIGNED NOT NULL,
            file_path VARCHAR(255) NOT NULL,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY unique_session_photo (session_id, position),
            CONSTRAINT fk_photobooth_photos_session FOREIGN KEY (session_id)
                REFERENCES photobooth_sessions (id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );
    $db->exec("ALTER TABLE photobooth_sessions MODIFY payment_status VARCHAR(16) NOT NULL DEFAULT 'pending'");
    $db->exec('ALTER TABLE photobooth_sessions MODIFY paid_at TIMESTAMP NULL DEFAULT NULL');
} catch (PDOException $error) {
    error_log('NakaStudio database error: ' . $error->getMessage());
    $driverCode = (int) ($error->errorInfo[1] ?? 0);
    $diagnosticCode = $driverCode > 0 ? 'MySQL ' . $driverCode : 'SQLSTATE ' . (string) $error->getCode();
    respond(503, ['error' => 'Koneksi database gagal. Periksa detail di database.config.php. Kode diagnostik: ' . $diagnosticCode . '.']);
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    respond(405, ['error' => 'Gunakan metode POST.']);
}

$data = request_data();
$action = $data['action'] ?? '';

try {
    if ($action === 'pay') {
        $orderCode = 'SNAP-' . date('Ymd') . '-' . strtoupper(bin2hex(random_bytes(4)));
        $statement = $db->prepare(
            "INSERT INTO photobooth_sessions (order_code, payment_status, payment_method, amount)
             VALUES (?, 'pending', 'qris_demo', 10000)"
        );
        $statement->execute([$orderCode]);
        respond(201, ['sessionId' => (int) $db->lastInsertId(), 'orderCode' => $orderCode, 'amount' => 10000]);
    }

    $sessionId = filter_var($data['sessionId'] ?? null, FILTER_VALIDATE_INT);
    if (!$sessionId || $sessionId < 1) {
        respond(400, ['error' => 'ID sesi tidak valid.']);
    }

    if ($action === 'confirm_payment') {
        $statement = $db->prepare(
            "UPDATE photobooth_sessions SET payment_status = 'paid', paid_at = CURRENT_TIMESTAMP
             WHERE id = ? AND payment_status = 'pending'"
        );
        $statement->execute([$sessionId]);
        if ($statement->rowCount() === 0) {
            $statement = $db->prepare('SELECT payment_status FROM photobooth_sessions WHERE id = ?');
            $statement->execute([$sessionId]);
            if ($statement->fetchColumn() !== 'paid') {
                respond(404, ['error' => 'Transaksi simulasi tidak ditemukan atau sudah tidak aktif.']);
            }
        }
        respond(200, ['success' => true]);
    }

    $session = get_session($db, $sessionId);

    if ($action === 'configure') {
        $photoCount = filter_var($data['photoCount'] ?? null, FILTER_VALIDATE_INT);
        if (!in_array($photoCount, [3, 4, 6], true)) {
            respond(400, ['error' => 'Jumlah foto tidak valid.']);
        }
        $statement = $db->prepare('UPDATE photobooth_sessions SET photo_count = ?, strip_path = NULL WHERE id = ?');
        $statement->execute([$photoCount, $sessionId]);
        respond(200, ['success' => true]);
    }

    if ($action === 'get_capture' || $action === 'get_editor') {
        $statement = $db->prepare(
            'SELECT position, file_path FROM photobooth_photos WHERE session_id = ? ORDER BY position'
        );
        $statement->execute([$sessionId]);
        $photos = $statement->fetchAll();
        if ($action === 'get_editor' && count($photos) !== (int) $session['photo_count']) {
            respond(409, ['error' => 'Selesaikan semua foto sebelum membuka editor strip.']);
        }
        respond(200, [
            'session' => [
                'id' => (int) $session['id'],
                'photoCount' => (int) $session['photo_count'],
                'design' => $session['strip_design'] ?? 'classic',
                'stripPath' => $session['strip_path'] ?? null,
            ],
            'photos' => $photos,
        ]);
    }

    if ($action === 'save_photo') {
        $position = filter_var($data['position'] ?? null, FILTER_VALIDATE_INT);
        if (!$position || $position < 1 || $position > (int) $session['photo_count']) {
            respond(400, ['error' => 'Urutan foto tidak valid.']);
        }
        $filePath = save_image((string) ($data['image'] ?? ''), $sessionId, 'photo_' . $position);
        $statement = $db->prepare(
            'INSERT INTO photobooth_photos (session_id, position, file_path) VALUES (?, ?, ?)
             ON DUPLICATE KEY UPDATE file_path = VALUES(file_path), created_at = CURRENT_TIMESTAMP'
        );
        $statement->execute([$sessionId, $position, $filePath]);
        $statement = $db->prepare('UPDATE photobooth_sessions SET strip_path = NULL WHERE id = ?');
        $statement->execute([$sessionId]);
        respond(201, ['success' => true]);
    }

    if ($action === 'save_strip') {
        $design = $data['design'] ?? '';
        if (!in_array($design, ['classic', 'pastel', 'film', 'minimal', 'retro', 'midnight'], true)) {
            respond(400, ['error' => 'Desain strip tidak valid.']);
        }
        $statement = $db->prepare('SELECT COUNT(*) FROM photobooth_photos WHERE session_id = ?');
        $statement->execute([$sessionId]);
        if ((int) $statement->fetchColumn() !== (int) $session['photo_count']) {
            respond(409, ['error' => 'Semua foto harus tersimpan sebelum strip dibuat.']);
        }
        $filePath = save_image((string) ($data['image'] ?? ''), $sessionId, 'photo_strip');
        $statement = $db->prepare('UPDATE photobooth_sessions SET strip_design = ?, strip_path = ? WHERE id = ?');
        $statement->execute([$design, $filePath, $sessionId]);
        $statement = $db->prepare(
            'SELECT id, order_code, payment_status, payment_method, amount, strip_design,
                    photo_count, strip_path, created_at, paid_at
             FROM photobooth_sessions WHERE id = ?'
        );
        $statement->execute([$sessionId]);
        $savedSession = $statement->fetch();
        if (!$savedSession) {
            respond(500, ['error' => 'Strip tersimpan, tetapi data sesi tidak dapat dibaca kembali.']);
        }

        if (filter_var($n8nSheetsWebhookUrl, FILTER_VALIDATE_URL) === false) {
            $sheetSyncError = 'URL webhook Google Sheets di konfigurasi server tidak valid.';
        } else {
            $sheetSyncError = post_json_webhook($n8nSheetsWebhookUrl, [
                'session_code' => $savedSession['order_code'],
                'payment_status' => $savedSession['payment_status'],
                'payment_method' => $savedSession['payment_method'],
                'amount' => (int) $savedSession['amount'],
                'strip_desain' => $savedSession['strip_design'],
                'photo_count' => (int) $savedSession['photo_count'],
                'strip_path' => $savedSession['strip_path'],
                'created_at' => $savedSession['created_at'],
                'paid_at' => $savedSession['paid_at'],
            ], 'Google Sheets');
        }

        respond(200, [
            'success' => true,
            'sheetSync' => $sheetSyncError === null
                ? ['success' => true]
                : ['success' => false, 'error' => $sheetSyncError],
        ]);
    }

    if ($action === 'send_strip_email') {
        $email = trim((string) ($data['email'] ?? ''));
        if (strlen($email) > 254 || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            respond(400, ['error' => 'Alamat email tidak valid.']);
        }

        $stripPath = (string) ($session['strip_path'] ?? '');
        if (!preg_match('/^uploads\/session_' . $sessionId . '\/photo_strip\.(jpg|png)$/D', $stripPath, $matches)) {
            respond(409, ['error' => 'Simpan desain photo strip sebelum mengirimnya.']);
        }
        $absolutePath = __DIR__ . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $stripPath);
        if (!is_file($absolutePath)) {
            respond(404, ['error' => 'File photo strip tidak ditemukan di server.']);
        }
        $imageContents = file_get_contents($absolutePath);
        if ($imageContents === false) {
            respond(500, ['error' => 'File photo strip tidak dapat dibaca.']);
        }
        $imageInfo = getimagesize($absolutePath);
        $mimeType = $matches[1] === 'jpg' ? 'image/jpeg' : 'image/png';
        if ($imageInfo === false || $imageInfo['mime'] !== $mimeType) {
            respond(500, ['error' => 'File photo strip di server tidak valid.']);
        }

        $stripUrl = public_url_for_path($stripPath);
        if ($stripUrl === null) {
            respond(500, ['error' => 'URL publik photo strip tidak dapat dibuat dari alamat hosting ini.']);
        }

        $statement = $db->prepare(
            'SELECT order_code, payment_status, payment_method, amount, strip_design,
                    photo_count, strip_path, created_at, paid_at
             FROM photobooth_sessions WHERE id = ?'
        );
        $statement->execute([$sessionId]);
        $savedSession = $statement->fetch();
        if (!$savedSession) {
            respond(404, ['error' => 'Data sesi tidak ditemukan.']);
        }

        $webhookError = post_json_webhook($n8nEmailWebhookUrl, [
            'session_code' => $savedSession['order_code'],
            'email' => $email,
            'strip_url' => $stripUrl,
            'fileName' => 'nakastudio-photo-strip.' . ($matches[1] === 'jpg' ? 'jpg' : 'png'),
            'mimeType' => $mimeType,
            'imageBase64' => base64_encode($imageContents),
            'payment_status' => $savedSession['payment_status'],
            'payment_method' => $savedSession['payment_method'],
            'amount' => (int) $savedSession['amount'],
            'strip_desain' => $savedSession['strip_design'],
            'photo_count' => (int) $savedSession['photo_count'],
            'strip_path' => $savedSession['strip_path'],
            'created_at' => $savedSession['created_at'],
            'paid_at' => $savedSession['paid_at'],
        ], 'Gmail');
        if ($webhookError !== null) {
            respond(502, ['error' => 'Photo strip tersimpan, tetapi gagal mengirim data ke workflow Gmail: ' . $webhookError]);
        }
        respond(200, ['success' => true]);
    }

    respond(400, ['error' => 'Aksi tidak dikenal.']);
} catch (PDOException $error) {
    error_log('NakaStudio request error: ' . $error->getMessage());
    respond(500, ['error' => 'Data sesi gagal disimpan ke database. Periksa log PHP/MySQL.']);
} catch (Throwable $error) {
    error_log('NakaStudio unexpected error: ' . $error->getMessage());
    respond(500, ['error' => 'Terjadi kesalahan saat memproses sesi foto.']);
}
