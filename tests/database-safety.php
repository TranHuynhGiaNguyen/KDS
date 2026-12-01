<?php

/**
 * Database safety guard for KDS regression tests.
 */

function kdsTestFail(string $message): void
{
    $message = "[FAIL] Database safety: {$message}\n";

    if (PHP_SAPI === 'cli') {
        fwrite(STDERR, $message);
    } else {
        http_response_code(403);
        echo $message;
    }

    exit(1);
}

function kdsRequireTestEnvironment(): void
{
    $expectedDb = 'smartdine_kds_auth_test';

    if (PHP_SAPI !== 'cli') {
        kdsTestFail('CLI execution only.');
    }

    if ((int) ini_get('zend.assertions') !== 1) {
        kdsTestFail('PHP assertions must be enabled.');
    }

    if (!filter_var(
        ini_get('assert.exception'),
        FILTER_VALIDATE_BOOLEAN
    )) {
        kdsTestFail('Assertion exceptions must be enabled.');
    }

    $variables = [
        'DB_NAME',
        'WAREHOUSE_DB_NAME',
        'WAREHOUSE_AUTH_DB_NAME',
    ];

    foreach ($variables as $variable) {
        if (getenv($variable) !== $expectedDb) {
            kdsTestFail("Invalid environment: {$variable}");
        }
    }
}

function kdsRequireTestDatabase(): PDO
{
    kdsRequireTestEnvironment();

    require_once __DIR__ . '/../config/database.php';

    $expectedDb = 'smartdine_kds_auth_test';

    if (!defined('DB_NAME') || DB_NAME !== $expectedDb) {
        kdsTestFail('Invalid configured database.');
    }

    try {
        $pdo = getDbConnection();

        if (!$pdo instanceof PDO) {
            kdsTestFail('Database connection unavailable.');
        }

        $activeDb = (string) $pdo
            ->query('SELECT DATABASE()')
            ->fetchColumn();

        if ($activeDb !== $expectedDb) {
            kdsTestFail("Unexpected database: {$activeDb}");
        }

        return $pdo;
    } catch (Throwable $e) {
        kdsTestFail('Database verification failed.');
    }
}
function kdsRequireHttpTestDatabase(PDO $pdo): void
{
    kdsRequireTestEnvironment();

    $expected = 'smartdine_kds_auth_test';

    $row = $pdo->query(
        'SELECT DATABASE() AS db,
                @@hostname AS host,
                @@port AS port,
                @@datadir AS datadir'
    )->fetch(PDO::FETCH_ASSOC);

    if (!$row || $row['db'] !== $expected) {
        kdsTestFail('Invalid CLI database.');
    }

    $fingerprint = hash('sha256', json_encode($row));
    $token = bin2hex(random_bytes(32));
    $name = 'verify-db-' . bin2hex(random_bytes(16)) . '.php';
    $path = dirname(__DIR__) . DIRECTORY_SEPARATOR . $name;

    $source = <<<'PHP'
<?php
ini_set('display_errors', '0');

if (!in_array(
    $_SERVER['REMOTE_ADDR'] ?? '',
    ['127.0.0.1', '::1'],
    true
) || !hash_equals(
    '__TOKEN__',
    $_SERVER['HTTP_X_KDS_TEST_TOKEN'] ?? ''
)) {
    http_response_code(403);
    exit;
}

$expected = 'smartdine_kds_auth_test';

foreach ([
    'DB_NAME',
    'WAREHOUSE_DB_NAME',
    'WAREHOUSE_AUTH_DB_NAME'
] as $key) {
    if (getenv($key) !== $expected) {
        http_response_code(503);
        exit;
    }
}

require_once __DIR__ . '/config/database.php';

if (DB_NAME !== $expected) {
    http_response_code(503);
    exit;
}

try {
    $pdo = new PDO(
        'mysql:host=' . DB_HOST .
        ';port=' . DB_PORT .
        ';dbname=' . DB_NAME .
        ';charset=utf8mb4',
        DB_USER,
        DB_PASS,
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
    );

    $row = $pdo->query(
        'SELECT DATABASE() AS db,
                @@hostname AS host,
                @@port AS port,
                @@datadir AS datadir'
    )->fetch(PDO::FETCH_ASSOC);

    if (!$row || $row['db'] !== $expected) {
        http_response_code(503);
        exit;
    }

    header('Content-Type: application/json');
    header('Cache-Control: no-store');

    echo json_encode([
        'database' => $row['db'],
        'fingerprint' => hash('sha256', json_encode($row))
    ]);
} catch (Throwable $e) {
    http_response_code(503);
    exit;
}
PHP;

    $source = str_replace('__TOKEN__', $token, $source);

    $handle = @fopen($path, 'x');

    if ($handle === false) {
        kdsTestFail('Cannot create temporary HTTP probe.');
    }

    $error = null;

    try {
        $written = fwrite($handle, $source);

        fclose($handle);
        $handle = null;

        if ($written !== strlen($source)) {
            throw new RuntimeException('Incomplete HTTP probe.');
        }

        $ch = curl_init('http://localhost/KDS/' . $name);

        if ($ch === false) {
            throw new RuntimeException('Cannot initialize cURL.');
        }

        try {
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_CONNECTTIMEOUT => 5,
                CURLOPT_TIMEOUT => 10,
                CURLOPT_PROXY => '',
                CURLOPT_HTTPHEADER => [
                    'X-KDS-Test-Token: ' . $token
                ],
            ]);

            $body = curl_exec($ch);
            $status = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        } finally {
            curl_close($ch);
        }

        $result = is_string($body)
            ? json_decode($body, true)
            : null;

        if (
            $status !== 200 ||
            !is_array($result) ||
            ($result['database'] ?? '') !== $expected ||
            !hash_equals(
                $fingerprint,
                (string) ($result['fingerprint'] ?? '')
            )
        ) {
            throw new RuntimeException(
                'Apache database verification failed.'
            );
        }
    } catch (Throwable $e) {
        $error = $e->getMessage();
    } finally {
        if (is_resource($handle)) {
            fclose($handle);
        }

        if (is_file($path) && !@unlink($path)) {
            $error = 'Cannot remove temporary HTTP probe.';
        }
    }

    if ($error !== null) {
        kdsTestFail($error);
    }

    echo "[PASS] CLI and Apache test databases match.\n";
}
