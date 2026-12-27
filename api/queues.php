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

if (empty($_SESSION['user'])) {
    jsonResponse(401, ['message' => 'Silakan login terlebih dahulu.']);
}

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$user = $_SESSION['user'];
$isAdmin = (($user['role'] ?? '') === 'admin');
$manager = getMongoManager();

$regNs = mongoNs('registrations');
$usersNs = mongoNs('users');
$doctorsNs = mongoNs('doctors');

$raw = file_get_contents('php://input');
$input = json_decode($raw ?: '', true);
if (!is_array($input)) {
    $input = $_POST;
}

if ($method === 'GET') {
    $archived = (($_GET['archived'] ?? '0') === '1') && $isAdmin;
    $filter = ['deleted_at' => $archived ? ['$ne' => null] : null];

    if (!$isAdmin) {
        $filter['user_id'] = (string)$user['id'];
    }

    $query = new MongoDB\Driver\Query(
        $filter,
        ['sort' => ['visit_date' => -1, 'queue_number' => 1]]
    );
    $docs = $manager->executeQuery($regNs, $query)->toArray();

    // Ambil map user & doctor untuk melengkapi nama/poli
    $userMap = [];
    $doctorMap = [];

    $userOids = [];
    $doctorOids = [];
    foreach ($docs as $d) {
        $uOid = parseObjectId((string)($d->user_id ?? ''));
        if ($uOid !== null) {
            $userOids[(string)$uOid] = $uOid;
        }
        $docOid = parseObjectId((string)($d->doctor_id ?? ''));
        if ($docOid !== null) {
            $doctorOids[(string)$docOid] = $docOid;
        }
    }

    if (!empty($userOids)) {
        $uQuery = new MongoDB\Driver\Query(['_id' => ['$in' => array_values($userOids)]]);
        foreach ($manager->executeQuery($usersNs, $uQuery) as $u) {
            $userMap[(string)$u->_id] = [
                'name' => (string)($u->name ?? ''),
                'nik_or_rm' => (string)($u->nik_or_rm ?? ''),
            ];
        }
    }

    if (!empty($doctorOids)) {
        $dQuery = new MongoDB\Driver\Query(['_id' => ['$in' => array_values($doctorOids)]]);
        foreach ($manager->executeQuery($doctorsNs, $dQuery) as $doc) {
            $doctorMap[(string)$doc->_id] = [
                'name' => (string)($doc->name ?? ''),
                'polyclinic' => (string)($doc->polyclinic ?? ''),
            ];
        }
    }

    $rows = [];
    $summary = [
        'total' => 0,
        'waiting' => 0,
        'called' => 0,
        'done' => 0,
        'current_queue' => null,
    ];

    foreach ($docs as $d) {
        $uid = (string)($d->user_id ?? '');
        $did = (string)($d->doctor_id ?? '');
        $status = (string)($d->status ?? 'waiting');
        $qNum = (int)($d->queue_number ?? 0);

        $createdAtStr = null;
        if (($d->created_at ?? null) instanceof MongoDB\BSON\UTCDateTime) {
            $createdAtStr = $d->created_at->toDateTime()->format('Y-m-d H:i:s');
        }

        $deletedAtStr = null;
        if (($d->deleted_at ?? null) instanceof MongoDB\BSON\UTCDateTime) {
            $deletedAtStr = $d->deleted_at->toDateTime()->format('Y-m-d H:i:s');
        }

        $rows[] = [
            'id' => (string)$d->_id,
            'user_id' => $uid,
            'doctor_id' => $did,
            'visit_date' => (string)($d->visit_date ?? ''),
            'service_name' => (string)($d->service_name ?? ''),
            'queue_number' => $qNum,
            'status' => $status,
            'deleted_at' => $deletedAtStr,
            'created_at' => $createdAtStr,
            'patient_name' => $userMap[$uid]['name'] ?? '',
            'nik_or_rm' => $userMap[$uid]['nik_or_rm'] ?? '',
            'doctor_name' => $doctorMap[$did]['name'] ?? '',
            'polyclinic' => $doctorMap[$did]['polyclinic'] ?? '',
        ];

        $summary['total']++;
        if (isset($summary[$status])) {
            $summary[$status]++;
        }
        if ($status === 'called' && $summary['current_queue'] === null) {
            $summary['current_queue'] = $qNum;
        }
    }

    jsonResponse(200, ['data' => $rows, 'summary' => $summary]);
}

