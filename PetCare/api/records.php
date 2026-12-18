<?php
require_once 'db.php';
session_start();

if (empty($_SESSION['user'])) {
    http_response_code(401);
    echo json_encode(['error' => 'Unauthorized. Please log in again.']);
    exit;
}

if ($_SESSION['user']['role'] === 'owner') {
    http_response_code(403);
    echo json_encode(['error' => 'Staff or admin access required.']);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['error' => 'Method not allowed']);
    exit;
}

$input = json_decode(file_get_contents('php://input'), true);
if (!is_array($input)) {
    http_response_code(400);
    echo json_encode(['error' => 'Invalid JSON payload.']);
    exit;
}

$petId        = (int)($input['pet_id'] ?? 0);
$diagnosis    = trim($input['diagnosis'] ?? '');
$prescription = trim($input['prescription'] ?? '');
$weightRaw    = trim((string)($input['weight_kg'] ?? ''));
$vaccineName  = trim($input['vaccine_name'] ?? '');
$visitDate    = date('Y-m-d');

if (!$petId || !$diagnosis) {
    http_response_code(400);
    echo json_encode(['error' => 'pet_id and clinical notes are required.']);
    exit;
}

try {
    // Verify pet exists and fetch current weight
    $petStmt = $pdo->prepare("SELECT weight_kg FROM pets WHERE pet_id = :pid LIMIT 1");
    $petStmt->execute([':pid' => $petId]);
    $petRow = $petStmt->fetch();

    if (!$petRow) {
        http_response_code(404);
        echo json_encode(['error' => 'Pet record not found.']);
        exit;
    }

    $pdo->beginTransaction();

    // Ensure the logged-in admin/staff member has a staff_profiles row for foreign keys
    $userId    = (int)$_SESSION['user']['user_id'];
    $staffStmt = $pdo->prepare("SELECT staff_id FROM staff_profiles WHERE user_id = :uid LIMIT 1");
    $staffStmt->execute([':uid' => $userId]);
    $staffId = $staffStmt->fetchColumn();

    if (!$staffId) {
        $createStaff = $pdo->prepare("
            INSERT INTO staff_profiles (user_id, credentials, specialization, years_experience, bio, clinic_days, photo_url)
            VALUES (:uid, 'Clinic Staff', 'General Veterinary Care', 1, 'PetCare Clinic Team Member', 'Mon - Fri', '')
        ");
        $createStaff->execute([':uid' => $userId]);
        $staffId = (int)$pdo->lastInsertId();
    } else {
        $staffId = (int)$staffId;
    }

    // Parse first valid positive decimal from weight input (handles "12.5" and "12.5 kg")
    $weightVal = (float)$petRow['weight_kg'];
    if ($weightRaw !== '' && preg_match('/\d+(?:\.\d+)?/', $weightRaw, $m)) {
        $parsedWeight = (float)$m[0];
        if ($parsedWeight > 0) {
            $weightVal = $parsedWeight;
            $updPet = $pdo->prepare("UPDATE pets SET weight_kg = :w WHERE pet_id = :pid");
            $updPet->execute([':w' => $weightVal, ':pid' => $petId]);
        }
    }

    // Insert medical record
    $medStmt = $pdo->prepare("
        INSERT INTO medical_records (appointment_id, pet_id, staff_id, visit_date, recorded_weight_kg, temperature_c, diagnosis, prescription)
        VALUES (NULL, :pid, :sid, :vdate, :weight, NULL, :diag, :rx)
    ");
    $medStmt->execute([
        ':pid'    => $petId,
        ':sid'    => $staffId,
        ':vdate'  => $visitDate,
        ':weight' => $weightVal,
        ':diag'   => $diagnosis,
        ':rx'     => $prescription,
    ]);

    // Insert optional vaccination (defaults next due date to +1 year)
    if ($vaccineName !== '') {
        $nextDue = date('Y-m-d', strtotime('+1 year'));
        $vacStmt = $pdo->prepare("
            INSERT INTO vaccinations (pet_id, administered_by, vaccine_name, date_given, next_due_date, status, notes)
            VALUES (:pid, :sid, :vname, :given, :next_due, 'Completed', :notes)
        ");
        $vacStmt->execute([
            ':pid'      => $petId,
            ':sid'      => $staffId,
            ':vname'    => $vaccineName,
            ':given'    => $visitDate,
            ':next_due' => $nextDue,
            ':notes'    => 'Logged via Staff Portal',
        ]);
    }

    $pdo->commit();
    http_response_code(201);
    echo json_encode(['status' => 'created']);
} catch (PDOException $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    http_response_code(500);
    echo json_encode(['error' => 'Failed to save medical record: ' . $e->getMessage()]);
}
