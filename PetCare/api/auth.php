<?php
require_once 'db.php';
session_start();

header('Content-Type: application/json');

$action = $_GET['action'] ?? '';
$method = $_SERVER['REQUEST_METHOD'];

// --- CHECK CURRENT SESSION ---
if ($action === 'me' && $method === 'GET') {
    if (empty($_SESSION['user'])) {
        http_response_code(401);
        echo json_encode(['authenticated' => false]);
        exit;
    }
    echo json_encode(['authenticated' => true, 'user' => $_SESSION['user']]);
    exit;
}

// --- LOGOUT ---
if ($action === 'logout' && $method === 'POST') {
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
    echo json_encode(['status' => 'logged_out']);
    exit;
}

// --- REGISTER (First account becomes Master Admin; subsequent accounts are Pet Owners) ---
if ($action === 'register' && $method === 'POST') {
    $input = json_decode(file_get_contents('php://input'), true);

    $fullName = trim($input['full_name'] ?? '');
    $email    = strtolower(trim($input['email'] ?? ''));
    $phone    = trim($input['phone'] ?? '');
    $password = $input['password'] ?? '';

    if (!$fullName || !$email || !$phone || strlen($password) < 6) {
        http_response_code(400);
        echo json_encode(['error' => 'All fields are required and password must be at least 6 characters.']);
        exit;
    }

    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        http_response_code(400);
        echo json_encode(['error' => 'Please enter a valid email address.']);
        exit;
    }

    try {
        // Check if email already exists
        $check = $pdo->prepare("SELECT user_id FROM users WHERE email = :email LIMIT 1");
        $check->execute([':email' => $email]);
        if ($check->fetch()) {
            http_response_code(409);
            echo json_encode(['error' => 'An account with this email already exists.']);
            exit;
        }

        // Assign 'admin' if users table is empty, otherwise 'owner'
        $userCount = (int)$pdo->query("SELECT COUNT(*) FROM users")->fetchColumn();
        $role      = ($userCount === 0) ? 'admin' : 'owner';

        $hash = password_hash($password, PASSWORD_BCRYPT);

        $stmt = $pdo->prepare("
            INSERT INTO users (full_name, email, password_hash, phone, role)
            VALUES (:name, :email, :hash, :phone, :role)
        ");
        $stmt->execute([
            ':name'  => $fullName,
            ':email' => $email,
            ':hash'  => $hash,
            ':phone' => $phone,
            ':role'  => $role,
        ]);

        $userId = (int)$pdo->lastInsertId();
        session_regenerate_id(true);
        $_SESSION['user'] = [
            'user_id'   => $userId,
            'full_name' => $fullName,
            'email'     => $email,
            'phone'     => $phone,
            'role'      => $role,
        ];

        $redirect = ($role === 'owner') ? 'portal.html' : 'admin.html';

        http_response_code(201);
        echo json_encode([
            'status'   => 'registered',
            'user'     => $_SESSION['user'],
            'redirect' => $redirect,
        ]);
    } catch (PDOException $e) {
        http_response_code(500);
        echo json_encode(['error' => 'Registration failed: ' . $e->getMessage()]);
    }
    exit;
}

// --- LOGIN (Role-Based Routing) ---
if ($action === 'login' && $method === 'POST') {
    $input = json_decode(file_get_contents('php://input'), true);

    $email    = strtolower(trim($input['email'] ?? ''));
    $password = $input['password'] ?? '';

    if (!$email || !$password) {
        http_response_code(400);
        echo json_encode(['error' => 'Email and password are required.']);
        exit;
    }

    try {
        $stmt = $pdo->prepare("
            SELECT user_id, full_name, email, phone, password_hash, role, is_active
            FROM users
            WHERE email = :email
            LIMIT 1
        ");
        $stmt->execute([':email' => $email]);
        $user = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$user || !password_verify($password, $user['password_hash'])) {
            http_response_code(401);
            echo json_encode(['error' => 'Invalid email or password.']);
            exit;
        }

        if (!(int)$user['is_active']) {
            http_response_code(403);
            echo json_encode(['error' => 'This account has been deactivated.']);
            exit;
        }

        session_regenerate_id(true);
        $_SESSION['user'] = [
            'user_id'   => (int)$user['user_id'],
            'full_name' => $user['full_name'],
            'email'     => $user['email'],
            'phone'     => $user['phone'] ?? '',
            'role'      => $user['role'],
        ];

        $redirect = ($user['role'] === 'owner') ? 'portal.html' : 'admin.html';

        echo json_encode([
            'status'   => 'ok',
            'user'     => $_SESSION['user'],
            'redirect' => $redirect,
        ]);
    } catch (PDOException $e) {
        http_response_code(500);
        echo json_encode(['error' => 'Login failed: ' . $e->getMessage()]);
    }
    exit;
}

// --- UPDATE PROFILE (Full Name & Phone) ---
if ($action === 'update_profile' && $method === 'POST') {
    if (empty($_SESSION['user']['user_id'])) {
        http_response_code(401);
        echo json_encode(['error' => 'Not authenticated.']);
        exit;
    }

    $input = json_decode(file_get_contents('php://input'), true);
    $fullName = trim($input['full_name'] ?? '');
    $phone    = trim($input['phone'] ?? '');

    if ($fullName === '') {
        http_response_code(400);
        echo json_encode(['error' => 'Full name is required.']);
        exit;
    }

    try {
        $userId = (int)$_SESSION['user']['user_id'];

        $stmt = $pdo->prepare("
            UPDATE users
            SET full_name = :full_name, phone = :phone
            WHERE user_id = :user_id
        ");
        $stmt->execute([
            ':full_name' => $fullName,
            ':phone'     => $phone !== '' ? $phone : null,
            ':user_id'   => $userId,
        ]);

        $_SESSION['user']['full_name'] = $fullName;
        $_SESSION['user']['phone']     = $phone;

        echo json_encode([
            'status' => 'ok',
            'user'   => $_SESSION['user'],
        ]);
    } catch (PDOException $e) {
        http_response_code(500);
        echo json_encode(['error' => 'Failed to update profile: ' . $e->getMessage()]);
    }
    exit;
}

http_response_code(400);
echo json_encode(['error' => 'Invalid auth action or HTTP method.']);