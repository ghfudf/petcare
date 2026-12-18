<?php
require_once 'db.php';
session_start();

header('Content-Type: application/json');

if (empty($_SESSION['user'])) {
    http_response_code(401);
    echo json_encode(['error' => 'Unauthorized. Please log in again.']);
    exit;
}

$user   = $_SESSION['user'];
$userId = (int)$user['user_id'];
$role   = $user['role'];
$method = $_SERVER['REQUEST_METHOD'];

// --- GET APPOINTMENTS (Owners see only their own; Staff/Admin see all) ---
if ($method === 'GET') {
    try {
        $baseSql = "
            SELECT 
                a.appointment_id, a.booking_code, a.pet_id, a.owner_id, a.service_id,
                a.appointment_date, a.start_time, a.urgency, a.status,
                a.payment_status, a.owner_notes, a.estimated_total,
                p.name AS pet_name, p.breed AS pet_breed,
                u_owner.full_name AS owner_name,
                s.title AS service_title,
                COALESCE(u_staff.full_name, 'First Available') AS provider_name
            FROM appointments a
            JOIN pets p ON a.pet_id = p.pet_id
            JOIN users u_owner ON a.owner_id = u_owner.user_id
            JOIN services s ON a.service_id = s.service_id
            LEFT JOIN staff_profiles sp ON a.staff_id = sp.staff_id
            LEFT JOIN users u_staff ON sp.user_id = u_staff.user_id
        ";

        if ($role === 'owner') {
            $stmt = $pdo->prepare($baseSql . " WHERE a.owner_id = :uid ORDER BY a.appointment_date DESC, a.start_time ASC");
            $stmt->execute([':uid' => $userId]);
        } else {
            $stmt = $pdo->query($baseSql . " ORDER BY a.appointment_date DESC, a.start_time ASC");
        }

        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        // Extract [Preferred: ...] from owner_notes when staff_id is NULL
        foreach ($rows as &$row) {
            $notes = $row['owner_notes'] ?? '';
            if ($row['provider_name'] === 'First Available' && preg_match('/^\[Preferred:\s*([^\]]+)\]\s*(.*)$/s', $notes, $m)) {
                $row['provider_name'] = trim($m[1]);
                $row['owner_notes']   = trim($m[2]);
            }
        }

        echo json_encode(['status' => 'ok', 'data' => $rows]);
    } catch (PDOException $e) {
        http_response_code(500);
        echo json_encode(['error' => 'Failed to load appointments: ' . $e->getMessage()]);
    }
    exit;
}

