\<?php
require_once 'db.php';
session_start();

$method = $_SERVER['REQUEST_METHOD'];

// --- PUBLIC READ (Used by index.html, portal.html, and admin.html) ---
if ($method === 'GET') {
    try {
        $onlyActive = isset($_GET['active']) && $_GET['active'] === '1';
        $sql = $onlyActive
            ? "SELECT * FROM services WHERE is_active = 1 ORDER BY service_id ASC"
            : "SELECT * FROM services ORDER BY service_id ASC";

        $stmt = $pdo->query($sql);
        $rows = $stmt->fetchAll();

        foreach ($rows as &$row) {
            $decoded = !empty($row['inclusions']) ? json_decode($row['inclusions'], true) : [];
            $row['inclusions'] = is_array($decoded) ? $decoded : [];
        }
        unset($row);

        echo json_encode(['status' => 'ok', 'data' => $rows]);
    } catch (PDOException $e) {
        http_response_code(500);
        echo json_encode(['error' => 'Failed to load services: ' . $e->getMessage()]);
    }
    exit;
}

// --- STAFF/ADMIN GUARD FOR WRITES ---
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

// --- CREATE SERVICE ---
if ($method === 'POST') {
    $input = json_decode(file_get_contents('php://input'), true);
    if (!is_array($input)) {
        http_response_code(400);
        echo json_encode(['error' => 'Invalid JSON payload.']);
        exit;
    }

    $title       = trim($input['title'] ?? '');
    $category    = trim($input['category'] ?? '');
    $description = trim($input['description'] ?? '');
    $inclusions  = is_array($input['inclusions'] ?? null) ? $input['inclusions'] : [];
    $duration    = (int)($input['duration_minutes'] ?? 30);
    $priceRaw    = $input['base_price'] ?? null;

    if ($title === '' || $category === '' || !is_numeric($priceRaw) || (float)$priceRaw < 0) {
        http_response_code(400);
        echo json_encode(['error' => 'Valid title, category, and non-negative base_price are required.']);
        exit;
    }

    if ($duration < 1) {
        $duration = 30;
    }

    try {
        $stmt = $pdo->prepare("
            INSERT INTO services (title, category, description, inclusions, duration_minutes, base_price, is_active)
            VALUES (:title, :category, :description, :inclusions, :duration, :price, 1)
        ");

        $stmt->execute([
            ':title'       => $title,
            ':category'    => $category,
            ':description' => $description,
            ':inclusions'  => json_encode($inclusions),
            ':duration'    => $duration,
            ':price'       => (float)$priceRaw,
        ]);

        http_response_code(201);
        echo json_encode(['status' => 'created', 'service_id' => (int)$pdo->lastInsertId()]);
    } catch (PDOException $e) {
        http_response_code(500);
        echo json_encode(['error' => 'Failed to create service: ' . $e->getMessage()]);
    }
    exit;
}

// --- UPDATE OR TOGGLE SERVICE ---
if ($method === 'PATCH') {
    $input = json_decode(file_get_contents('php://input'), true);
    if (!is_array($input)) {
        http_response_code(400);
        echo json_encode(['error' => 'Invalid JSON payload.']);
        exit;
    }

    $serviceId = (int)($input['service_id'] ?? 0);
    if (!$serviceId) {
        http_response_code(400);
        echo json_encode(['error' => 'Missing service_id']);
        exit;
    }

    try {
        // Toggle active status only
        if (isset($input['is_active']) && !isset($input['title'])) {
            $isActive = filter_var($input['is_active'], FILTER_VALIDATE_BOOLEAN) ? 1 : 0;
            $stmt = $pdo->prepare("UPDATE services SET is_active = :active WHERE service_id = :id");
            $stmt->execute([
                ':active' => $isActive,
                ':id'     => $serviceId,
            ]);
            echo json_encode(['status' => 'updated']);
            exit;
        }

        // Full edit
        $title    = trim($input['title'] ?? '');
        $category = trim($input['category'] ?? '');
        $duration = (int)($input['duration_minutes'] ?? 30);
        $priceRaw = $input['base_price'] ?? null;

        if ($title === '' || $category === '' || !is_numeric($priceRaw) || (float)$priceRaw < 0) {
            http_response_code(400);
            echo json_encode(['error' => 'Valid title, category, and non-negative base_price are required.']);
            exit;
        }

        if ($duration < 1) {
            $duration = 30;
        }

        $stmt = $pdo->prepare("
            UPDATE services
            SET title = :title, category = :category, duration_minutes = :duration, base_price = :price
            WHERE service_id = :id
        ");
        $stmt->execute([
            ':title'    => $title,
            ':category' => $category,
            ':duration' => $duration,
            ':price'    => (float)$priceRaw,
            ':id'       => $serviceId,
        ]);

        echo json_encode(['status' => 'updated']);
    } catch (PDOException $e) {
        http_response_code(500);
        echo json_encode(['error' => 'Failed to update service: ' . $e->getMessage()]);
    }
    exit;
}

http_response_code(405);
echo json_encode(['error' => 'Method not allowed']);
