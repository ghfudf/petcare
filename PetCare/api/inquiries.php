<?php
require_once 'db.php';
session_start();

$method = $_SERVER['REQUEST_METHOD'];

// --- PUBLIC SUBMIT ---
if ($method === 'POST') {
    $input = json_decode(file_get_contents('php://input'), true);
    if (!is_array($input)) {
        http_response_code(400);
        echo json_encode(['error' => 'Invalid JSON payload.']);
        exit;
    }

    $fullName = trim($input['full_name'] ?? '');
    $email    = strtolower(trim($input['email'] ?? ''));
    $subject  = trim($input['subject'] ?? '') ?: 'General Question';
    $message  = trim($input['message'] ?? '');

    if (!$fullName || !$email || !$message) {
        http_response_code(400);
        echo json_encode(['error' => 'Full name, email, and message are required.']);
        exit;
    }

    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        http_response_code(400);
        echo json_encode(['error' => 'Please enter a valid email address.']);
        exit;
    }

    try {
        $stmt = $pdo->prepare("
            INSERT INTO inquiries (full_name, email, subject, message, status)
            VALUES (:name, :email, :subject, :message, 'New')
        ");
        $stmt->execute([
            ':name'    => $fullName,
            ':email'   => $email,
            ':subject' => $subject,
            ':message' => $message,
        ]);

        http_response_code(201);
        echo json_encode(['status' => 'created', 'inquiry_id' => (int)$pdo->lastInsertId()]);
    } catch (PDOException $e) {
        http_response_code(500);
        echo json_encode(['error' => 'Failed to save inquiry: ' . $e->getMessage()]);
    }
    exit;
}

// --- STAFF/ADMIN READ & UPDATE ---
if (empty($_SESSION['user'])) {
    http_response_code(401);
    echo json_encode(['error' => 'Unauthorized. Please log in.']);
    exit;
}

if ($_SESSION['user']['role'] === 'owner') {
    http_response_code(403);
    echo json_encode(['error' => 'Staff or admin access required.']);
    exit;
}

if ($method === 'GET') {
    try {
        $stmt = $pdo->query("SELECT * FROM inquiries ORDER BY inquiry_id DESC");
        echo json_encode(['status' => 'ok', 'data' => $stmt->fetchAll()]);
    } catch (PDOException $e) {
        http_response_code(500);
        echo json_encode(['error' => 'Failed to load inquiries: ' . $e->getMessage()]);
    }
    exit;
}

if ($method === 'PATCH') {
    $input = json_decode(file_get_contents('php://input'), true);
    $inquiryId = (int)($input['inquiry_id'] ?? 0);
    $status    = trim($input['status'] ?? '');

    if (!$inquiryId || !$status) {
        http_response_code(400);
        echo json_encode(['error' => 'Missing inquiry_id or status.']);
        exit;
    }

    try {
        $stmt = $pdo->prepare("UPDATE inquiries SET status = :status WHERE inquiry_id = :id");
        $stmt->execute([
            ':status' => $status,
            ':id'     => $inquiryId,
        ]);
        echo json_encode(['status' => 'updated']);
    } catch (PDOException $e) {
        http_response_code(400);
        echo json_encode(['error' => 'Failed to update inquiry: ' . $e->getMessage()]);
    }
    exit;
}

http_response_code(405);
echo json_encode(['error' => 'Method not allowed']);