if ($method === 'POST') {
    $doctorIdRaw = trim((string)($input['doctor_id'] ?? ''));
    $doctorOid = parseObjectId($doctorIdRaw);
    $visitDate = trim((string)($input['visit_date'] ?? ''));
    $serviceName = trim((string)($input['service_name'] ?? ''));

    $dateValid = (bool)preg_match('/^\d{4}-\d{2}-\d{2}$/', $visitDate);
    if ($doctorOid === null || !$dateValid || mb_strlen($serviceName) < 3) {
        jsonResponse(400, ['message' => 'Dokter, tanggal (YYYY-MM-DD), dan layanan wajib valid.']);
    }

    $docQuery = new MongoDB\Driver\Query(['_id' => $doctorOid, 'deleted_at' => null], ['limit' => 1]);
    $doctor = $manager->executeQuery($doctorsNs, $docQuery)->toArray()[0] ?? null;
    if (!$doctor) {
        jsonResponse(404, ['message' => 'Jadwal dokter tidak ditemukan.']);
    }

    $qQuery = new MongoDB\Driver\Query(
        [
            'doctor_id' => (string)$doctorOid,
            'visit_date' => $visitDate,
            'deleted_at' => null,
        ],
        ['sort' => ['queue_number' => -1], 'limit' => 1]
    );
    $lastDoc = $manager->executeQuery($regNs, $qQuery)->toArray()[0] ?? null;
    $nextQueue = ($lastDoc ? (int)($lastDoc->queue_number ?? 0) : 0) + 1;

    $quota = (int)($doctor->quota ?? 0);
    if ($nextQueue > $quota) {
        jsonResponse(409, ['message' => 'Kuota antrean pada tanggal tersebut sudah penuh.']);
    }

    $oid = new MongoDB\BSON\ObjectId();
    $bulk = new MongoDB\Driver\BulkWrite();
    $bulk->insert([
        '_id' => $oid,
        'user_id' => (string)$user['id'],
        'doctor_id' => (string)$doctorOid,
        'visit_date' => $visitDate,
        'service_name' => $serviceName,
        'queue_number' => $nextQueue,
        'status' => 'waiting',
        'deleted_at' => null,
        'created_at' => new MongoDB\BSON\UTCDateTime(),
    ]);
    $manager->executeBulkWrite($regNs, $bulk);

    jsonResponse(201, [
        'message' => 'Pendaftaran berhasil.',
        'id' => (string)$oid,
        'queue_number' => $nextQueue,
    ]);
}

$rawId = trim((string)($_GET['id'] ?? ($input['id'] ?? '')));
$oid = parseObjectId($rawId);
if ($oid === null) {
    jsonResponse(400, ['message' => 'ID pendaftaran tidak valid.']);
}

if ($method === 'PUT') {
    $query = new MongoDB\Driver\Query(['_id' => $oid, 'deleted_at' => null], ['limit' => 1]);
    $existing = $manager->executeQuery($regNs, $query)->toArray()[0] ?? null;
    if (!$existing) {
        jsonResponse(404, ['message' => 'Data pendaftaran tidak ditemukan.']);
    }
    if (!$isAdmin && (string)($existing->user_id ?? '') !== (string)$user['id']) {
        jsonResponse(403, ['message' => 'Tidak berhak mengubah data ini.']);
    }

    $visitDate = trim((string)($input['visit_date'] ?? ($existing->visit_date ?? '')));
    $serviceName = trim((string)($input['service_name'] ?? ($existing->service_name ?? '')));
    $allowedStatus = ['waiting', 'called', 'done'];
    $status = (string)($existing->status ?? 'waiting');

    if ($isAdmin && isset($input['status']) && in_array($input['status'], $allowedStatus, true)) {
        $status = (string)$input['status'];
    }

    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $visitDate) || mb_strlen($serviceName) < 3) {
        jsonResponse(400, ['message' => 'Tanggal atau layanan tidak valid.']);
    }

    $bulk = new MongoDB\Driver\BulkWrite();
    $bulk->update(
        ['_id' => $oid, 'deleted_at' => null],
        ['$set' => [
            'visit_date' => $visitDate,
            'service_name' => $serviceName,
            'status' => $status,
        ]]
    );
    $manager->executeBulkWrite($regNs, $bulk);

    jsonResponse(200, ['message' => 'Data pendaftaran diperbarui.']);
}

if ($method === 'PATCH') {
    if (!$isAdmin) {
        jsonResponse(403, ['message' => 'Akses khusus admin untuk memulihkan arsip.']);
    }

    $bulk = new MongoDB\Driver\BulkWrite();
    $bulk->update(
        ['_id' => $oid, 'deleted_at' => ['$ne' => null]],
        ['$set' => ['deleted_at' => null]]
    );
    $result = $manager->executeBulkWrite($regNs, $bulk);
    if ($result->getModifiedCount() === 0) {
        jsonResponse(404, ['message' => 'Data arsip tidak ditemukan.']);
    }

    jsonResponse(200, ['message' => 'Data pendaftaran dipulihkan.']);
}

if ($method === 'DELETE') {
    $query = new MongoDB\Driver\Query(['_id' => $oid, 'deleted_at' => null], ['limit' => 1]);
    $existing = $manager->executeQuery($regNs, $query)->toArray()[0] ?? null;
    if (!$existing) {
        jsonResponse(404, ['message' => 'Data tidak ditemukan atau sudah diarsipkan.']);
    }
    if (!$isAdmin && (string)($existing->user_id ?? '') !== (string)$user['id']) {
        jsonResponse(403, ['message' => 'Tidak berhak membatalkan pendaftaran ini.']);
    }

    $bulk = new MongoDB\Driver\BulkWrite();
    $bulk->update(
        ['_id' => $oid, 'deleted_at' => null],
        ['$set' => ['deleted_at' => new MongoDB\BSON\UTCDateTime()]]
    );
    $manager->executeBulkWrite($regNs, $bulk);

    jsonResponse(200, ['message' => 'Pendaftaran dipindahkan ke arsip (soft delete).']);
}

jsonResponse(405, ['message' => 'Method tidak diizinkan.']);
