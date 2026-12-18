<?php
require_once 'db.php';
session_start();

if (empty($_SESSION['user'])) {
    http_response_code(401);
    echo json_encode(['error' => 'Unauthorized. Please log in again.']);
    exit;
}

$user   = $_SESSION['user'];
$method = $_SERVER['REQUEST_METHOD'];

// --- GET PETS (Owner sees own pets; Staff/Admin sees all patients) ---
if ($method === 'GET') {
    try {
        if ($user['role'] === 'owner') {
            $stmt = $pdo->prepare("
                SELECT p.*, u.full_name AS owner_name, u.phone AS owner_phone
                FROM pets p
                JOIN users u ON p.owner_id = u.user_id
                WHERE p.owner_id = :owner_id
                ORDER BY p.pet_id DESC
            ");
            $stmt->execute([':owner_id' => (int)$user['user_id']]);
        } else {
            $stmt = $pdo->query("
                SELECT p.*, u.full_name AS owner_name, u.phone AS owner_phone
                FROM pets p
                JOIN users u ON p.owner_id = u.user_id
                ORDER BY p.pet_id DESC
            ");
        }

        $pets = $stmt->fetchAll();

        $vacStmt = $pdo->prepare("SELECT * FROM vaccinations WHERE pet_id = :pid ORDER BY date_given DESC");
        $medStmt = $pdo->prepare("
            SELECT m.*, COALESCE(u.full_name, 'Clinic Staff') AS vet_name
            FROM medical_records m
            LEFT JOIN staff_profiles sp ON m.staff_id = sp.staff_id
            LEFT JOIN users u ON sp.user_id = u.user_id
            WHERE m.pet_id = :pid
            ORDER BY m.visit_date DESC, m.record_id DESC
        ");

        foreach ($pets as &$pet) {
            $pid = (int)$pet['pet_id'];

            $vacStmt->execute([':pid' => $pid]);
            $pet['vaccines'] = $vacStmt->fetchAll();

            $medStmt->execute([':pid' => $pid]);
            $pet['history'] = $medStmt->fetchAll();
        }
        unset($pet);

        echo json_encode(['status' => 'ok', 'data' => $pets]);
    } catch (PDOException $e) {
        http_response_code(500);
        echo json_encode(['error' => 'Failed to load pets: ' . $e->getMessage()]);
    }
    exit;
}

// --- POST NEW PET ---
if ($method === 'POST') {
    $input = json_decode(file_get_contents('php://input'), true);
    if (!is_array($input)) {
        http_response_code(400);
        echo json_encode(['error' => 'Invalid JSON payload.']);
        exit;
    }

    $name      = trim($input['name'] ?? '');
    $species   = trim($input['species'] ?? 'Dog') ?: 'Dog';
    $breed     = trim($input['breed'] ?? '');
    $sex       = trim($input['sex'] ?? 'Female') ?: 'Female';
    $dob       = trim($input['date_of_birth'] ?? '');
    $weight    = isset($input['weight_kg']) ? (float)$input['weight_kg'] : 0;
    $microchip = !empty($input['microchip_id']) ? trim($input['microchip_id']) : null;
    $allergies = trim($input['allergies'] ?? '') ?: 'None';

    if (!$name || !$breed || !$dob) {
        http_response_code(400);
        echo json_encode(['error' => 'Pet name, breed, and date of birth are required.']);
        exit;
    }

    if ($weight < 0) {
        http_response_code(400);
        echo json_encode(['error' => 'Weight must be a valid positive number.']);
        exit;
    }

    try {
        $stmt = $pdo->prepare("
            INSERT INTO pets (owner_id, name, species, breed, sex, date_of_birth, weight_kg, microchip_id, allergies)
            VALUES (:owner_id, :name, :species, :breed, :sex, :dob, :weight, :microchip, :allergies)
        ");
        $stmt->execute([
            ':owner_id'  => (int)$user['user_id'],
            ':name'      => $name,
            ':species'   => $species,
            ':breed'     => $breed,
            ':sex'       => $sex,
            ':dob'       => $dob,
            ':weight'    => $weight,
            ':microchip' => $microchip,
            ':allergies' => $allergies,
        ]);

        http_response_code(201);
        echo json_encode(['status' => 'created', 'pet_id' => (int)$pdo->lastInsertId()]);
    } catch (PDOException $e) {
        http_response_code(500);
        echo json_encode(['error' => 'Database error while saving pet: ' . $e->getMessage()]);
    }
    exit;
}

http_response_code(405);
echo json_encode(['error' => 'Method not allowed']);
