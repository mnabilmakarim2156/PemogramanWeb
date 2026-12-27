<?php
declare(strict_types=1);

function loadEnv(string $path): void
{
    if (!file_exists($path)) {
        return;
    }

    $lines = file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    foreach ($lines as $line) {
        $trimmed = trim($line);
        if ($trimmed === '' || str_starts_with($trimmed, '#')) {
            continue;
        }
        [$key, $value] = array_pad(explode('=', $trimmed, 2), 2, '');
        $key = trim($key);
        $value = trim($value, " \t\n\r\0\x0B\"'");
        if (!array_key_exists($key, $_ENV)) {
            $_ENV[$key] = $value;
            putenv("$key=$value");
        }
    }
}

function getMongoConfig(): array
{
    loadEnv(dirname(__DIR__) . '/.env');

    $uri = $_ENV['MONGODB_URI'] ?? getenv('MONGODB_URI') ?: 'mongodb://127.0.0.1:27017';
    $db = $_ENV['MONGODB_DB'] ?? getenv('MONGODB_DB') ?: 'klinik_sehat_plus';

    return [
        'uri' => (string)$uri,
        'db' => (string)$db,
    ];
}

function getMongoManager(): MongoDB\Driver\Manager
{
    static $manager = null;
    if ($manager instanceof MongoDB\Driver\Manager) {
        return $manager;
    }

    if (!class_exists(MongoDB\Driver\Manager::class)) {
        jsonResponse(500, [
            'message' => 'Ekstensi PHP mongodb belum aktif. Pasang php_mongodb.dll di D:\\PEMWEB\\php\\ext lalu aktifkan di php.ini.',
        ]);
    }

    $cfg = getMongoConfig();
    $manager = new MongoDB\Driver\Manager($cfg['uri']);

    return $manager;
}

function mongoNs(string $collection): string
{
    $cfg = getMongoConfig();
    return $cfg['db'] . '.' . $collection;
}

function jsonResponse(int $status, array $payload): void
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($payload, JSON_UNESCAPED_UNICODE);
    exit;
}
