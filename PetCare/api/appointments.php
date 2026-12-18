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

// Helper to save a notification in TiDB
function createNotification(PDO $pdo, int $targetUserId, string $title, string $message, string $type = 'booking'): void
{
    try {
        $stmt = $pdo->prepare("
            INSERT INTO notifications (user_id, title, message, type, is_read)
            VALUES (:uid, :title, :msg, :type, 0)
        ");
        $stmt->execute([
            ':uid'   => $targetUserId,
            ':title' => $title,
            ':msg'   => $message,
            ':type'  => $type,
        ]);
    } catch (PDOException $e) {
        error_log('Notification insert failed: ' . $e->getMessage());
    }
}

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

        $newApptId = (int)$pdo->lastInsertId();

        // Notify owner about the new booking
        $infoStmt = $pdo->prepare("
            SELECT p.name AS pet_name, s.title AS service_title
            FROM pets p, services s
            WHERE p.pet_id = :pid AND s.service_id = :sid
            LIMIT 1
        ");
        $infoStmt->execute([':pid' => $petId, ':sid' => (int)$input['service_id']]);
        $info = $infoStmt->fetch(PDO::FETCH_ASSOC);
        $petName = $info['pet_name'] ?? 'your pet';
        $svcName = $info['service_title'] ?? 'your appointment';

        if ($initialStatus === 'Confirmed') {
            createNotification(
                $pdo,
                $ownerId,
                "Booking {$bookingCode} Confirmed",
                "{$petName}'s {$svcName} on {$input['appointment_date']} has been scheduled and confirmed by the clinic.",
                'booking'
            );
        } else {
            createNotification(
                $pdo,
                $ownerId,
                "Booking {$bookingCode} Submitted",
                "{$petName}'s {$svcName} on {$input['appointment_date']} is pending clinic approval.",
                'booking'
            );
        }

        http_response_code(201);
        echo json_encode([
            'status'         => 'created',
            'appointment_id' => $newApptId,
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

        // Fetch appointment details to notify the pet owner
        $apptStmt = $pdo->prepare("
            SELECT a.owner_id, a.booking_code, a.appointment_date, a.start_time, p.name AS pet_name, s.title AS service_title
            FROM appointments a
            JOIN pets p ON a.pet_id = p.pet_id
            JOIN services s ON a.service_id = s.service_id
            WHERE a.appointment_id = :id
            LIMIT 1
        ");
        $apptStmt->execute([':id' => $apptId]);
        $appt = $apptStmt->fetch(PDO::FETCH_ASSOC);

        if ($appt) {
            $targetOwnerId = (int)$appt['owner_id'];
            $code          = $appt['booking_code'];
            $petName       = $appt['pet_name'];
            $svcName       = $appt['service_title'];
            $apptDate      = $appt['appointment_date'];

            if (!empty($input['status'])) {
                $newStatus = $input['status'];
                if ($newStatus === 'Confirmed') {
                    createNotification(
                        $pdo,
                        $targetOwnerId,
                        "Appointment {$code} Confirmed!",
                        "Good news! {$petName}'s {$svcName} on {$apptDate} has been approved and confirmed by the clinic.",
                        'booking'
                    );
                } elseif ($newStatus === 'Cancelled') {
                    createNotification(
                        $pdo,
                        $targetOwnerId,
                        "Appointment {$code} Cancelled",
                        "{$petName}'s {$svcName} on {$apptDate} was cancelled by the clinic. Please book another slot if needed.",
                        'booking'
                    );
                } elseif (in_array($newStatus, ['Arrived', 'In Exam', 'Completed'], true)) {
                    createNotification(
                        $pdo,
                        $targetOwnerId,
                        "Appointment {$code} Update: {$newStatus}",
                        "{$petName}'s {$svcName} status is now marked as {$newStatus}.",
                        'booking'
                    );
                }
            }

            if (!empty($input['payment_status']) && $input['payment_status'] === 'Paid') {
                createNotification(
                    $pdo,
                    $targetOwnerId,
                    "Payment Confirmed ({$code})",
                    "Your payment for {$petName}'s {$svcName} has been confirmed. You can now print your official receipt.",
                    'booking'
                );
            }
        }

        echo json_encode(['status' => 'updated']);
    } catch (PDOException $e) {
        http_response_code(500);
        echo json_encode(['error' => 'Failed to update appointment: ' . $e->getMessage()]);
    }
    exit;
}

http_response_code(405);
echo json_encode(['error' => 'Method not allowed']);