// --- CREATE APPOINTMENT ---
if ($method === 'POST') {
    $input = json_decode(file_get_contents('php://input'), true);

    $required = ['pet_id', 'service_id', 'appointment_date', 'start_time', 'estimated_total'];
    foreach ($required as $field) {
        if (!isset($input[$field]) || $input[$field] === '') {
            http_response_code(400);
            echo json_encode(['error' => "Missing required field: $field"]);
            exit;
        }
    }

    // Owners can only book for themselves; staff/admin can specify an owner_id
    $ownerId = ($role === 'owner') ? $userId : (int)($input['owner_id'] ?? $userId);
    $petId   = (int)$input['pet_id'];

    // Verify pet belongs to owner when booked by a client
    if ($role === 'owner') {
        $petCheck = $pdo->prepare("SELECT owner_id FROM pets WHERE pet_id = :pid LIMIT 1");
        $petCheck->execute([':pid' => $petId]);
        if ((int)$petCheck->fetchColumn() !== $userId) {
            http_response_code(403);
            echo json_encode(['error' => 'Invalid pet selection for this account.']);
            exit;
        }
    }

    $allowedPaymentOnCreate = ['Unpaid', 'Deposit Paid ($20)'];
    $paymentStatus = in_array($input['payment_status'] ?? 'Unpaid', $allowedPaymentOnCreate, true)
        ? $input['payment_status']
        : 'Unpaid';

    $initialStatus = ($role !== 'owner' && !empty($input['status']) && $input['status'] === 'Confirmed')
        ? 'Confirmed'
        : 'Pending';

    $bookingCode = 'APT-' . random_int(1100, 9999);

    try {
        $stmt = $pdo->prepare("
            INSERT INTO appointments 
                (booking_code, pet_id, owner_id, service_id, staff_id, appointment_date, start_time, urgency, status, payment_status, symptoms, owner_notes, estimated_total)
            VALUES 
                (:code, :pet_id, :owner_id, :service_id, :staff_id, :appt_date, :start_time, :urgency, :status, :pstatus, :symptoms, :notes, :total)
        ");

        $stmt->execute([
            ':code'       => $bookingCode,
            ':pet_id'     => $petId,
            ':owner_id'   => $ownerId,
            ':service_id' => (int)$input['service_id'],
            ':staff_id'   => !empty($input['staff_id']) ? (int)$input['staff_id'] : null,
            ':appt_date'  => $input['appointment_date'],
            ':start_time' => $input['start_time'],
            ':urgency'    => in_array($input['urgency'] ?? 'Routine', ['Routine', 'Urgent'], true) ? $input['urgency'] : 'Routine',
            ':status'     => $initialStatus,
            ':pstatus'    => $paymentStatus,
            ':symptoms'   => json_encode($input['symptoms'] ?? []),
            ':notes'      => trim($input['owner_notes'] ?? ''),
            ':total'      => (float)$input['estimated_total'],
        ]);

        http_response_code(201);
        echo json_encode([
            'status'         => 'created',
            'appointment_id' => (int)$pdo->lastInsertId(),
            'booking_code'   => $bookingCode
        ]);
    } catch (PDOException $e) {
        http_response_code(409);
        echo json_encode(['error' => 'Time slot already booked or invalid reference: ' . $e->getMessage()]);
    }
    exit;
}

// --- UPDATE APPOINTMENT STATUS OR PAYMENT ---
if ($method === 'PATCH') {
    $input = json_decode(file_get_contents('php://input'), true);

    if (empty($input['appointment_id']) || (empty($input['status']) && empty($input['payment_status']))) {
        http_response_code(400);
        echo json_encode(['error' => 'Missing appointment_id or update fields']);
        exit;
    }

    $apptId = (int)$input['appointment_id'];

    // Owners may only cancel their own appointments
    if ($role === 'owner') {
        if (($input['status'] ?? '') !== 'Cancelled' || !empty($input['payment_status'])) {
            http_response_code(403);
            echo json_encode(['error' => 'Owners can only cancel their own appointments.']);
            exit;
        }

        try {
            $stmt = $pdo->prepare("UPDATE appointments SET status = 'Cancelled' WHERE appointment_id = :id AND owner_id = :uid");
            $stmt->execute([':id' => $apptId, ':uid' => $userId]);
            echo json_encode(['status' => 'updated']);
        } catch (PDOException $e) {
            http_response_code(500);
            echo json_encode(['error' => 'Failed to cancel appointment: ' . $e->getMessage()]);
        }
        exit;
    }

    // Staff/Admin updates
    $allowedStatuses = ['Pending', 'Confirmed', 'Arrived', 'In Exam', 'Completed', 'Cancelled'];
    $allowedPayments = ['Unpaid', 'Deposit Paid ($20)', 'Paid'];

    $fields = [];
    $params = [':id' => $apptId];

    if (!empty($input['status'])) {
        if (!in_array($input['status'], $allowedStatuses, true)) {
            http_response_code(400);
            echo json_encode(['error' => 'Invalid appointment status.']);
            exit;
        }
        $fields[] = "status = :status";
        $params[':status'] = $input['status'];
    }

    if (!empty($input['payment_status'])) {
        if (!in_array($input['payment_status'], $allowedPayments, true)) {
            http_response_code(400);
            echo json_encode(['error' => 'Invalid payment status.']);
            exit;
        }
        $fields[] = "payment_status = :pstatus";
        $params[':pstatus'] = $input['payment_status'];
    }

    try {
        $sql = "UPDATE appointments SET " . implode(', ', $fields) . " WHERE appointment_id = :id";
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        echo json_encode(['status' => 'updated']);
    } catch (PDOException $e) {
        http_response_code(500);
        echo json_encode(['error' => 'Failed to update appointment: ' . $e->getMessage()]);
    }
    exit;
}

http_response_code(405);
echo json_encode(['error' => 'Method not allowed']);
