<?php
declare(strict_types=1);

session_start();
require_once dirname(__DIR__) . '/config/database.php';

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$action = $_GET['action'] ?? '';

if ($method === 'GET' && $action === 'me') {
    if (empty($_SESSION['user'])) {
        jsonResponse(401, ['message' => 'Belum login.']);
    }
    jsonResponse(200, ['user' => $_SESSION['user']]);
}

if ($method === 'POST' && $action === 'logout') {
    $_SESSION = [];
    if (ini_get('session.use_cookies')) {
        $params = session_get_cookie_params();
        setcookie(
            session_name(),
            '',
            time() - 42000,
            $params['path'],
            $params['domain'],
            $params['secure'],
            $params['httponly']
        );
    }
    session_destroy();
    jsonResponse(200, ['message' => 'Logout berhasil.']);
}

if ($method !== 'POST') {
    jsonResponse(405, ['message' => 'Method tidak diizinkan.']);
}

$raw = file_get_contents('php://input');
$input = json_decode($raw ?: '', true);
if (!is_array($input)) {
    $input = $_POST;
}

$manager = getMongoManager();
$usersNs = mongoNs('users');

if ($action === 'register') {
    $nikOrRm = trim((string)($input['nik_or_rm'] ?? ''));
    $name = trim((string)($input['name'] ?? ''));
    $password = (string)($input['password'] ?? '');

    if (mb_strlen($nikOrRm) < 5 || mb_strlen($name) < 3 || mb_strlen($password) < 6) {
        jsonResponse(400, ['message' => 'NIK/No. RM min 5 karakter, nama min 3, password min 6.']);
    }

    $query = new MongoDB\Driver\Query(
        ['nik_or_rm' => $nikOrRm, 'deleted_at' => null],
        ['limit' => 1]
    );
    $existing = $manager->executeQuery($usersNs, $query)->toArray();
    if (!empty($existing)) {
        jsonResponse(409, ['message' => 'NIK / No. RM sudah terdaftar.']);
    }

    $oid = new MongoDB\BSON\ObjectId();
    $hash = password_hash($password, PASSWORD_DEFAULT);
    $now = new MongoDB\BSON\UTCDateTime();

    $bulk = new MongoDB\Driver\BulkWrite();
    $bulk->insert([
        '_id' => $oid,
        'nik_or_rm' => $nikOrRm,
        'name' => $name,
        'password_hash' => $hash,
        'role' => 'patient',
        'deleted_at' => null,
        'created_at' => $now,
    ]);
    $manager->executeBulkWrite($usersNs, $bulk);

    $user = [
        'id' => (string)$oid,
        'nik_or_rm' => $nikOrRm,
        'name' => $name,
        'role' => 'patient',
    ];
    $_SESSION['user'] = $user;
    jsonResponse(201, ['message' => 'Registrasi berhasil.', 'user' => $user]);
}

if ($action === 'login') {
    $nikOrRm = trim((string)($input['nik_or_rm'] ?? ''));
    $password = (string)($input['password'] ?? '');

    if ($nikOrRm === '' || $password === '') {
        jsonResponse(400, ['message' => 'NIK/No. RM dan password wajib diisi.']);
    }

    $query = new MongoDB\Driver\Query(
        ['nik_or_rm' => $nikOrRm, 'deleted_at' => null],
        ['limit' => 1]
    );
    $docs = $manager->executeQuery($usersNs, $query)->toArray();
    $doc = $docs[0] ?? null;

    if (!$doc || !password_verify($password, (string)($doc->password_hash ?? ''))) {
        jsonResponse(401, ['message' => 'Kredensial tidak valid.']);
    }

    $user = [
        'id' => (string)$doc->_id,
        'nik_or_rm' => (string)$doc->nik_or_rm,
        'name' => (string)$doc->name,
        'role' => (string)$doc->role,
    ];
    $_SESSION['user'] = $user;
    jsonResponse(200, ['message' => 'Login berhasil.', 'user' => $user]);
}

jsonResponse(400, ['message' => 'Action tidak dikenal.']);
