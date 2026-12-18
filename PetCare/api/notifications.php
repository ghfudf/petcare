<?php
require_once 'db.php';
session_start();

header('Content-Type: application/json');

if (empty($_SESSION['user'])) {
    http_response_code(401);
    echo json_encode(['error' => 'Unauthorized. Please log in again.']);
    exit;
}

$userId = (int)$_SESSION['user']['user_id'];
$method = $_SERVER['REQUEST_METHOD'];

// --- GET USER NOTIFICATIONS ---
if ($method === 'GET') {
    try {
        $stmt = $pdo->prepare("
            SELECT notification_id, title, message, type, is_read, created_at
            FROM notifications
            WHERE user_id = :uid
            ORDER BY notification_id DESC
            LIMIT 50
        ");
        $stmt->execute([':uid' => $userId]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        echo json_encode(['status' => 'ok', 'data' => $rows]);
    } catch (PDOException $e) {
        http_response_code(500);
        echo json_encode(['error' => 'Failed to load notifications: ' . $e->getMessage()]);
    }
    exit;
}

// --- MARK AS READ ---
if ($method === 'PATCH') {
    $input = json_decode(file_get_contents('php://input'), true) ?: [];

    try {
        if (!empty($input['notification_id'])) {
            $stmt = $pdo->prepare("
                UPDATE notifications
                SET is_read = 1
                WHERE notification_id = :nid AND user_id = :uid
            ");
            $stmt->execute([
                ':nid' => (int)$input['notification_id'],
                ':uid' => $userId,
            ]);
        } else {
            $stmt = $pdo->prepare("
                UPDATE notifications
                SET is_read = 1
                WHERE user_id = :uid AND is_read = 0
            ");
            $stmt->execute([':uid' => $userId]);
        }

        echo json_encode(['status' => 'updated']);
    } catch (PDOException $e) {
        http_response_code(500);
        echo json_encode(['error' => 'Failed to update notifications: ' . $e->getMessage()]);
    }
    exit;
}

http_response_code(405);
echo json_encode(['error' => 'Method not allowed']);
