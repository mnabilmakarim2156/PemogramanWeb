<?php
declare(strict_types=1);

session_start();
require_once dirname(__DIR__) . '/config/database.php';

function parseObjectId(string $id): ?MongoDB\BSON\ObjectId
{
    if (!preg_match('/^[a-f0-9]{24}$/i', $id)) {
        return null;
    }
    try {
        return new MongoDB\BSON\ObjectId($id);
    } catch (Throwable) {
        return null;
    }
}

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$manager = getMongoManager();
$ns = mongoNs('doctors');

if ($method === 'GET') {
    $query = new MongoDB\Driver\Query(
        ['deleted_at' => null],
        ['sort' => ['polyclinic' => 1, 'name' => 1]]
    );
    $docs = $manager->executeQuery($ns, $query)->toArray();

    $data = array_map(static function ($doc): array {
        return [
            'id' => (string)$doc->_id,
            'name' => (string)($doc->name ?? ''),
            'polyclinic' => (string)($doc->polyclinic ?? ''),
            'schedule_day' => (string)($doc->schedule_day ?? ''),
            'quota' => (int)($doc->quota ?? 0),
        ];
    }, $docs);

    jsonResponse(200, ['data' => $data]);
}

if (empty($_SESSION['user']) || ($_SESSION['user']['role'] ?? '') !== 'admin') {
    jsonResponse(403, ['message' => 'Akses khusus admin klinik.']);
}

$raw = file_get_contents('php://input');
$input = json_decode($raw ?: '', true);
if (!is_array($input)) {
    $input = $_POST;
}

if ($method === 'POST') {
    $name = trim((string)($input['name'] ?? ''));
    $polyclinic = trim((string)($input['polyclinic'] ?? ''));
    $scheduleDay = trim((string)($input['schedule_day'] ?? ''));
    $quota = filter_var($input['quota'] ?? 0, FILTER_VALIDATE_INT);

    if (mb_strlen($name) < 3 || mb_strlen($polyclinic) < 3 || $scheduleDay === '' || $quota === false || $quota < 1) {
        jsonResponse(400, ['message' => 'Nama dokter, poli, jadwal, dan kuota (>= 1) wajib valid.']);
    }

    $oid = new MongoDB\BSON\ObjectId();
    $bulk = new MongoDB\Driver\BulkWrite();
    $bulk->insert([
        '_id' => $oid,
        'name' => $name,
        'polyclinic' => $polyclinic,
        'schedule_day' => $scheduleDay,
        'quota' => (int)$quota,
        'deleted_at' => null,
        'created_at' => new MongoDB\BSON\UTCDateTime(),
    ]);
    $manager->executeBulkWrite($ns, $bulk);

    jsonResponse(201, ['message' => 'Jadwal dokter ditambahkan.', 'id' => (string)$oid]);
}

$rawId = trim((string)($_GET['id'] ?? ($input['id'] ?? '')));
$oid = parseObjectId($rawId);
if ($oid === null) {
    jsonResponse(400, ['message' => 'ID dokter tidak valid.']);
}

if ($method === 'PUT') {
    $query = new MongoDB\Driver\Query(['_id' => $oid, 'deleted_at' => null], ['limit' => 1]);
    $existing = $manager->executeQuery($ns, $query)->toArray()[0] ?? null;
    if (!$existing) {
        jsonResponse(404, ['message' => 'Dokter tidak ditemukan.']);
    }

    $name = trim((string)($input['name'] ?? ($existing->name ?? '')));
    $polyclinic = trim((string)($input['polyclinic'] ?? ($existing->polyclinic ?? '')));
    $scheduleDay = trim((string)($input['schedule_day'] ?? ($existing->schedule_day ?? '')));
    $quota = array_key_exists('quota', $input)
        ? filter_var($input['quota'], FILTER_VALIDATE_INT)
        : (int)($existing->quota ?? 0);

    if (mb_strlen($name) < 3 || mb_strlen($polyclinic) < 3 || $scheduleDay === '' || $quota === false || $quota < 1) {
        jsonResponse(400, ['message' => 'Data pembaruan dokter tidak valid.']);
    }

    $bulk = new MongoDB\Driver\BulkWrite();
    $bulk->update(
        ['_id' => $oid, 'deleted_at' => null],
        ['$set' => [
            'name' => $name,
            'polyclinic' => $polyclinic,
            'schedule_day' => $scheduleDay,
            'quota' => (int)$quota,
        ]]
    );
    $manager->executeBulkWrite($ns, $bulk);

    jsonResponse(200, ['message' => 'Jadwal dokter diperbarui.']);
}

if ($method === 'DELETE') {
    $bulk = new MongoDB\Driver\BulkWrite();
    $bulk->update(
        ['_id' => $oid, 'deleted_at' => null],
        ['$set' => ['deleted_at' => new MongoDB\BSON\UTCDateTime()]]
    );
    $result = $manager->executeBulkWrite($ns, $bulk);
    if ($result->getModifiedCount() === 0) {
        jsonResponse(404, ['message' => 'Dokter tidak ditemukan atau sudah diarsipkan.']);
    }
    jsonResponse(200, ['message' => 'Dokter diarsipkan (soft delete).']);
}

jsonResponse(405, ['message' => 'Method tidak diizinkan.']);
