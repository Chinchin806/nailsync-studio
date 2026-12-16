
dashboard.php
100%
<?php
function nailsync_start_session(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        return;
    }

    $scriptDir = str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/'));
    $cookiePath = ($scriptDir === '' || $scriptDir === '.') ? '/' : rtrim($scriptDir, '/') . '/';
    $isHttps = (
        (!empty($_SERVER['HTTPS']) && strtolower((string)$_SERVER['HTTPS']) !== 'off') ||
        (!empty($_SERVER['HTTP_X_FORWARDED_PROTO']) && strtolower((string)$_SERVER['HTTP_X_FORWARDED_PROTO']) === 'https')
    );

    ini_set('session.use_strict_mode', '1');
    ini_set('session.use_only_cookies', '1');

    session_set_cookie_params([
        'lifetime' => 0,
        'path'     => $cookiePath,
        'domain'   => '',
        'secure'   => $isHttps,
        'httponly' => true,
        'samesite' => 'Lax',
    ]);

    session_start();
}

nailsync_start_session();
require_once 'db.php';

if (!isset($_SESSION['user_id']) || (int)$_SESSION['user_id'] <= 0) {
    header("Location: nailsync.php");
    exit();
}

$user_id = (int)$_SESSION['user_id'];
$message = "";
$alert_class = "alert-success";

// Ensure optional profile & preference columns exist safely on clients
try {
    $pdo->exec("ALTER TABLE `clients` ADD COLUMN IF NOT EXISTS `province` VARCHAR(80) NOT NULL DEFAULT ''");
    $pdo->exec("ALTER TABLE `clients` ADD COLUMN IF NOT EXISTS `municipality` VARCHAR(80) NOT NULL DEFAULT ''");
    $pdo->exec("ALTER TABLE `clients` ADD COLUMN IF NOT EXISTS `allergies` TEXT NULL");
    $pdo->exec("ALTER TABLE `clients` ADD COLUMN IF NOT EXISTS `preferred_services` TEXT NULL");
} catch (PDOException $e) {
    // Ignore if already supported/present
}

// Ensure messages table, sender_type, and sender columns exist safely
try {
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS `messages` (
            `id` INT(11) NOT NULL AUTO_INCREMENT,
            `client_id` INT(11) NOT NULL,
            `sender_type` VARCHAR(20) NOT NULL DEFAULT 'client',
            `sender` VARCHAR(20) NOT NULL DEFAULT 'client',
            `message_text` TEXT NOT NULL,
            `sent_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (`id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");
} catch (PDOException $e) {
    // Ignore if already exists
}

try {
    $pdo->exec("ALTER TABLE `messages` ADD COLUMN IF NOT EXISTS `sender_type` VARCHAR(20) NOT NULL DEFAULT 'client'");
} catch (PDOException $e) {
    try {
        $chkCol = $pdo->query("SHOW COLUMNS FROM `messages` LIKE 'sender_type'");
        if ($chkCol && $chkCol->rowCount() === 0) {
            $pdo->exec("ALTER TABLE `messages` ADD COLUMN `sender_type` VARCHAR(20) NOT NULL DEFAULT 'client'");
        }
    } catch (PDOException $e2) {
        // Ignore if table/column cannot be altered
    }
}

try {
    $pdo->exec("ALTER TABLE `messages` ADD COLUMN IF NOT EXISTS `sender` VARCHAR(20) NOT NULL DEFAULT 'client'");
} catch (PDOException $e) {
    try {
        $chkSender = $pdo->query("SHOW COLUMNS FROM `messages` LIKE 'sender'");
        if ($chkSender && $chkSender->rowCount() === 0) {
            $pdo->exec("ALTER TABLE `messages` ADD COLUMN `sender` VARCHAR(20) NOT NULL DEFAULT 'client'");
        }
    } catch (PDOException $e2) {
        // Ignore if table/column cannot be altered
    }
}

// Ensure service_brochure table exists for admin-uploaded photo inspo, nail shapes, and editable prices
try {
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS `service_brochure` (
            `id` INT(11) NOT NULL AUTO_INCREMENT,
            `category` ENUM('Gel Manicure', 'Hard Gel Overlay / BIAB', 'Soft Gel Extensions') NOT NULL,
            `design_title` VARCHAR(150) NOT NULL,
            `nail_shape` VARCHAR(60) NOT NULL DEFAULT 'Almond',
            `description` TEXT DEFAULT NULL,
            `total_price` DECIMAL(10,2) NOT NULL DEFAULT 350.00,
            `deposit_deduction` DECIMAL(10,2) NOT NULL DEFAULT 150.00,
            `inspo_photo` VARCHAR(255) DEFAULT NULL,
            `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (`id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");
} catch (PDOException $e) {
    // Ignore if already exists
}

// Fetch logged-in client details without destroying session on transient DB hiccups
try {
    $stmtUser = $pdo->prepare("SELECT * FROM clients WHERE id = ? LIMIT 1");
    $stmtUser->execute([$user_id]);
    $client = $stmtUser->fetch(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    $client = false;
}

if (!$client) {
    $_SESSION = [];
    if (ini_get("session.use_cookies")) {
        $params = session_get_cookie_params();
        setcookie(
            session_name(),
            '',
            time() - 42000,
            $params["path"],
            $params["domain"],
            $params["secure"],
            $params["httponly"]
        );
    }
    session_destroy();
    header("Location: nailsync.php");
    exit();
}

// Handle profile update (Gmail / email is NOT editable)
if ($_SERVER["REQUEST_METHOD"] === "POST" && isset($_POST['action']) && $_POST['action'] === 'update_profile') {
    $firstname          = trim($_POST['firstname'] ?? '');
    $middlename         = trim($_POST['middlename'] ?? '');
    $surname            = trim($_POST['surname'] ?? '');
    $contact            = preg_replace('/\D/', '', trim($_POST['contact'] ?? ''));
    $province           = trim($_POST['province'] ?? '');
    $municipality       = trim($_POST['municipality'] ?? '');
    $barangay           = trim($_POST['barangay'] ?? '');
    $street             = trim($_POST['street'] ?? '');
    $allergies          = trim($_POST['allergies'] ?? '');
    $preferred_services = trim($_POST['preferred_services'] ?? '');
    $profile_pic        = $client['profile_pic'] ?: 'default.png';

    if (isset($_FILES['profile_pic']) && $_FILES['profile_pic']['error'] === UPLOAD_ERR_OK) {
        $fileTmpPath       = $_FILES['profile_pic']['tmp_name'];
        $fileName          = $_FILES['profile_pic']['name'];
        $fileExtension     = strtolower(pathinfo($fileName, PATHINFO_EXTENSION));
        $allowedExtensions = ['jpg', 'jpeg', 'png', 'gif', 'webp'];

        if (in_array($fileExtension, $allowedExtensions)) {
            $uploadFileDir = './uploads/';
            if (!is_dir($uploadFileDir)) {
                mkdir($uploadFileDir, 0755, true);
            }
            $newFileName = md5(time() . $user_id . $fileName) . '.' . $fileExtension;
            if (move_uploaded_file($fileTmpPath, $uploadFileDir . $newFileName)) {
                $profile_pic = $newFileName;
            }
        } else {
            $message = "Invalid image format. Allowed: JPG, JPEG, PNG, WEBP, GIF.";
            $alert_class = "alert-danger";
        }
    }

    if (empty($message)) {
        if ($firstname === '' || $surname === '') {
            $message = "First name and surname are required.";
            $alert_class = "alert-danger";
        } elseif (!preg_match('/^[0-9]{11}$/', $contact)) {
            $message = "Contact number must be 11 digits (numbers only).";
            $alert_class = "alert-danger";
        } else {
            $updateStmt = $pdo->prepare("
                UPDATE clients
                SET firstname = ?, middlename = ?, surname = ?, contact = ?,
                    province = ?, municipality = ?, barangay = ?, street = ?,
                    allergies = ?, preferred_services = ?, profile_pic = ?
                WHERE id = ?
            ");
            $ok = $updateStmt->execute([
                $firstname, $middlename, $surname, $contact,
                $province, $municipality, $barangay, $street,
                $allergies, $preferred_services, $profile_pic, $user_id
            ]);

            if ($ok) {
                $message = "Profile and preferences saved!";
                $alert_class = "alert-success";

                $stmtUser->execute([$user_id]);
                $client = $stmtUser->fetch(PDO::FETCH_ASSOC);
                $_SESSION['name'] = $client['firstname'];
                $_SESSION['profile_pic'] = $client['profile_pic'];
            } else {
                $message = "Could not update profile. Please try again.";
                $alert_class = "alert-danger";
            }
        }
    }
}

// Handle booking modal submission into appointments table
if ($_SERVER["REQUEST_METHOD"] === "POST" && isset($_POST['action']) && $_POST['action'] === 'create_booking') {
    $service            = trim($_POST['service'] ?? 'Gel Manicure');
    $appointment_date   = trim($_POST['appointment_date'] ?? '');
    $time_slot          = trim($_POST['time_slot'] ?? '');
    $nail_length        = trim($_POST['nail_length'] ?? 'Short (+₱0)');
    $nail_shape         = trim($_POST['nail_shape'] ?? 'Almond');
    $deposit_ref        = trim($_POST['deposit_ref'] ?? '');
    $brochure_photo_raw = basename(trim($_POST['brochure_inspo_photo'] ?? ''));
    $custom_total       = isset($_POST['custom_total_price']) && is_numeric($_POST['custom_total_price']) && (float)$_POST['custom_total_price'] > 0
        ? (float)$_POST['custom_total_price']
        : null;
    $deposit_amount     = isset($_POST['custom_deposit_deduction']) && is_numeric($_POST['custom_deposit_deduction']) && (float)$_POST['custom_deposit_deduction'] > 0
        ? (float)$_POST['custom_deposit_deduction']
        : 150.00;
    $ref_photo_name     = null;

    if ($brochure_photo_raw !== '' && file_exists('./uploads/brochure/' . $brochure_photo_raw)) {
        $dirInspo = './uploads/inspo/';
        if (!is_dir($dirInspo)) {
            mkdir($dirInspo, 0755, true);
        }
        $extBroch = strtolower(pathinfo($brochure_photo_raw, PATHINFO_EXTENSION));
        $copiedName = md5(time() . $user_id . $brochure_photo_raw) . '.' . $extBroch;
        if (copy('./uploads/brochure/' . $brochure_photo_raw, $dirInspo . $copiedName)) {
            $ref_photo_name = $copiedName;
        }
    }

    if (isset($_FILES['reference_photo']) && $_FILES['reference_photo']['error'] === UPLOAD_ERR_OK) {
        $tmpName = $_FILES['reference_photo']['tmp_name'];
        $origName = $_FILES['reference_photo']['name'];
        $ext = strtolower(pathinfo($origName, PATHINFO_EXTENSION));
        $allowedExt = ['jpg', 'jpeg', 'png', 'gif', 'webp'];
        if (in_array($ext, $allowedExt)) {
            $dir = './uploads/inspo/';
            if (!is_dir($dir)) {
                mkdir($dir, 0755, true);
            }
            $newPhoto = md5(time() . $user_id . $origName) . '.' . $ext;
            if (move_uploaded_file($tmpName, $dir . $newPhoto)) {
                $ref_photo_name = $newPhoto;
            }
        }
    }

    if ($custom_total !== null) {
        $estimated_price = $custom_total;
    } else {
        $basePrice = 350;
        if (stripos($service, 'Soft Gel') !== false) $basePrice = 550;
        elseif (stripos($service, 'BIAB') !== false || stripos($service, 'Builder') !== false) $basePrice = 500;
        elseif (stripos($service, 'Hard Gel') !== false) $basePrice = 550;
        elseif (stripos($service, 'Gel Manicure') !== false) $basePrice = 350;

        $lengthAddon = 0;
        if (strpos($nail_length, '+₱50') !== false) $lengthAddon = 50;
        elseif (stripos($nail_length, 'Medium') !== false) $lengthAddon = 100;
        elseif (stripos($nail_length, 'Long') !== false && stripos($nail_length, 'Extra') === false) $lengthAddon = 150;
        elseif (stripos($nail_length, 'Extra Long') !== false) $lengthAddon = 200;

        $estimated_price = $basePrice + $lengthAddon;
    }

    if ($appointment_date === '' || $time_slot === '' || $deposit_ref === '') {
        $message = "Please select a date, time slot, and enter your GCash reference number.";
        $alert_class = "alert-danger";
    } else {
        $insAppt = $pdo->prepare("
            INSERT INTO appointments
                (client_id, service, appointment_date, time_slot, nail_length, nail_shape, reference_photo, estimated_price, deposit_amount, deposit_ref, payment_status, status)
            VALUES
                (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'Pending Verification', 'Pending')
        ");
        $saved = $insAppt->execute([
            $user_id,
            $service,
            $appointment_date,
            $time_slot,
            $nail_length,
            $nail_shape,
            $ref_photo_name,
            $estimated_price,
            $deposit_amount,
            $deposit_ref
        ]);

        if ($saved) {
            $message = "Booking submitted! Your ₱" . number_format($deposit_amount, 2) . " deposit (Ref: {$deposit_ref}) is queued for verification.";
            $alert_class = "alert-success";
        } else {
            $message = "Could not save appointment. Please try again.";
            $alert_class = "alert-danger";
        }
    }
}

// Handle client sending a reply message
if ($_SERVER["REQUEST_METHOD"] === "POST" && isset($_POST['action']) && $_POST['action'] === 'client_send_message') {
    $message_text = trim($_POST['message_text'] ?? '');
    if ($message_text !== '') {
        try {
            $stmt = $pdo->prepare("INSERT INTO messages (client_id, sender_type, sender, message_text) VALUES (?, 'client', 'client', ?)");
            $stmt->execute([$user_id, $message_text]);
        } catch (PDOException $e) {
            $stmt = $pdo->prepare("INSERT INTO messages (client_id, sender_type, message_text) VALUES (?, 'client', ?)");
            $stmt->execute([$user_id, $message_text]);
        }
        session_write_close();
        header("Location: dashboard.php?tab=messages");
        exit();
    }
}

$activeTab = $_GET['tab'] ?? 'overview';
$allowedTabs = ['overview', 'rules', 'schedule', 'messages', 'profile', 'brochure'];
if (!in_array($activeTab, $allowedTabs)) {
    $activeTab = 'overview';
}

$fullName = trim(
    ($client['firstname'] ?? '') . ' ' .
    (!empty($client['middlename']) ? strtoupper(substr($client['middlename'], 0, 1)) . '. ' : '') .
    ($client['surname'] ?? '')
);

$avatarUrl = (!empty($client['profile_pic']) && $client['profile_pic'] !== 'default.png' && file_exists('./uploads/' . $client['profile_pic']))
    ? './uploads/' . htmlspecialchars($client['profile_pic'])
    : 'https://ui-avatars.com/api/?name=' . urlencode($fullName ?: 'Client') . '&background=ec4899&color=fff';

$hour = (int)date('G');
if ($hour < 12) {
    $greeting = "Good morning";
} elseif ($hour < 18) {
    $greeting = "Good afternoon";
} else {
    $greeting = "Good evening";
}

// Fetch messages
$messagesList = [];
try {
    $stmtMsgs = $pdo->prepare("SELECT * FROM messages WHERE client_id = ? ORDER BY id DESC");
    $stmtMsgs->execute([$user_id]);
    $messagesList = $stmtMsgs->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    $messagesList = [];
}
$unreadCount = count($messagesList);

// Fetch client appointments using client_id
$appointments = [];
$activeAppointmentsCount = 0;
try {
    $stmtAppts = $pdo->prepare("SELECT * FROM appointments WHERE client_id = ? ORDER BY id DESC");
    $stmtAppts->execute([$user_id]);
    $appointments = $stmtAppts->fetchAll(PDO::FETCH_ASSOC);
    foreach ($appointments as $appt) {
        $st = strtolower(trim($appt['status'] ?? 'pending'));
        if ($st !== 'cancelled' && $st !== 'rejected' && $st !== 'declined' && $st !== 'completed') {
            $activeAppointmentsCount++;
        }
    }
} catch (PDOException $e) {
    $appointments = [];
}

// Fetch booked slots across studio appointments for live calendar availability
$bookedSlotsByDate = [];
$clientApptsByDate = [];
try {
    $stmtAllSlots = $pdo->query("SELECT appointment_date, time_slot, status FROM appointments WHERE LOWER(TRIM(status)) NOT IN ('cancelled', 'rejected', 'declined')");
    foreach ($stmtAllSlots->fetchAll(PDO::FETCH_ASSOC) as $slotRow) {
        $dKey = trim($slotRow['appointment_date'] ?? '');
        $tKey = trim($slotRow['time_slot'] ?? '');
        if ($dKey !== '') {
            if (!isset($bookedSlotsByDate[$dKey])) {
                $bookedSlotsByDate[$dKey] = [];
            }
            if ($tKey !== '' && !in_array($tKey, $bookedSlotsByDate[$dKey], true)) {
                $bookedSlotsByDate[$dKey][] = $tKey;
            }
        }
    }
} catch (PDOException $e) {
    $bookedSlotsByDate = [];
}

foreach ($appointments as $appt) {
    $st = strtolower(trim($appt['status'] ?? 'pending'));
    if ($st === 'cancelled' || $st === 'rejected' || $st === 'declined') continue;
    $dKey = trim($appt['appointment_date'] ?? '');
    if ($dKey !== '') {
        $clientApptsByDate[$dKey][] = [
            'service'   => $appt['service'] ?? 'Nail Service',
            'time_slot' => $appt['time_slot'] ?? '',
            'status'    => $appt['status'] ?? 'Pending'
        ];
    }
}

// Fetch admin-managed brochure items grouped by category
$brochureByCategory = [
    'Gel Manicure' => [],
    'Hard Gel Overlay / BIAB' => [],
    'Soft Gel Extensions' => []
];
try {
    $stmtBrochure = $pdo->query("SELECT * FROM service_brochure ORDER BY id DESC");
    foreach ($stmtBrochure->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $cat = $row['category'] ?? 'Gel Manicure';
        if (isset($brochureByCategory[$cat])) {
            $brochureByCategory[$cat][] = $row;
        }
    }
} catch (PDOException $e) {
    // Keep empty arrays if table isn't initialized yet
}

// Default showcase designs
$defaultBrochureItems = [
    'Gel Manicure' => [],
    'Hard Gel Overlay / BIAB' => [],
    'Soft Gel Extensions' => [
        [
            'design_title' => 'Full Cover Soft Gel X Set',
            'nail_shape' => 'Coffin',
            'description' => 'Lightweight full-cover extensions shaped to your preferred length and look.',
            'total_price' => 550.00,
            'deposit_deduction' => 150.00,
            'inspo_photo' => null,
            'booking_service' => 'Soft Gel X'
        ],
        [
            'design_title' => 'Coquette / Chrome Extension Set',
            'nail_shape' => 'Stiletto',
            'description' => 'Full-cover extensions finished with pearl chrome, bows, or custom nail art.',
            'total_price' => 650.00,
            'deposit_deduction' => 150.00,
            'inspo_photo' => null,
            'booking_service' => 'Soft Gel X'
        ]
    ]
];

$signatureStyle = !empty($client['preferred_services'])
    ? trim(explode(',', $client['preferred_services'])[0])
    : 'Soft Gel X';

$loyaltyPoints = (int)($client['loyalty_points'] ?? 0);

$topLocation = trim(
    ($client['barangay'] ?? '') .
    (!empty($client['barangay']) && !empty($client['municipality']) ? ', ' : '') .
    ($client['municipality'] ?? '')
);
if ($topLocation === '') {
    $topLocation = 'Tacbuyan, Estancia';
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>NailSync - Client Dashboard</title>
    <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@300;400;500;600;700&display=swap" rel="stylesheet">
    <style>
        * { box-sizing: border-box; margin: 0; padding: 0; }
        body {
            font-family: 'Plus Jakarta Sans', sans-serif;
            min-height: 100vh;
            background-color: #120a10;
            color: #fff;
            position: relative;
        }
        .ambient-blob-1 { position: fixed; top: -15vh; left: -10vw; width: 50vw; height: 50vw; background: radial-gradient(circle, rgba(236, 72, 153, 0.35) 0%, rgba(140, 40, 70, 0) 70%); z-index: 0; border-radius: 50%; filter: blur(70px); pointer-events: none; }
        .ambient-blob-2 { position: fixed; bottom: -15vh; right: -10vw; width: 50vw; height: 50vw; background: radial-gradient(circle, rgba(244, 114, 182, 0.28) 0%, rgba(120, 20, 50, 0) 70%); z-index: 0; border-radius: 50%; filter: blur(70px); pointer-events: none; }

        .app-shell { position: relative; z-index: 1; display: flex; min-height: 100vh; }

        .left-sidebar {
            width: 240px;
            height: 100vh;
            position: sticky;
            top: 0;
            flex-shrink: 0;
            background: rgba(255, 255, 255, 0.04);
            border-right: 1px solid rgba(255, 255, 255, 0.1);
            backdrop-filter: blur(20px);
            display: flex;
            flex-direction: column;
            justify-content: space-between;
            padding: 18px 14px;
            overflow-y: auto;
        }
        .brand-logo {
            display: flex;
            align-items: center;
            gap: 10px;
            padding: 0 6px 14px 6px;
            font-size: 17px;
            font-weight: 700;
            color: #fff;
        }
        .brand-badge {
            width: 32px; height: 32px; border-radius: 10px;
            background: linear-gradient(135deg, #ec4899, #db2777);
            display: inline-flex; align-items: center; justify-content: center;
            font-weight: 700; font-size: 15px; box-shadow: 0 6px 16px rgba(236, 72, 153, 0.4);
            flex-shrink: 0;
        }
        .nav-list {
            display: flex;
            flex-direction: column;
            gap: 4px;
        }
        .nav-item {
            display: flex;
            align-items: center;
            gap: 10px;
            padding: 9px 12px;
            border-radius: 12px;
            color: rgba(255, 255, 255, 0.72);
            text-decoration: none;
            font-size: 13px;
            font-weight: 500;
            transition: 0.2s;
            background: transparent;
            border: none;
            width: 100%;
            text-align: left;
            cursor: pointer;
            font-family: 'Plus Jakarta Sans', sans-serif;
        }
        .nav-item:hover { background: rgba(255, 255, 255, 0.08); color: #fff; }
        .nav-item.active {
            background: rgba(236, 72, 153, 0.22);
            border: 1px solid rgba(244, 114, 182, 0.35);
            color: #fff; font-weight: 600;
        }
        .logout-link {
            display: flex;
            align-items: center;
            justify-content: center;
            gap: 8px;
            padding: 10px 12px;
            margin-top: 10px;
            border-radius: 12px;
            color: #fca5a5;
            text-decoration: none;
            font-size: 13px;
            font-weight: 600;
            background: rgba(239, 68, 68, 0.12);
            border: 1px solid rgba(248, 113, 113, 0.28);
            transition: 0.2s;
            flex-shrink: 0;
        }
        .logout-link:hover { background: rgba(239, 68, 68, 0.22); border-color: rgba(248, 113, 113, 0.45); color: #fecaca; }

        .main-workspace { flex: 1; display: flex; flex-direction: column; min-width: 0; }
        .top-bar {
            display: flex; align-items: center; justify-content: space-between; gap: 16px;
            padding: 18px 28px; border-bottom: 1px solid rgba(255, 255, 255, 0.08);
            background: rgba(255, 255, 255, 0.02);
        }
        .search-box { flex: 1; max-width: 440px; position: relative; }
        .search-box input {
            width: 100%; padding: 11px 16px 11px 38px; border-radius: 14px;
            background: rgba(255, 255, 255, 0.07); border: 1px solid rgba(255, 255, 255, 0.12);
            color: #fff; font-size: 13px; outline: none;
        }
        .search-box input::placeholder { color: rgba(255, 255, 255, 0.45); }
        .search-icon { position: absolute; left: 13px; top: 50%; transform: translateY(-50%); font-size: 13px; opacity: 0.7; }
        .location-pill {
            font-size: 12px; color: rgba(255, 255, 255, 0.78);
            background: rgba(255, 255, 255, 0.06); border: 1px solid rgba(255, 255, 255, 0.12);
            padding: 8px 14px; border-radius: 999px; white-space: nowrap;
        }

        .content-container {
            padding: 24px 28px;
            width: 100%;
            display: grid;
            grid-template-columns: minmax(0, 1fr) 330px;
            gap: 22px;
            align-items: start;
        }
        .content-container.full-width-tab {
            grid-template-columns: minmax(0, 1fr);
            width: 100%;
            max-width: none;
        }
        .content-container.full-width-tab .primary-column,
        .content-container.full-width-tab .glass-panel {
            width: 100%;
        }
        .content-container.full-width-tab .rule-item {
            font-size: 14.5px;
            line-height: 1.65;
            padding: 16px 20px;
        }
        .content-container.full-width-tab .rules-intro-copy {
            font-size: 14px;
            line-height: 1.65;
        }
        .primary-column { min-width: 0; }
        .right-calendar-rail { position: sticky; top: 20px; }

        .page-heading { font-size: 20px; font-weight: 700; margin-bottom: 16px; color: #fff; }

        .glass-panel {
            background: rgba(255, 255, 255, 0.06);
            border: 1px solid rgba(255, 255, 255, 0.12);
            border-radius: 24px; padding: 22px;
            backdrop-filter: blur(20px); margin-bottom: 20px;
        }

        .filter-pills-row {
            display: flex;
            align-items: center;
            gap: 8px;
            flex-wrap: wrap;
            margin-bottom: 14px;
        }
        .filter-pill-btn {
            background: rgba(255, 255, 255, 0.06);
            border: 1px solid rgba(255, 255, 255, 0.14);
            color: rgba(255, 255, 255, 0.78);
            border-radius: 999px;
            padding: 6px 14px;
            font-size: 11.5px;
            font-weight: 600;
            cursor: pointer;
            font-family: 'Plus Jakarta Sans', sans-serif;
            transition: 0.2s;
        }
        .filter-pill-btn:hover {
            background: rgba(255, 255, 255, 0.12);
            color: #fff;
        }
        .filter-pill-btn.active {
            background: linear-gradient(135deg, #ec4899, #db2777);
            border-color: transparent;
            color: #fff;
            box-shadow: 0 4px 12px rgba(236, 72, 153, 0.35);
        }
        .brochure-filter-bar {
            display: flex;
            flex-direction: column;
            gap: 10px;
            background: rgba(255, 255, 255, 0.03);
            border: 1px solid rgba(255, 255, 255, 0.09);
            border-radius: 16px;
            padding: 12px 14px;
            margin-bottom: 18px;
        }
        .brochure-filter-controls {
            display: grid;
            grid-template-columns: repeat(3, minmax(0, 1fr));
            gap: 10px;
        }
        .brochure-filter-group {
            display: flex;
            flex-direction: column;
            gap: 4px;
        }
        .brochure-filter-label {
            font-size: 10.5px;
            font-weight: 700;
            text-transform: uppercase;
            letter-spacing: 0.5px;
            color: #f9a8d4;
        }
        .brochure-filter-select {
            width: 100%;
            padding: 8px 12px;
            border-radius: 11px;
            background: rgba(255, 255, 255, 0.07);
            border: 1px solid rgba(255, 255, 255, 0.14);
            color: #fff;
            font-family: 'Plus Jakarta Sans', sans-serif;
            font-size: 12px;
            outline: none;
            cursor: pointer;
        }
        .brochure-filter-select option {
            background: #1c1019;
            color: #fff;
        }
        .brochure-filter-select:focus {
            border-color: rgba(244, 114, 182, 0.75);
        }
        .filter-empty-msg {
            display: none;
            font-size: 12.5px;
            color: rgba(255, 255, 255, 0.6);
            padding: 12px 14px;
            border-radius: 14px;
            background: rgba(255, 255, 255, 0.03);
            border: 1px dashed rgba(255, 255, 255, 0.14);
            text-align: center;
        }

        .rules-intro-box {
            background: rgba(236, 72, 153, 0.11);
            border: 1px solid rgba(244, 114, 182, 0.32);
            border-radius: 18px;
            padding: 16px 18px;
            margin-bottom: 18px;
            line-height: 1.55;
        }
        .rules-intro-title {
            font-size: 14.5px;
            font-weight: 700;
            color: #f9a8d4;
            margin-bottom: 6px;
        }
        .rules-intro-copy {
            font-size: 13px;
            color: rgba(255, 255, 255, 0.85);
        }
        .rules-list {
            list-style: none;
            display: flex;
            flex-direction: column;
            gap: 10px;
            margin-bottom: 18px;
        }
        .rule-item {
            background: rgba(255, 255, 255, 0.04);
            border: 1px solid rgba(255, 255, 255, 0.1);
            border-radius: 16px;
            padding: 13px 16px;
            font-size: 13px;
            line-height: 1.5;
            color: rgba(255, 255, 255, 0.88);
            display: flex;
            align-items: flex-start;
            gap: 10px;
        }
        .rule-bullet {
            color: #f472b6;
            font-weight: 700;
            flex-shrink: 0;
            margin-top: 1px;
        }
        .rule-highlight {
            color: #f9a8d4;
            font-weight: 700;
        }
        .rules-footer-callout {
            background: linear-gradient(135deg, rgba(236, 72, 153, 0.18), rgba(219, 39, 119, 0.08));
            border: 1px solid rgba(244, 114, 182, 0.42);
            border-radius: 18px;
            padding: 16px 18px;
            text-align: center;
        }
        .rules-footer-main {
            font-size: 13.5px;
            font-weight: 700;
            letter-spacing: 0.4px;
            color: #fff;
            text-transform: uppercase;
            margin-bottom: 4px;
        }
        .rules-footer-sub {
            font-size: 12.5px;
            color: #f9a8d4;
            font-weight: 600;
        }

        .calendar-panel { padding: 20px; margin-bottom: 0; }
        .cal-top {
            display: flex; align-items: center; justify-content: space-between;
            gap: 8px; margin-bottom: 10px;
        }
        .cal-badge {
            display: inline-flex; align-items: center; gap: 6px;
            font-size: 11px; font-weight: 700; letter-spacing: 0.5px;
            text-transform: uppercase; color: #f472b6;
        }
        .cal-live-dot {
            width: 7px; height: 7px; border-radius: 50%;
            background: #4ade80; box-shadow: 0 0 8px #4ade80;
        }
        .cal-today-btn {
            background: rgba(255, 255, 255, 0.08);
            border: 1px solid rgba(255, 255, 255, 0.14);
            color: #fff; border-radius: 999px; padding: 4px 10px;
            font-size: 11px; font-weight: 600; cursor: pointer;
            font-family: 'Plus Jakarta Sans', sans-serif;
        }
        .cal-today-btn:hover { background: rgba(236, 72, 153, 0.25); border-color: rgba(244, 114, 182, 0.45); }
        .cal-month-nav {
            display: flex; align-items: center; justify-content: space-between;
            margin-bottom: 12px;
        }
        .cal-month-title { font-size: 15px; font-weight: 700; color: #fff; }
        .cal-nav-btns { display: flex; gap: 6px; }
        .cal-nav-btn {
            width: 28px; height: 28px; border-radius: 9px;
            background: rgba(255, 255, 255, 0.07);
            border: 1px solid rgba(255, 255, 255, 0.12);
            color: #fff; font-size: 13px; cursor: pointer;
            display: inline-flex; align-items: center; justify-content: center;
        }
        .cal-nav-btn:hover { background: rgba(236, 72, 153, 0.28); }
        .cal-clock-bar {
            font-size: 11.5px; color: rgba(255, 255, 255, 0.68);
            background: rgba(255, 255, 255, 0.04);
            border: 1px solid rgba(255, 255, 255, 0.08);
            border-radius: 12px; padding: 8px 11px; margin-bottom: 10px;
            display: flex; justify-content: space-between; align-items: center; gap: 6px;
        }
        .cal-legend {
            display: flex; align-items: center; justify-content: space-between;
            gap: 8px; flex-wrap: wrap; font-size: 10.5px;
            color: rgba(255, 255, 255, 0.62); margin-bottom: 10px;
        }
        .cal-legend-item { display: inline-flex; align-items: center; gap: 5px; }
        .cal-legend-swatch {
            width: 8px; height: 8px; border-radius: 50%; display: inline-block;
        }
        .cal-weekdays {
            display: grid; grid-template-columns: repeat(7, 1fr);
            gap: 4px; text-align: center; margin-bottom: 6px;
        }
        .cal-weekday {
            font-size: 10.5px; font-weight: 700;
            color: rgba(255, 255, 255, 0.5); padding: 4px 0;
        }
        .cal-days-grid {
            display: grid; grid-template-columns: repeat(7, 1fr);
            gap: 4px;
        }
        .cal-day {
            aspect-ratio: 1 / 1;
            border-radius: 10px;
            background: rgba(255, 255, 255, 0.03);
            border: 1px solid transparent;
            color: rgba(255, 255, 255, 0.85);
            font-size: 12px; font-weight: 600;
            display: flex; flex-direction: column;
            align-items: center; justify-content: center;
            cursor: pointer; position: relative;
            font-family: 'Plus Jakarta Sans', sans-serif;
            transition: 0.15s;
        }
        .cal-day.empty { background: transparent; cursor: default; pointer-events: none; }
        .cal-day:hover:not(.empty) {
            background: rgba(255, 255, 255, 0.1);
            border-color: rgba(244, 114, 182, 0.35);
        }
        .cal-day.today {
            border-color: rgba(244, 114, 182, 0.7);
            color: #f9a8d4;
        }
        .cal-day.full-day {
            background: rgba(244, 63, 94, 0.16);
            border-color: rgba(251, 113, 133, 0.38);
            color: #fecdd3;
        }
        .cal-day.selected {
            background: linear-gradient(135deg, #ec4899, #db2777);
            color: #fff;
            border-color: transparent;
            box-shadow: 0 4px 12px rgba(236, 72, 153, 0.4);
        }
        .cal-event-dot {
            width: 5px; height: 5px; border-radius: 50%;
            background: #4ade80; margin-top: 2px;
        }
        .cal-event-dot.full { background: #fb7185; }
        .cal-day.selected .cal-event-dot { background: #fff; }
        .cal-detail-card {
            margin-top: 14px; padding-top: 14px;
            border-top: 1px solid rgba(255, 255, 255, 0.1);
        }
        .cal-selected-date { font-size: 13px; font-weight: 700; color: #fff; margin-bottom: 8px; }
        .cal-appt-pill {
            background: rgba(236, 72, 153, 0.15);
            border: 1px solid rgba(244, 114, 182, 0.3);
            border-radius: 12px; padding: 8px 10px; margin-bottom: 8px;
            font-size: 11.5px;
        }
        .cal-slot-chips {
            display: flex; flex-wrap: wrap; gap: 6px; margin-bottom: 10px;
        }
        .cal-slot-chip {
            font-size: 11px; font-weight: 600; padding: 5px 9px;
            border-radius: 9px; border: 1px solid rgba(74, 222, 128, 0.35);
            background: rgba(74, 222, 128, 0.12); color: #86efac;
            cursor: pointer; font-family: 'Plus Jakarta Sans', sans-serif;
        }
        .cal-slot-chip:hover { background: rgba(74, 222, 128, 0.24); }
        .cal-slot-chip.taken {
            border-color: rgba(248, 113, 113, 0.3);
            background: rgba(248, 113, 113, 0.12);
            color: #fca5a5; cursor: not-allowed; text-decoration: line-through;
        }

        .welcome-banner {
            display: flex; align-items: center; justify-content: space-between;
            gap: 16px; flex-wrap: wrap;
        }
        .welcome-banner h1 { font-size: 22px; font-weight: 700; color: #fff; margin-bottom: 4px; }
        .welcome-banner p { font-size: 13px; color: rgba(255, 255, 255, 0.65); }

        .stats-row {
            display: grid; grid-template-columns: repeat(3, minmax(0, 1fr));
            gap: 14px; margin-bottom: 20px;
        }
        .stat-card {
            background: rgba(255, 255, 255, 0.05);
            border: 1px solid rgba(255, 255, 255, 0.11);
            border-radius: 20px; padding: 16px 18px;
            display: flex; align-items: center; gap: 12px;
        }
        .stat-icon {
            width: 38px; height: 38px; border-radius: 12px;
            background: rgba(255, 255, 255, 0.08);
            display: inline-flex; align-items: center; justify-content: center;
            font-size: 15px; flex-shrink: 0;
        }
        .stat-value { font-size: 15px; font-weight: 700; color: #fff; margin-bottom: 2px; }
        .stat-label { font-size: 11.5px; color: rgba(255, 255, 255, 0.58); }

        .section-header-row { display: flex; align-items: center; justify-content: space-between; margin-bottom: 14px; gap: 12px; flex-wrap: wrap; }
        .section-header-row h2 { font-size: 16px; font-weight: 700; color: #fff; }
        .view-all-link { font-size: 12px; color: #f472b6; text-decoration: none; font-weight: 600; }
        .empty-subtext { font-size: 13px; color: rgba(255, 255, 255, 0.6); }
        .empty-subtext a { color: #f472b6; text-decoration: none; font-weight: 600; }

        .alert { font-size: 13px; padding: 12px 16px; border-radius: 14px; margin-bottom: 18px; }
        .alert-success { background: rgba(34, 197, 94, 0.18); border: 1px solid rgba(34, 197, 94, 0.35); color: #4ade80; }
        .alert-danger { background: rgba(239, 68, 68, 0.18); border: 1px solid rgba(239, 68, 68, 0.35); color: #f87171; }

        .brochure-category-block { margin-bottom: 22px; }
        .brochure-category-block:last-child { margin-bottom: 0; }
        .brochure-cat-header {
            display: flex; align-items: center; justify-content: space-between;
            margin-bottom: 12px; padding-bottom: 8px;
            border-bottom: 1px solid rgba(255, 255, 255, 0.08);
        }
        .brochure-cat-title {
            font-size: 12px; font-weight: 700; letter-spacing: 0.7px;
            text-transform: uppercase; color: #f472b6;
        }
        .brochure-cat-tag {
            font-size: 11px; color: rgba(255, 255, 255, 0.55);
        }
        .brochure-grid {
            display: grid; grid-template-columns: repeat(2, minmax(0, 1fr));
            gap: 14px;
        }
        .brochure-card {
            background: rgba(255, 255, 255, 0.04);
            border: 1px solid rgba(255, 255, 255, 0.1);
            border-radius: 18px; padding: 14px;
            display: flex; gap: 14px; align-items: flex-start;
        }
        .brochure-thumb {
            width: 82px; height: 82px; border-radius: 14px;
            background: rgba(236, 72, 153, 0.12);
            border: 1px solid rgba(244, 114, 182, 0.25);
            display: flex; align-items: center; justify-content: center;
            overflow: hidden; flex-shrink: 0; font-size: 24px;
            position: relative;
        }
        .brochure-thumb.has-photo {
            cursor: zoom-in;
            transition: transform 0.2s, border-color 0.2s;
        }
        .brochure-thumb.has-photo:hover {
            transform: scale(1.04);
            border-color: rgba(244, 114, 182, 0.7);
        }
        .brochure-thumb img { width: 100%; height: 100%; object-fit: cover; display: block; }
        .brochure-body { flex: 1; min-width: 0; }
        .brochure-top-line {
            display: flex; align-items: center; justify-content: space-between;
            gap: 8px; flex-wrap: wrap; margin-bottom: 4px;
        }
        .brochure-design-name { font-size: 14px; font-weight: 700; color: #fff; }
        .shape-chip {
            font-size: 11px; font-weight: 600; padding: 3px 10px;
            border-radius: 999px; background: rgba(236, 72, 153, 0.18);
            color: #f9a8d4; border: 1px solid rgba(244, 114, 182, 0.3);
        }
        .brochure-desc {
            font-size: 12px; color: rgba(255, 255, 255, 0.65);
            line-height: 1.45; margin-bottom: 8px;
        }
        .brochure-pricing-row {
            display: flex; align-items: center; justify-content: space-between;
            gap: 10px; flex-wrap: wrap;
        }
        .brochure-price-main { font-size: 14px; font-weight: 700; color: #f472b6; }
        .brochure-price-sub { font-size: 11px; color: #4ade80; }
        .select-design-btn {
            background: rgba(236, 72, 153, 0.2);
            border: 1px solid rgba(244, 114, 182, 0.4);
            color: #fff; border-radius: 10px; padding: 6px 12px;
            font-size: 11.5px; font-weight: 600; cursor: pointer;
            font-family: 'Plus Jakarta Sans', sans-serif; transition: 0.2s;
        }
        .select-design-btn:hover { background: rgba(236, 72, 153, 0.38); }

        .lightbox-overlay {
            display: none; position: fixed; top: 0; left: 0; width: 100vw; height: 100vh;
            background: rgba(8, 4, 10, 0.88); backdrop-filter: blur(16px);
            justify-content: center; align-items: center; z-index: 10000; padding: 20px;
        }
        .lightbox-card {
            background: #1b0d17;
            border: 1px solid rgba(244, 114, 182, 0.28);
            border-radius: 24px; padding: 20px; max-width: 560px; width: 100%;
            max-height: 92vh; overflow-y: auto; color: #fff;
            box-shadow: 0 30px 70px rgba(0, 0, 0, 0.75);
        }
        .lightbox-img-wrap {
            width: 100%; max-height: 62vh; border-radius: 16px;
            overflow: hidden; background: rgba(255, 255, 255, 0.04);
            display: flex; align-items: center; justify-content: center;
            margin-bottom: 14px;
        }
        .lightbox-img-wrap img {
            max-width: 100%; max-height: 62vh; width: auto; height: auto;
            object-fit: contain; display: block;
        }
        .lightbox-header {
            display: flex; align-items: center; justify-content: space-between;
            gap: 12px; margin-bottom: 6px;
        }
        .lightbox-title { font-size: 17px; font-weight: 700; color: #fff; }
        .lightbox-close {
            background: rgba(255, 255, 255, 0.08); border: 1px solid rgba(255, 255, 255, 0.16);
            color: #fff; border-radius: 10px; padding: 5px 11px; font-size: 12px;
            cursor: pointer; font-family: 'Plus Jakarta Sans', sans-serif;
        }
        .lightbox-meta {
            display: flex; align-items: center; justify-content: space-between;
            gap: 12px; flex-wrap: wrap; margin-top: 10px;
        }

        .brochure-lock-banner {
            display: none;
            align-items: center;
            gap: 12px;
            background: rgba(236, 72, 153, 0.14);
            border: 1px solid rgba(244, 114, 182, 0.38);
            border-radius: 16px;
            padding: 12px 14px;
            margin-bottom: 14px;
        }
        .brochure-lock-banner.active { display: flex; }
        .brochure-lock-thumb {
            width: 54px; height: 54px; border-radius: 12px;
            object-fit: cover; flex-shrink: 0;
            border: 1px solid rgba(244, 114, 182, 0.4);
            background: rgba(255, 255, 255, 0.06);
        }
        .brochure-lock-meta { flex: 1; min-width: 0; }
        .brochure-lock-title { font-size: 13.5px; font-weight: 700; color: #fff; }
        .brochure-lock-sub { font-size: 11.5px; color: #f9a8d4; margin-top: 2px; }

        .profile-banner {
            display: flex; align-items: center; gap: 18px;
            background: rgba(255, 255, 255, 0.04);
            border: 1px solid rgba(255, 255, 255, 0.1);
            border-radius: 18px; padding: 16px 20px; margin-bottom: 22px;
        }
        .profile-avatar {
            width: 72px; height: 72px; border-radius: 50%; object-fit: cover;
            border: 2px solid #ec4899; box-shadow: 0 6px 18px rgba(236, 72, 153, 0.35);
            flex-shrink: 0;
        }
        .profile-identity h2 { font-size: 16px; font-weight: 700; color: #fff; margin-bottom: 2px; }
        .profile-identity p { font-size: 12.5px; color: rgba(255, 255, 255, 0.65); margin-bottom: 8px; }
        .change-photo-btn {
            display: inline-flex; align-items: center; gap: 6px; padding: 6px 14px;
            border-radius: 999px; background: linear-gradient(135deg, #ec4899, #db2777);
            color: #fff; font-size: 11.5px; font-weight: 600; cursor: pointer;
            box-shadow: 0 4px 12px rgba(236, 72, 153, 0.35);
        }
        #profile_pic_input { display: none; }

        .sub-section-label {
            font-size: 10.5px; font-weight: 700; letter-spacing: 0.8px;
            text-transform: uppercase; color: #f472b6; margin: 18px 0 10px 0;
        }
        .grid-2 { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 14px; }
        .field-box { margin-bottom: 12px; }
        .field-box.hidden-for-brochure { display: none; }
        .field-box label { display: block; font-size: 12px; font-weight: 500; color: rgba(255, 255, 255, 0.82); margin-bottom: 6px; }
        .field-box input,
        .field-box select,
        .field-box textarea {
            width: 100%; padding: 12px 14px; border-radius: 14px;
            background: rgba(255, 255, 255, 0.06); border: 1px solid rgba(255, 255, 255, 0.12);
            color: #fff; font-family: 'Plus Jakarta Sans', sans-serif; font-size: 13px; outline: none;
            transition: 0.2s;
        }
        .field-box input[readonly] {
            background: rgba(255, 255, 255, 0.03);
            color: rgba(255, 255, 255, 0.55);
            cursor: not-allowed;
        }
        .field-box select option { background: #1c1019; color: #fff; }
        .field-box input::placeholder,
        .field-box textarea::placeholder { color: rgba(255, 255, 255, 0.4); }
        .field-box input:focus:not([readonly]),
        .field-box select:focus,
        .field-box textarea:focus {
            border-color: rgba(244, 114, 182, 0.75);
            background: rgba(255, 255, 255, 0.1);
        }
        .field-box textarea { min-height: 82px; resize: vertical; }
        .field-note { font-size: 11px; color: rgba(255, 255, 255, 0.48); margin-top: 5px; }

        .form-actions { display: flex; justify-content: flex-end; gap: 12px; margin-top: 16px; }
        .pink-btn {
            background: linear-gradient(135deg, #ec4899, #db2777);
            color: #fff; border: none; border-radius: 14px; padding: 11px 20px;
            font-size: 13px; font-weight: 600; cursor: pointer; text-decoration: none;
            display: inline-flex; align-items: center; justify-content: center; gap: 6px;
            box-shadow: 0 8px 18px rgba(236, 72, 153, 0.35); white-space: nowrap;
        }
        .pink-btn:hover { filter: brightness(1.08); }
        .pink-btn:disabled { opacity: 0.45; cursor: not-allowed; filter: none; }

        .reply-form { display: flex; gap: 12px; margin-bottom: 18px; }
        .reply-form input {
            flex: 1; padding: 12px 16px; border-radius: 14px;
            background: rgba(255, 255, 255, 0.08); border: 1px solid rgba(255, 255, 255, 0.14);
            color: #fff; font-size: 13.5px; outline: none;
        }
        .msg-card {
            background: rgba(255, 255, 255, 0.05); border: 1px solid rgba(255, 255, 255, 0.1);
            border-radius: 16px; padding: 14px 16px; margin-bottom: 10px;
        }
        .msg-card.reminder-card {
            background: rgba(236, 72, 153, 0.08);
            border-color: rgba(244, 114, 182, 0.28);
        }
        .msg-top { display: flex; justify-content: space-between; align-items: center; gap: 8px; flex-wrap: wrap; margin-bottom: 6px; }
        .msg-sender-group { display: flex; align-items: center; gap: 8px; flex-wrap: wrap; }
        .msg-sender { font-size: 12.5px; font-weight: 600; color: #f472b6; }
        .msg-badge {
            font-size: 10.5px; font-weight: 600; padding: 2px 9px;
            border-radius: 999px; background: rgba(255, 255, 255, 0.08);
            color: rgba(255, 255, 255, 0.78); border: 1px solid rgba(255, 255, 255, 0.14);
        }
        .msg-badge.reminder {
            background: rgba(236, 72, 153, 0.2);
            color: #f9a8d4; border-color: rgba(244, 114, 182, 0.35);
        }
        .msg-time { font-size: 11px; color: rgba(255, 255, 255, 0.5); }
        .msg-body { font-size: 13.5px; color: rgba(255, 255, 255, 0.9); line-height: 1.5; }
        .msg-meta-footer {
            display: flex; align-items: center; justify-content: space-between;
            gap: 10px; flex-wrap: wrap; margin-top: 10px; padding-top: 8px;
            border-top: 1px solid rgba(255, 255, 255, 0.08); font-size: 11.5px;
            color: rgba(255, 255, 255, 0.65);
        }
        .msg-action-link {
            font-size: 11.5px; font-weight: 600; color: #f472b6; text-decoration: none;
        }
        .msg-action-link:hover { text-decoration: underline; }

        .sched-item {
            background: rgba(255, 255, 255, 0.05); border: 1px solid rgba(255, 255, 255, 0.1);
            border-radius: 16px; padding: 14px 16px; margin-bottom: 10px;
            display: flex; justify-content: space-between; align-items: center; gap: 12px;
        }
        .sched-card-rich {
            background: rgba(255, 255, 255, 0.05); border: 1px solid rgba(255, 255, 255, 0.11);
            border-radius: 18px; padding: 16px 18px; margin-bottom: 12px;
        }
        .sched-card-top {
            display: flex; justify-content: space-between; align-items: flex-start;
            gap: 12px; flex-wrap: wrap; margin-bottom: 6px;
        }
        .sched-badges { display: flex; align-items: center; gap: 8px; flex-wrap: wrap; }
        .status-badge {
            font-size: 11.5px; font-weight: 600; padding: 5px 12px;
            border-radius: 999px; background: rgba(236, 72, 153, 0.2); color: #f9a8d4;
        }
        .payment-badge {
            font-size: 11px; font-weight: 600; padding: 5px 11px;
            border-radius: 999px; background: rgba(250, 204, 21, 0.14);
            border: 1px solid rgba(250, 204, 21, 0.32); color: #fde047;
        }
        .payment-badge.verified {
            background: rgba(74, 222, 128, 0.15);
            border-color: rgba(74, 222, 128, 0.35); color: #86efac;
        }
        .payment-breakdown-grid {
            display: grid; grid-template-columns: repeat(3, minmax(0, 1fr));
            gap: 10px; margin-top: 12px; padding-top: 12px;
            border-top: 1px solid rgba(255, 255, 255, 0.08);
        }
        .pay-box {
            background: rgba(255, 255, 255, 0.03);
            border: 1px solid rgba(255, 255, 255, 0.08);
            border-radius: 12px; padding: 10px 12px;
        }
        .pay-box-label { font-size: 10.5px; color: rgba(255, 255, 255, 0.56); margin-bottom: 3px; }
        .pay-box-val { font-size: 13.5px; font-weight: 700; color: #fff; }
        .pay-box-val.pink { color: #f472b6; }
        .pay-box-val.green { color: #4ade80; }

        .modal-overlay {
            display: none; position: fixed; top: 0; left: 0; width: 100vw; height: 100vh;
            background: rgba(10, 5, 12, 0.78); backdrop-filter: blur(15px);
            justify-content: center; align-items: center; z-index: 9999; padding: 20px;
        }
        .modal-card {
            background: #1a0c16;
            border: 1px solid rgba(255, 255, 255, 0.16);
            border-radius: 26px; padding: 28px; width: 540px; max-width: 100%;
            max-height: 90vh; overflow-y: auto; color: #fff;
            box-shadow: 0 30px 60px rgba(0, 0, 0, 0.65);
        }
        .modal-title { font-size: 20px; font-weight: 700; color: #f472b6; margin-bottom: 18px; }
        .slot-row { display: grid; grid-template-columns: repeat(3, 1fr); gap: 10px; }
        .slot-pill {
            padding: 10px; border-radius: 12px; text-align: center; font-size: 12.5px; font-weight: 600;
            background: rgba(255, 255, 255, 0.06); border: 1px solid rgba(255, 255, 255, 0.14);
            color: rgba(255, 255, 255, 0.85); cursor: pointer; transition: 0.2s;
        }
        .slot-pill:hover, .slot-pill.selected {
            background: rgba(236, 72, 153, 0.25); border-color: #ec4899; color: #f9a8d4;
        }
        .estimate-panel {
            background: rgba(236, 72, 153, 0.1); border: 1px solid rgba(244, 114, 182, 0.28);
            border-radius: 16px; padding: 14px 18px; margin: 14px 0;
            display: flex; justify-content: space-between; align-items: center; gap: 12px;
        }
        .estimate-amount { font-size: 20px; font-weight: 700; color: #f472b6; }
        .deposit-note {
            background: rgba(255, 255, 255, 0.05); border: 1px solid rgba(255, 255, 255, 0.1);
            border-radius: 14px; padding: 12px 14px; font-size: 12px;
            color: rgba(255, 255, 255, 0.75); line-height: 1.5; margin-bottom: 12px;
        }
        .modal-footer { display: flex; justify-content: flex-end; gap: 10px; margin-top: 16px; }
        .btn-ghost {
            background: rgba(255, 255, 255, 0.08); border: 1px solid rgba(255, 255, 255, 0.16);
            color: #fff; border-radius: 14px; padding: 11px 18px; font-size: 13px; cursor: pointer;
        }

        @media (max-width: 1120px) {
            .content-container { grid-template-columns: minmax(0, 1fr); }
            .right-calendar-rail { position: static; }
        }
        @media (max-width: 860px) {
            .stats-row { grid-template-columns: 1fr; }
        }
        @media (max-width: 768px) {
            .app-shell { flex-direction: column; }
            .left-sidebar {
                width: 100%;
                height: auto;
                position: static;
                border-right: none;
                border-bottom: 1px solid rgba(255, 255, 255, 0.1);
            }
            .grid-2, .brochure-grid, .slot-row, .payment-breakdown-grid, .brochure-filter-controls { grid-template-columns: 1fr; }
            .top-bar { flex-wrap: wrap; }
        }
    </style>
</head>
<body>
    <div class="ambient-blob-1"></div>
    <div class="ambient-blob-2"></div>

    <div class="app-shell">
        <aside class="left-sidebar">
            <div>
                <div class="brand-logo">
                    <span class="brand-badge">N</span>
                    <span>NailSync</span>
                </div>
                <nav class="nav-list">
                    <a href="dashboard.php?tab=overview" class="nav-item <?php echo $activeTab === 'overview' ? 'active' : ''; ?>">
                        <span>▤</span><span>Dashboard</span>
                    </a>
                    <a href="dashboard.php?tab=rules" class="nav-item <?php echo $activeTab === 'rules' ? 'active' : ''; ?>">
                        <span>📋</span><span>Rules and Regulations</span>
                    </a>
                    <a href="dashboard.php?tab=schedule" class="nav-item <?php echo $activeTab === 'schedule' ? 'active' : ''; ?>">
                        <span>🗓</span><span>My Schedule</span>
                    </a>
                    <a href="dashboard.php?tab=messages" class="nav-item <?php echo $activeTab === 'messages' ? 'active' : ''; ?>">
                        <span>💬</span><span>Messages (<?php echo $unreadCount; ?>)</span>
                    </a>
                    <a href="dashboard.php?tab=profile" class="nav-item <?php echo $activeTab === 'profile' ? 'active' : ''; ?>">
                        <span>👤</span><span>Profile</span>
                    </a>
                    <a href="dashboard.php?tab=brochure" class="nav-item <?php echo $activeTab === 'brochure' ? 'active' : ''; ?>">
                        <span>📖</span><span>Brochure</span>
                    </a>
                </nav>
            </div>

            <a href="logout.php" class="logout-link">
                <span>⏻</span><span>Log Out</span>
            </a>
        </aside>

        <div class="main-workspace">
            <header class="top-bar">
                <div class="search-box">
                    <span class="search-icon">🔍</span>
                    <input type="text" id="dashboardSearch" placeholder="Search services or bookings..." onkeyup="filterContent()">
                </div>
                <div class="location-pill">📍 <?php echo htmlspecialchars($topLocation); ?></div>
            </header>

            <main class="content-container <?php echo $activeTab === 'rules' ? 'full-width-tab' : ''; ?>">
                <div class="primary-column">
                    <?php if ($message !== ""): ?>
                        <div class="alert <?php echo htmlspecialchars($alert_class); ?>"><?php echo htmlspecialchars($message); ?></div>
                    <?php endif; ?>

                    <?php if ($activeTab === 'rules'): ?>
                        <h1 class="page-heading">Rules and Regulations</h1>

                        <section class="glass-panel">
                            <div class="rules-intro-box">
                                <div class="rules-intro-title">Studio Awareness, Boundaries &amp; Expectations</div>
                                <p class="rules-intro-copy">
                                    Please review our studio guidelines before booking or arriving for your session. Take note that this is a <strong>HOME-BASED service</strong>—<strong>PLEASE MANAGE YOUR EXPECTATIONS</strong>. As a home-based nail tech with limited daily slots, <strong>LATE, CANCELLATION &amp; RESCHEDULING</strong> significantly affect our schedules.
                                </p>
                            </div>

                            <ul class="rules-list">
                                <li class="rule-item searchable-item">
                                    <span class="rule-bullet">•</span>
                                    <div>A <span class="rule-highlight">non-refundable ₱150 downpayment</span> is required to confirm your booking and will be deducted from your final bill.</div>
                                </li>
                                <li class="rule-item searchable-item">
                                    <span class="rule-bullet">•</span>
                                    <div><span class="rule-highlight">No downpayment</span> means your appointment will not be secured.</div>
                                </li>
                                <li class="rule-item searchable-item">
                                    <span class="rule-bullet">•</span>
                                    <div><span class="rule-highlight">Rebooking</span> can only be done within <span class="rule-highlight">24 hours</span> of booking time. Otherwise, the first downpayment will be forfeited. A <span class="rule-highlight">reminder</span> will also be sent <span class="rule-highlight">a day before</span> your appointment to ensure and remind you of your schedule, preparation, and arrival time.</div>
                                </li>
                                <li class="rule-item searchable-item">
                                    <span class="rule-bullet">•</span>
                                    <div>Downpayments are <span class="rule-highlight">NON-REFUNDABLE</span> for cancellations.</div>
                                </li>
                                <li class="rule-item searchable-item">
                                    <span class="rule-bullet">•</span>
                                    <div>There will be a corresponding <span class="rule-highlight">₱100 fee</span> if client is <span class="rule-highlight">20 minutes late</span> (as this impacts subsequent appointments).</div>
                                </li>
                                <li class="rule-item searchable-item">
                                    <span class="rule-bullet">•</span>
                                    <div>Appointments will be considered <span class="rule-highlight">CANCELLED</span> for no-shows after <span class="rule-highlight">one hour</span>.</div>
                                </li>
                                <li class="rule-item searchable-item">
                                    <span class="rule-bullet">•</span>
                                    <div>To ensure a smooth and timely service, please <span class="rule-highlight">eat and use toilet</span> before your appointment to avoid delays.</div>
                                </li>
                                <li class="rule-item searchable-item">
                                    <span class="rule-bullet">•</span>
                                    <div>Nail extension procedures can take <span class="rule-highlight">2–5 hours</span> depending on the desired length and design. Please allocate sufficient time. <span class="rule-highlight">DO NOT RUSH THE PROCESS</span>—beautiful nails take time and care.</div>
                                </li>
                            </ul>

                            <div class="rules-footer-callout">
                                <div class="rules-footer-main">NAIL EXTENSIONS AREN'T ESSENTIAL,</div>
                                <div class="rules-footer-sub">IF YOU DESIRE THEM, ENSURE YOU CAN PAY FOR THEM.</div>
                            </div>
                        </section>

                    <?php elseif ($activeTab === 'profile'): ?>
                        <h1 class="page-heading">Client Profile &amp; Preferences</h1>

                        <section class="glass-panel">
                            <form method="POST" action="dashboard.php?tab=profile" enctype="multipart/form-data">
                                <input type="hidden" name="action" value="update_profile">

                                <div class="profile-banner">
                                    <img id="avatarPreview" src="<?php echo $avatarUrl; ?>" alt="Profile Photo" class="profile-avatar">
                                    <div class="profile-identity">
                                        <h2><?php echo htmlspecialchars($fullName ?: 'Client'); ?></h2>
                                        <p><?php echo htmlspecialchars($client['email'] ?? ''); ?></p>
                                        <label for="profile_pic_input" class="change-photo-btn">📷 Change Profile Photo</label>
                                        <input type="file" id="profile_pic_input" name="profile_pic" accept="image/*" onchange="previewAvatar(event)">
                                    </div>
                                </div>

                                <div class="sub-section-label">Personal Details</div>
                                <div class="grid-2">
                                    <div class="field-box">
                                        <label for="firstname">First Name</label>
                                        <input type="text" id="firstname" name="firstname" value="<?php echo htmlspecialchars($client['firstname'] ?? ''); ?>" required>
                                    </div>
                                    <div class="field-box">
                                        <label for="middlename">Middle Name (Optional)</label>
                                        <input type="text" id="middlename" name="middlename" value="<?php echo htmlspecialchars($client['middlename'] ?? ''); ?>">
                                    </div>
                                    <div class="field-box">
                                        <label for="surname">Surname</label>
                                        <input type="text" id="surname" name="surname" value="<?php echo htmlspecialchars($client['surname'] ?? ''); ?>" required>
                                    </div>
                                    <div class="field-box">
                                        <label for="contact">Contact Number (11 Digits)</label>
                                        <input
                                            type="text"
                                            id="contact"
                                            name="contact"
                                            value="<?php echo htmlspecialchars($client['contact'] ?? ''); ?>"
                                            inputmode="numeric"
                                            pattern="[0-9]{11}"
                                            maxlength="11"
                                            oninput="sanitizeDigits(this)"
                                            onpaste="handleDigitPaste(event)"
                                            required
                                        >
                                        <div class="field-note">Numbers only, 11 digits (e.g. 09XXXXXXXXX).</div>
                                    </div>
                                </div>

                                <div class="field-box">
                                    <label for="gmail_readonly">Gmail Account (Cannot be changed)</label>
                                    <input type="email" id="gmail_readonly" value="<?php echo htmlspecialchars($client['email'] ?? ''); ?>" readonly>
                                    <div class="field-note">Your Gmail account cannot be changed.</div>
                                </div>

                                <div class="sub-section-label">Address</div>
                                <div class="grid-2">
                                    <div class="field-box">
                                        <label for="province">Province</label>
                                        <input type="text" id="province" name="province" list="province-list" value="<?php echo htmlspecialchars($client['province'] ?? ''); ?>" placeholder="e.g. Iloilo">
                                    </div>
                                    <div class="field-box">
                                        <label for="municipality">Municipality</label>
                                        <input type="text" id="municipality" name="municipality" list="municipality-list" value="<?php echo htmlspecialchars($client['municipality'] ?? ''); ?>" placeholder="e.g. Estancia">
                                    </div>
                                    <div class="field-box">
                                        <label for="barangay">Barangay</label>
                                        <input type="text" id="barangay" name="barangay" list="barangay-list" value="<?php echo htmlspecialchars($client['barangay'] ?? ''); ?>" placeholder="e.g. Tacbuyan">
                                    </div>
                                    <div class="field-box">
                                        <label for="street">Street / Purok</label>
                                        <input type="text" id="street" name="street" value="<?php echo htmlspecialchars($client['street'] ?? ''); ?>" placeholder="e.g. Purok 1, Icecreaman Plaza">
                                    </div>
                                </div>

                                <datalist id="province-list">
                                    <option value="Iloilo">
                                    <option value="Capiz">
                                    <option value="Aklan">
                                    <option value="Antique">
                                    <option value="Guimaras">
                                    <option value="Negros Occidental">
                                    <option value="Masbate">
                                </datalist>
                                <datalist id="municipality-list">
                                    <option value="Estancia">
                                    <option value="Balasan">
                                    <option value="Carles">
                                    <option value="Batad">
                                    <option value="San Dionisio">
                                    <option value="Sara">
                                    <option value="Ajuy">
                                    <option value="Concepcion">
                                    <option value="Lemery">
                                    <option value="Iloilo City">
                                </datalist>
                                <datalist id="barangay-list">
                                    <option value="Botongon">
                                    <option value="Lumbia">
                                    <option value="Poblacion Zone 1">
                                    <option value="Poblacion Zone II">
                                    <option value="Poblacion Zone III">
                                    <option value="Tacbuyan">
                                    <option value="Tanza">
                                </datalist>

                                <div class="sub-section-label">Client Preferences (Allergies &amp; Preferred Services)</div>
                                <div class="grid-2">
                                    <div class="field-box">
                                        <label for="allergies">Allergies / Sensitivities</label>
                                        <textarea id="allergies" name="allergies" placeholder="e.g. Gel/acrylic sensitivity, fragrance allergy, acetone irritation, or None"><?php echo htmlspecialchars($client['allergies'] ?? ''); ?></textarea>
                                    </div>
                                    <div class="field-box">
                                        <label for="preferred_services">Preferred Services (e.g. Soft Gel X, Hard Gel Overlay, BIAB Overlay, Gel Manicure)</label>
                                        <textarea id="preferred_services" name="preferred_services" placeholder="e.g. Soft Gel X, Hard Gel Overlay, BIAB Overlay, Gel Manicure"><?php echo htmlspecialchars($client['preferred_services'] ?? ''); ?></textarea>
                                    </div>
                                </div>

                                <div class="form-actions">
                                    <button type="submit" class="pink-btn">Save Profile &amp; Preferences</button>
                                </div>
                            </form>
                        </section>

                    <?php elseif ($activeTab === 'schedule'): ?>
                        <h1 class="page-heading">My Schedule</h1>
                        <section class="glass-panel">
                            <div class="section-header-row">
                                <h2>Appointments &amp; Payment Breakdown</h2>
                            </div>

                            <?php if (empty($appointments)): ?>
                                <p class="empty-subtext">No appointments booked yet.</p>
                            <?php else: ?>
                                <div class="filter-pills-row" id="scheduleStatusFilters">
                                    <button type="button" class="filter-pill-btn active" onclick="filterAppointmentsByStatus('all', this)">All</button>
                                    <button type="button" class="filter-pill-btn" onclick="filterAppointmentsByStatus('pending', this)">Pending</button>
                                    <button type="button" class="filter-pill-btn" onclick="filterAppointmentsByStatus('confirmed', this)">Confirmed</button>
                                    <button type="button" class="filter-pill-btn" onclick="filterAppointmentsByStatus('completed', this)">Completed</button>
                                    <button type="button" class="filter-pill-btn" onclick="filterAppointmentsByStatus('cancelled', this)">Cancelled</button>
                                </div>

                                <div id="appointmentsList">
                                    <?php foreach ($appointments as $appt): ?>
                                        <?php
                                            $estTotal = isset($appt['estimated_price']) && is_numeric($appt['estimated_price'])
                                                ? (float)$appt['estimated_price']
                                                : 350.00;
                                            $depPaid = isset($appt['deposit_amount']) && is_numeric($appt['deposit_amount'])
                                                ? (float)$appt['deposit_amount']
                                                : 150.00;
                                            $remBal = max(0, $estTotal - $depPaid);
                                            $payStatus = trim($appt['payment_status'] ?? 'Pending Verification');
                                            $isVerified = stripos($payStatus, 'verified') !== false && stripos($payStatus, 'pending') === false;
                                            $apptStatusNorm = strtolower(trim($appt['status'] ?? 'pending'));
                                        ?>
                                        <div class="sched-card-rich searchable-item appointment-filter-card" data-status="<?php echo htmlspecialchars($apptStatusNorm); ?>">
                                            <div class="sched-card-top">
                                                <div>
                                                    <div style="font-weight: 700; font-size: 14.5px; color: #fff;"><?php echo htmlspecialchars($appt['service'] ?? 'Nail Service'); ?></div>
                                                    <div style="font-size: 12px; color: rgba(255,255,255,0.65); margin-top: 2px;">
                                                        <?php echo htmlspecialchars(($appt['appointment_date'] ?? '') . ' • ' . ($appt['time_slot'] ?? '') . ' • ' . ($appt['nail_shape'] ?? '') . (!empty($appt['nail_length']) ? ' • ' . $appt['nail_length'] : '') . ' • Ref: ' . ($appt['deposit_ref'] ?? '')); ?>
                                                    </div>
                                                </div>
                                                <div class="sched-badges">
                                                    <span class="payment-badge <?php echo $isVerified ? 'verified' : ''; ?>">
                                                        <?php echo htmlspecialchars($payStatus); ?>
                                                    </span>
                                                    <span class="status-badge"><?php echo htmlspecialchars($appt['status'] ?? 'Pending'); ?></span>
                                                </div>
                                            </div>

                                            <div class="payment-breakdown-grid">
                                                <div class="pay-box">
                                                    <div class="pay-box-label">Estimated Total</div>
                                                    <div class="pay-box-val pink">₱<?php echo number_format($estTotal, 2); ?></div>
                                                </div>
                                                <div class="pay-box">
                                                    <div class="pay-box-label">Deposit Paid</div>
                                                    <div class="pay-box-val">₱<?php echo number_format($depPaid, 2); ?></div>
                                                </div>
                                                <div class="pay-box">
                                                    <div class="pay-box-label">Remaining Studio Balance</div>
                                                    <div class="pay-box-val green">₱<?php echo number_format($remBal, 2); ?></div>
                                                </div>
                                            </div>
                                        </div>
                                    <?php endforeach; ?>
                                </div>
                                <div id="appointmentsFilterEmpty" class="filter-empty-msg">No appointments match the selected status filter.</div>
                            <?php endif; ?>
                        </section>

                    <?php elseif ($activeTab === 'messages'): ?>
                        <h1 class="page-heading">Messages &amp; Automated Reminders</h1>
                        <section class="glass-panel">
                            <form method="POST" action="dashboard.php?tab=messages" class="reply-form">
                                <input type="hidden" name="action" value="client_send_message">
                                <input type="text" name="message_text" placeholder="Write a reply to NailSync..." required>
                                <button type="submit" class="pink-btn">Send Reply</button>
                            </form>

                            <?php if (empty($messagesList)): ?>
                                <p class="empty-subtext">No messages yet.</p>
                            <?php else: ?>
                                <div class="filter-pills-row" id="messageTypeFilters">
                                    <button type="button" class="filter-pill-btn active" onclick="filterMessagesByType('all', this)">All</button>
                                    <button type="button" class="filter-pill-btn" onclick="filterMessagesByType('reminder', this)">Automated Reminders</button>
                                    <button type="button" class="filter-pill-btn" onclick="filterMessagesByType('reply', this)">Studio Replies</button>
                                </div>

                                <div id="messagesListContainer">
                                    <?php foreach ($messagesList as $msg): ?>
                                        <?php
                                            $rawText = (string)($msg['message_text'] ?? '');
                                            $rawSenderType = strtolower(trim((string)($msg['sender_type'] ?? '')));
                                            $rawSender     = strtolower(trim((string)($msg['sender'] ?? '')));
                                            $isAdminOrSystem = in_array($rawSenderType, ['admin', 'system', 'automated'], true)
                                                            || in_array($rawSender, ['admin', 'system', 'automated'], true);
                                            $isReminder = (
                                                $rawSenderType === 'system' ||
                                                $rawSender === 'system' ||
                                                stripos($rawText, 'reminder') !== false ||
                                                stripos($rawText, 'deposit') !== false ||
                                                stripos($rawText, 'refill') !== false ||
                                                stripos($rawText, '24 hours') !== false ||
                                                stripos($rawText, 'automated') !== false
                                            );
                                            $msgFilterType = $isReminder ? 'reminder' : 'reply';
                                            $rawTime = $msg['sent_at'] ?? ($msg['created_at'] ?? '');
                                            $formattedTime = $rawTime !== '' && strtotime($rawTime) !== false
                                                ? date('M j, Y • g:i A', strtotime($rawTime))
                                                : $rawTime;

                                            $linkedApptLabel = '';
                                            foreach ($appointments as $apptMatch) {
                                                $dStr = trim($apptMatch['appointment_date'] ?? '');
                                                $sStr = trim($apptMatch['service'] ?? '');
                                                $tStr = trim($apptMatch['time_slot'] ?? '');
                                                if (($dStr !== '' && stripos($rawText, $dStr) !== false) || ($sStr !== '' && stripos($rawText, $sStr) !== false)) {
                                                    $linkedApptLabel = trim($sStr . ($dStr ? ' • ' . $dStr : '') . ($tStr ? ' (' . $tStr . ')' : ''));
                                                    break;
                                                }
                                            }
                                        ?>
                                        <div class="msg-card searchable-item message-filter-card <?php echo $isReminder ? 'reminder-card' : ''; ?>" data-msg-type="<?php echo $msgFilterType; ?>">
                                            <div class="msg-top">
                                                <div class="msg-sender-group">
                                                    <span class="msg-sender">
                                                        <?php echo $isAdminOrSystem ? "NailSync (Admin)" : htmlspecialchars($fullName ?: 'You'); ?>
                                                    </span>
                                                    <span class="msg-badge <?php echo $isReminder ? 'reminder' : ''; ?>">
                                                        <?php echo $isReminder ? 'Automated Reminder' : 'Studio Reply'; ?>
                                                    </span>
                                                </div>
                                                <span class="msg-time"><?php echo htmlspecialchars($formattedTime); ?></span>
                                            </div>
                                            <div class="msg-body"><?php echo htmlspecialchars($rawText); ?></div>
                                            <?php if ($isReminder || $linkedApptLabel !== ''): ?>
                                                <div class="msg-meta-footer">
                                                    <span>
                                                        <?php echo htmlspecialchars($linkedApptLabel !== '' ? 'Linked Session: ' . $linkedApptLabel : 'Studio: Tacbuyan, Estancia (Icecreaman Plaza)'); ?>
                                                    </span>
                                                    <a href="dashboard.php?tab=schedule" class="msg-action-link">View Schedule →</a>
                                                </div>
                                            <?php endif; ?>
                                        </div>
                                    <?php endforeach; ?>
                                </div>
                                <div id="messagesFilterEmpty" class="filter-empty-msg">No messages match the selected inbox filter.</div>
                            <?php endif; ?>
                        </section>

                    <?php elseif ($activeTab === 'brochure'): ?>
                        <h1 class="page-heading">Nail Services Brochure</h1>
                        <section class="glass-panel">
                            <div class="section-header-row">
                                <h2>Service Categories, Shapes &amp; Deposit-Discounted Pricing</h2>
                            </div>

                            <div class="brochure-filter-bar">
                                <div class="brochure-filter-controls">
                                    <div class="brochure-filter-group">
                                        <label class="brochure-filter-label" for="brochureCategoryFilter">Category</label>
                                        <select id="brochureCategoryFilter" class="brochure-filter-select" onchange="filterContent()">
                                            <option value="all">All Categories</option>
                                            <option value="gel manicure">Gel Manicure</option>
                                            <option value="hard gel overlay / biab">Hard Gel Overlay / BIAB</option>
                                            <option value="soft gel extensions">Soft Gel Extensions</option>
                                        </select>
                                    </div>
                                    <div class="brochure-filter-group">
                                        <label class="brochure-filter-label" for="brochureShapeFilter">Nail Shape</label>
                                        <select id="brochureShapeFilter" class="brochure-filter-select" onchange="filterContent()">
                                            <option value="all">All Shapes</option>
                                            <option value="almond">Almond</option>
                                            <option value="coffin">Coffin</option>
                                            <option value="square">Square</option>
                                            <option value="oval">Oval</option>
                                            <option value="stiletto">Stiletto</option>
                                        </select>
                                    </div>
                                    <div class="brochure-filter-group">
                                        <label class="brochure-filter-label" for="brochurePriceFilter">Price Range</label>
                                        <select id="brochurePriceFilter" class="brochure-filter-select" onchange="filterContent()">
                                            <option value="all">All Prices</option>
                                            <option value="under400">Under ₱400</option>
                                            <option value="400to550">₱400 – ₱550</option>
                                            <option value="over550">Over ₱550</option>
                                        </select>
                                    </div>
                                </div>
                            </div>

                            <div id="brochureListWrapper">
                                <?php foreach ($defaultBrochureItems as $catName => $fallbackItems): ?>
                                    <?php $itemsToShow = !empty($brochureByCategory[$catName]) ? $brochureByCategory[$catName] : $fallbackItems; ?>
                                    <div class="brochure-category-block" data-category="<?php echo htmlspecialchars(strtolower($catName)); ?>">
                                        <div class="brochure-cat-header">
                                            <span class="brochure-cat-title"><?php echo htmlspecialchars($catName); ?></span>
                                            <span class="brochure-cat-tag">Deposit deducted at studio</span>
                                        </div>
                                        <div class="brochure-grid">
                                            <?php foreach ($itemsToShow as $item): ?>
                                                <?php
                                                    $totalP = (float)($item['total_price'] ?? 350);
                                                    $depDed = (float)($item['deposit_deduction'] ?? 150);
                                                    $remBal = max(0, $totalP - $depDed);
                                                    $shapeTitle = $item['nail_shape'] ?? 'Almond';
                                                    $designTitle = $item['design_title'] ?? $catName;
                                                    $bookingSvc = $item['booking_service'] ?? (stripos($catName, 'Soft Gel') !== false ? 'Soft Gel X' : (stripos($catName, 'Hard Gel') !== false ? 'Hard Gel Overlay' : 'Gel Manicure'));
                                                    $rawPhoto = (!empty($item['inspo_photo']) && file_exists('./uploads/brochure/' . basename($item['inspo_photo'])))
                                                        ? basename($item['inspo_photo'])
                                                        : '';
                                                    $photoPath = $rawPhoto !== '' ? './uploads/brochure/' . htmlspecialchars($rawPhoto) : '';
                                                    $payloadData = [
                                                        'service' => $bookingSvc,
                                                        'design_title' => $designTitle,
                                                        'nail_shape' => $shapeTitle,
                                                        'total_price' => $totalP,
                                                        'deposit_deduction' => $depDed,
                                                        'inspo_photo' => $rawPhoto,
                                                        'photo_url' => $photoPath
                                                    ];
                                                    $payloadJson = htmlspecialchars(json_encode($payloadData), ENT_QUOTES, 'UTF-8');
                                                ?>
                                                <div
                                                    class="brochure-card searchable-item brochure-filter-card"
                                                    data-category="<?php echo htmlspecialchars(strtolower($catName)); ?>"
                                                    data-shape="<?php echo htmlspecialchars(strtolower(trim($shapeTitle))); ?>"
                                                    data-price="<?php echo htmlspecialchars((string)$totalP); ?>"
                                                >
                                                    <div
                                                        class="brochure-thumb <?php echo $photoPath !== '' ? 'has-photo' : ''; ?>"
                                                        <?php if ($photoPath !== ''): ?>
                                                            title="Click to view full nail peg photo"
                                                            onclick="openPegLightbox(<?php echo $payloadJson; ?>)"
                                                        <?php endif; ?>
                                                    >
                                                        <?php if ($photoPath !== ''): ?>
                                                            <img src="<?php echo $photoPath; ?>" alt="<?php echo htmlspecialchars($designTitle); ?>">
                                                        <?php else: ?>
                                                            <span>💅</span>
                                                        <?php endif; ?>
                                                    </div>
                                                    <div class="brochure-body">
                                                        <div class="brochure-top-line">
                                                            <span class="brochure-design-name"><?php echo htmlspecialchars($designTitle); ?></span>
                                                            <span class="shape-chip">Shape: <?php echo htmlspecialchars($shapeTitle); ?></span>
                                                        </div>
                                                        <p class="brochure-desc"><?php echo htmlspecialchars($item['description'] ?? 'Custom salon design by NailSync.'); ?></p>
                                                        <div class="brochure-pricing-row">
                                                            <div>
                                                                <div class="brochure-price-main">Total: ₱<?php echo number_format($totalP, 2); ?></div>
                                                                <div class="brochure-price-sub">Est. after ₱<?php echo number_format($depDed, 0); ?> deposit: ₱<?php echo number_format($remBal, 2); ?></div>
                                                            </div>
                                                            <button
                                                                type="button"
                                                                class="select-design-btn"
                                                                onclick="bookFromBrochure(<?php echo $payloadJson; ?>)"
                                                            >
                                                                Book Design
                                                            </button>
                                                        </div>
                                                    </div>
                                                </div>
                                            <?php endforeach; ?>
                                        </div>
                                    </div>
                                <?php endforeach; ?>
                            </div>
                            <div id="brochureFilterEmpty" class="filter-empty-msg">No brochure designs match the selected category, shape, or price filter.</div>
                        </section>

                    <?php else: ?>
                        <section class="glass-panel welcome-banner">
                            <div>
                                <h1><?php echo htmlspecialchars($greeting . ', ' . ($fullName ?: 'Client')); ?>! 👋</h1>
                                <p>Check your upcoming nail sessions &amp; schedules at NailSync.</p>
                            </div>
                        </section>

                        <section class="stats-row">
                            <div class="stat-card">
                                <div class="stat-icon">🗓</div>
                                <div>
                                    <div class="stat-value"><?php echo $activeAppointmentsCount; ?> Active</div>
                                    <div class="stat-label">Appointments</div>
                                </div>
                            </div>
                            <div class="stat-card">
                                <div class="stat-icon">✦</div>
                                <div>
                                    <div class="stat-value"><?php echo htmlspecialchars($signatureStyle); ?></div>
                                    <div class="stat-label">Signature Style</div>
                                </div>
                            </div>
                            <div class="stat-card">
                                <div class="stat-icon">💎</div>
                                <div>
                                    <div class="stat-value"><?php echo $loyaltyPoints; ?> Pts</div>
                                    <div class="stat-label">Loyalty Rewards</div>
                                </div>
                            </div>
                        </section>

                        <section class="glass-panel">
                            <div class="section-header-row">
                                <h2>Your Appointments</h2>
                                <a href="dashboard.php?tab=schedule" class="view-all-link">View All</a>
                            </div>
                            <?php if (empty($appointments)): ?>
                                <p class="empty-subtext">
                                    No appointments booked yet. Browse the <a href="dashboard.php?tab=brochure">Brochure</a> or pick an open slot on the calendar to reserve a session!
                                </p>
                            <?php else: ?>
                                <div class="filter-pills-row" id="overviewStatusFilters">
                                    <button type="button" class="filter-pill-btn active" onclick="filterAppointmentsByStatus('all', this)">All</button>
                                    <button type="button" class="filter-pill-btn" onclick="filterAppointmentsByStatus('pending', this)">Pending</button>
                                    <button type="button" class="filter-pill-btn" onclick="filterAppointmentsByStatus('confirmed', this)">Confirmed</button>
                                    <button type="button" class="filter-pill-btn" onclick="filterAppointmentsByStatus('completed', this)">Completed</button>
                                    <button type="button" class="filter-pill-btn" onclick="filterAppointmentsByStatus('cancelled', this)">Cancelled</button>
                                </div>

                                <div id="appointmentsList">
                                    <?php foreach ($appointments as $appt): ?>
                                        <?php $apptStatusNorm = strtolower(trim($appt['status'] ?? 'pending')); ?>
                                        <div class="sched-item searchable-item appointment-filter-card" data-status="<?php echo htmlspecialchars($apptStatusNorm); ?>">
                                            <div>
                                                <div style="font-weight: 600; font-size: 14px;"><?php echo htmlspecialchars($appt['service'] ?? 'Nail Service'); ?></div>
                                                <div style="font-size: 12px; color: rgba(255,255,255,0.65);">
                                                    <?php echo htmlspecialchars(($appt['appointment_date'] ?? '') . ' • ' . ($appt['time_slot'] ?? '') . ' • ' . ($appt['nail_shape'] ?? '') . ' • Ref: ' . ($appt['deposit_ref'] ?? '')); ?>
                                                </div>
                                            </div>
                                            <span class="status-badge"><?php echo htmlspecialchars($appt['status'] ?? 'Pending'); ?></span>
                                        </div>
                                    <?php endforeach; ?>
                                </div>
                                <div id="appointmentsFilterEmpty" class="filter-empty-msg">No appointments match the selected status filter.</div>
                            <?php endif; ?>
                        </section>

                        <section class="glass-panel">
                            <div class="section-header-row">
                                <h2>Nail Services Brochure</h2>
                                <a href="dashboard.php?tab=brochure" class="view-all-link">Full Brochure</a>
                            </div>

                            <div class="brochure-filter-bar">
                                <div class="brochure-filter-controls">
                                    <div class="brochure-filter-group">
                                        <label class="brochure-filter-label" for="brochureCategoryFilter">Category</label>
                                        <select id="brochureCategoryFilter" class="brochure-filter-select" onchange="filterContent()">
                                            <option value="all">All Categories</option>
                                            <option value="gel manicure">Gel Manicure</option>
                                            <option value="hard gel overlay / biab">Hard Gel Overlay / BIAB</option>
                                            <option value="soft gel extensions">Soft Gel Extensions</option>
                                        </select>
                                    </div>
                                    <div class="brochure-filter-group">
                                        <label class="brochure-filter-label" for="brochureShapeFilter">Nail Shape</label>
                                        <select id="brochureShapeFilter" class="brochure-filter-select" onchange="filterContent()">
                                            <option value="all">All Shapes</option>
                                            <option value="almond">Almond</option>
                                            <option value="coffin">Coffin</option>
                                            <option value="square">Square</option>
                                            <option value="oval">Oval</option>
                                            <option value="stiletto">Stiletto</option>
                                        </select>
                                    </div>
                                    <div class="brochure-filter-group">
                                        <label class="brochure-filter-label" for="brochurePriceFilter">Price Range</label>
                                        <select id="brochurePriceFilter" class="brochure-filter-select" onchange="filterContent()">
                                            <option value="all">All Prices</option>
                                            <option value="under400">Under ₱400</option>
                                            <option value="400to550">₱400 – ₱550</option>
                                            <option value="over550">Over ₱550</option>
                                        </select>
                                    </div>
                                </div>
                            </div>

                            <div id="brochureListWrapper">
                                <?php foreach ($defaultBrochureItems as $catName => $fallbackItems): ?>
                                    <?php $itemsToShow = !empty($brochureByCategory[$catName]) ? $brochureByCategory[$catName] : $fallbackItems; ?>
                                    <div class="brochure-category-block" data-category="<?php echo htmlspecialchars(strtolower($catName)); ?>">
                                        <div class="brochure-cat-header">
                                            <span class="brochure-cat-title"><?php echo htmlspecialchars($catName); ?></span>
                                            <span class="brochure-cat-tag">Discounted by client deposit</span>
                                        </div>
                                        <div class="brochure-grid">
                                            <?php foreach ($itemsToShow as $item): ?>
                                                <?php
                                                    $totalP = (float)($item['total_price'] ?? 350);
                                                    $depDed = (float)($item['deposit_deduction'] ?? 150);
                                                    $remBal = max(0, $totalP - $depDed);
                                                    $shapeTitle = $item['nail_shape'] ?? 'Almond';
                                                    $designTitle = $item['design_title'] ?? $catName;
                                                    $bookingSvc = $item['booking_service'] ?? (stripos($catName, 'Soft Gel') !== false ? 'Soft Gel X' : (stripos($catName, 'Hard Gel') !== false ? 'Hard Gel Overlay' : 'Gel Manicure'));
                                                    $rawPhoto = (!empty($item['inspo_photo']) && file_exists('./uploads/brochure/' . basename($item['inspo_photo'])))
                                                        ? basename($item['inspo_photo'])
                                                        : '';
                                                    $photoPath = $rawPhoto !== '' ? './uploads/brochure/' . htmlspecialchars($rawPhoto) : '';
                                                    $payloadData = [
                                                        'service' => $bookingSvc,
                                                        'design_title' => $designTitle,
                                                        'nail_shape' => $shapeTitle,
                                                        'total_price' => $totalP,
                                                        'deposit_deduction' => $depDed,
                                                        'inspo_photo' => $rawPhoto,
                                                        'photo_url' => $photoPath
                                                    ];
                                                    $payloadJson = htmlspecialchars(json_encode($payloadData), ENT_QUOTES, 'UTF-8');
                                                ?>
                                                <div
                                                    class="brochure-card searchable-item brochure-filter-card"
                                                    data-category="<?php echo htmlspecialchars(strtolower($catName)); ?>"
                                                    data-shape="<?php echo htmlspecialchars(strtolower(trim($shapeTitle))); ?>"
                                                    data-price="<?php echo htmlspecialchars((string)$totalP); ?>"
                                                >
                                                    <div
                                                        class="brochure-thumb <?php echo $photoPath !== '' ? 'has-photo' : ''; ?>"
                                                        <?php if ($photoPath !== ''): ?>
                                                            title="Click to view full nail peg photo"
                                                            onclick="openPegLightbox(<?php echo $payloadJson; ?>)"
                                                        <?php endif; ?>
                                                    >
                                                        <?php if ($photoPath !== ''): ?>
                                                            <img src="<?php echo $photoPath; ?>" alt="<?php echo htmlspecialchars($designTitle); ?>">
                                                        <?php else: ?>
                                                            <span>💅</span>
                                                        <?php endif; ?>
                                                    </div>
                                                    <div class="brochure-body">
                                                        <div class="brochure-top-line">
                                                            <span class="brochure-design-name"><?php echo htmlspecialchars($designTitle); ?></span>
                                                            <span class="shape-chip">Shape: <?php echo htmlspecialchars($shapeTitle); ?></span>
                                                        </div>
                                                        <p class="brochure-desc"><?php echo htmlspecialchars($item['description'] ?? 'Custom salon design by NailSync.'); ?></p>
                                                        <div class="brochure-pricing-row">
                                                            <div>
                                                                <div class="brochure-price-main">Total: ₱<?php echo number_format($totalP, 2); ?></div>
                                                                <div class="brochure-price-sub">Est. after ₱<?php echo number_format($depDed, 0); ?> deposit: ₱<?php echo number_format($remBal, 2); ?></div>
                                                            </div>
                                                            <button
                                                                type="button"
                                                                class="select-design-btn"
                                                                onclick="bookFromBrochure(<?php echo $payloadJson; ?>)"
                                                            >
                                                                Book Design
                                                            </button>
                                                        </div>
                                                    </div>
                                                </div>
                                            <?php endforeach; ?>
                                        </div>
                                    </div>
                                <?php endforeach; ?>
                            </div>
                            <div id="brochureFilterEmpty" class="filter-empty-msg">No brochure designs match the selected category, shape, or price filter.</div>
                        </section>
                    <?php endif; ?>
                </div>

                <?php if ($activeTab !== 'rules'): ?>
                <aside class="right-calendar-rail">
                    <section class="glass-panel calendar-panel">
                        <div class="cal-top">
                            <span class="cal-badge"><span class="cal-live-dot"></span>Live Calendar</span>
                            <button type="button" class="cal-today-btn" onclick="jumpToToday()">Today</button>
                        </div>

                        <div class="cal-month-nav">
                            <div class="cal-month-title" id="calMonthTitle">November 2026</div>
                            <div class="cal-nav-btns">
                                <button type="button" class="cal-nav-btn" onclick="changeCalendarMonth(-1)" title="Previous Month">‹</button>
                                <button type="button" class="cal-nav-btn" onclick="changeCalendarMonth(1)" title="Next Month">›</button>
                            </div>
                        </div>

                        <div class="cal-clock-bar">
                            <span id="calLiveDateText">Mon, Nov 23, 2026</span>
                            <strong id="calLiveClockText" style="color:#f9a8d4;">--:--:--</strong>
                        </div>

                        <div class="cal-legend">
                            <span class="cal-legend-item"><i class="cal-legend-swatch" style="background:#4ade80;"></i>Has Booking</span>
                            <span class="cal-legend-item"><i class="cal-legend-swatch" style="background:#fb7185;"></i>Fully Booked</span>
                        </div>

                        <div class="cal-weekdays">
                            <div class="cal-weekday">SUN</div>
                            <div class="cal-weekday">MON</div>
                            <div class="cal-weekday">TUE</div>
                            <div class="cal-weekday">WED</div>
                            <div class="cal-weekday">THU</div>
                            <div class="cal-weekday">FRI</div>
                            <div class="cal-weekday">SAT</div>
                        </div>

                        <div class="cal-days-grid" id="calDaysGrid"></div>

                        <div class="cal-detail-card" id="calSelectedDetails"></div>
                    </section>
                </aside>
                <?php endif; ?>
            </main>
        </div>
    </div>

    <div id="pegLightbox" class="lightbox-overlay" onclick="closePegLightbox()">
        <div class="lightbox-card" onclick="event.stopPropagation()">
            <div class="lightbox-header">
                <div class="lightbox-title" id="lightboxTitle">Nail Peg Preview</div>
                <button type="button" class="lightbox-close" onclick="closePegLightbox()">✕ Close</button>
            </div>
            <div class="lightbox-img-wrap">
                <img id="lightboxImg" src="" alt="Full Nail Peg">
            </div>
            <div class="lightbox-meta">
                <div>
                    <span class="shape-chip" id="lightboxShape">Shape: Almond</span>
                    <span style="margin-left: 8px; font-size: 14px; font-weight: 700; color: #f472b6;" id="lightboxPrice">₱350.00</span>
                </div>
                <button type="button" class="pink-btn" id="lightboxBookBtn">Book Design</button>
            </div>
        </div>
    </div>

    <div id="bookingModal" class="modal-overlay" onclick="closeBookingModal()">
        <div class="modal-card" onclick="event.stopPropagation()">
            <h3 class="modal-title">Book Nail Session &amp; Price Estimator</h3>
            <form method="POST" action="dashboard.php?tab=<?php echo htmlspecialchars($activeTab); ?>" enctype="multipart/form-data">
                <input type="hidden" name="action" value="create_booking">
                <input type="hidden" id="customTotalPrice" name="custom_total_price" value="">
                <input type="hidden" id="customDepositDeduction" name="custom_deposit_deduction" value="150">
                <input type="hidden" id="brochureInspoPhotoInput" name="brochure_inspo_photo" value="">

                <div id="brochureLockBanner" class="brochure-lock-banner">
                    <img id="brochureLockThumb" src="" alt="Selected Peg" class="brochure-lock-thumb" style="display:none;">
                    <div class="brochure-lock-meta">
                        <div class="brochure-lock-title" id="brochureLockTitle">Selected Design</div>
                        <div class="brochure-lock-sub" id="brochureLockSub">Shape &amp; peg photo applied from brochure</div>
                    </div>
                </div>

                <div class="field-box">
                    <label for="modalService">Select Nail Service</label>
                    <select id="modalService" name="service" onchange="handleServiceChange()">
                        <option value="Gel Manicure" data-price="350">Gel Manicure (₱350)</option>
                        <option value="BIAB Overlay" data-price="500">BIAB Overlay (₱500)</option>
                        <option value="Soft Gel X" data-price="550">Soft Gel X (₱550)</option>
                        <option value="Hard Gel Overlay" data-price="550">Hard Gel Overlay (₱550)</option>
                    </select>
                </div>

                <div class="field-box">
                    <label for="modalDate">Select Date</label>
                    <input type="date" id="modalDate" name="appointment_date" min="<?php echo date('Y-m-d'); ?>" required>
                </div>

                <div class="field-box">
                    <label>Available Slots (3–4 hr thorough session)</label>
                    <div class="slot-row">
                        <div class="slot-pill selected" onclick="pickSlot(this, '9:00 AM')">9:00 AM</div>
                        <div class="slot-pill" onclick="pickSlot(this, '1:30 PM')">1:30 PM</div>
                        <div class="slot-pill" onclick="pickSlot(this, '5:30 PM')">5:30 PM</div>
                    </div>
                    <input type="hidden" id="modalTimeSlot" name="time_slot" value="9:00 AM">
                </div>

                <div class="field-box">
                    <label for="modalLength">Nail Length</label>
                    <select id="modalLength" name="nail_length" onchange="handleLengthChange()">
                        <option value="Short (+₱0)" data-addon="0">Short (+₱0)</option>
                        <option value="Short (+₱50)" data-addon="50">Short (+₱50)</option>
                        <option value="Medium (+₱100)" data-addon="100">Medium (+₱100)</option>
                        <option value="Long (+₱150)" data-addon="150">Long (+₱150)</option>
                        <option value="Extra Long (+₱200)" data-addon="200">Extra Long (+₱200)</option>
                    </select>
                </div>

                <div class="field-box" id="shapeFieldGroup">
                    <label for="modalShape">Nail Shape</label>
                    <select id="modalShape" name="nail_shape" onchange="handleShapeChange()">
                        <option value="Almond">Almond</option>
                        <option value="Coffin">Coffin</option>
                        <option value="Square">Square</option>
                        <option value="Oval">Oval</option>
                        <option value="Stiletto">Stiletto</option>
                    </select>
                </div>

                <div class="field-box" id="pegPhotoFieldGroup">
                    <label for="modalPhoto">Upload Nail Peg / Reference Photo (Optional)</label>
                    <input type="file" id="modalPhoto" name="reference_photo" accept="image/*" onchange="handleManualPhotoChange(event)">
                </div>

                <div class="estimate-panel">
                    <div>
                        <div style="font-size: 12px; font-weight: 600;">Automated Price Estimate</div>
                        <div style="font-size: 11px; color: #4ade80;" id="depositBalanceNote">₱150 down-payment deducted at studio (Est. Balance: ₱200.00)</div>
                    </div>
                    <div class="estimate-amount" id="modalPriceDisplay">₱350.00</div>
                </div>

                <div class="deposit-note">
                    📌 Send <strong id="depositNoteAmount">₱150 deposit</strong> to GCash: <strong>09346891080 Le**a Jo**e T.</strong> to lock your slot. An automated Email reminder will be sent 24 hours prior to your appointment.
                </div>

                <div class="field-box">
                    <input type="text" name="deposit_ref" placeholder="Enter GCash Transaction Ref No." required>
                </div>

                <div class="modal-footer">
                    <button type="button" class="btn-ghost" onclick="closeBookingModal()">Cancel</button>
                    <button type="submit" class="pink-btn">Confirm &amp; Submit Deposit</button>
                </div>
            </form>
        </div>
    </div>

    <script>
        const bookedSlotsByDate = <?php echo json_encode($bookedSlotsByDate); ?>;
        const clientApptsByDate = <?php echo json_encode($clientApptsByDate); ?>;
        const standardSlots = ['9:00 AM', '1:30 PM', '5:30 PM'];

        let activeLightboxPayload = null;
        let activeBrochureSelection = null;
        let calViewDate = new Date();
        let calSelectedIso = formatIsoDate(new Date());
        let activeApptStatusFilter = 'all';
        let activeMsgTypeFilter = 'all';

        function formatIsoDate(d) {
            const yr = d.getFullYear();
            const mo = String(d.getMonth() + 1).padStart(2, '0');
            const da = String(d.getDate()).padStart(2, '0');
            return yr + '-' + mo + '-' + da;
        }

        function isDateFullyBooked(iso) {
            const taken = Array.isArray(bookedSlotsByDate[iso]) ? bookedSlotsByDate[iso] : [];
            return standardSlots.every(s => taken.includes(s));
        }

        function updateLiveClock() {
            const now = new Date();
            const dateStr = now.toLocaleDateString('en-US', {
                weekday: 'short', month: 'short', day: 'numeric', year: 'numeric'
            });
            const timeStr = now.toLocaleTimeString('en-US', {
                hour: '2-digit', minute: '2-digit', second: '2-digit'
            });
            const dEl = document.getElementById('calLiveDateText');
            const tEl = document.getElementById('calLiveClockText');
            if (dEl) dEl.textContent = dateStr;
            if (tEl) tEl.textContent = timeStr;
        }

        function renderLiveCalendar() {
            const year = calViewDate.getFullYear();
            const month = calViewDate.getMonth();
            const todayIso = formatIsoDate(new Date());

            const monthTitleEl = document.getElementById('calMonthTitle');
            const gridEl = document.getElementById('calDaysGrid');
            if (!monthTitleEl || !gridEl) return;

            monthTitleEl.textContent = calViewDate.toLocaleDateString('en-US', {
                month: 'long', year: 'numeric'
            });

            const firstDayIndex = new Date(year, month, 1).getDay();
            const daysInMonth = new Date(year, month + 1, 0).getDate();

            gridEl.innerHTML = '';

            for (let b = 0; b < firstDayIndex; b++) {
                const blank = document.createElement('div');
                blank.className = 'cal-day empty';
                gridEl.appendChild(blank);
            }

            for (let day = 1; day <= daysInMonth; day++) {
                const iso = year + '-' + String(month + 1).padStart(2, '0') + '-' + String(day).padStart(2, '0');
                const isFull = isDateFullyBooked(iso);
                const hasClientAppt = Array.isArray(clientApptsByDate[iso]) && clientApptsByDate[iso].length > 0;
                const hasBooked = Array.isArray(bookedSlotsByDate[iso]) && bookedSlotsByDate[iso].length > 0;

                const btn = document.createElement('button');
                btn.type = 'button';
                btn.className = 'cal-day';
                if (iso === todayIso) btn.classList.add('today');
                if (isFull) btn.classList.add('full-day');
                if (iso === calSelectedIso) btn.classList.add('selected');

                const labelSpan = document.createElement('span');
                labelSpan.textContent = String(day);
                btn.appendChild(labelSpan);

                if (isFull || hasClientAppt || hasBooked) {
                    const dot = document.createElement('span');
                    dot.className = 'cal-event-dot' + (isFull ? ' full' : '');
                    btn.appendChild(dot);
                }

                btn.onclick = function() {
                    calSelectedIso = iso;
                    renderLiveCalendar();
                    renderSelectedDateDetails();
                };
                gridEl.appendChild(btn);
            }

            renderSelectedDateDetails();
        }

        function renderSelectedDateDetails() {
            const container = document.getElementById('calSelectedDetails');
            if (!container) return;

            const parts = calSelectedIso.split('-').map(Number);
            const dtObj = new Date(parts[0], parts[1] - 1, parts[2]);
            const readableDate = dtObj.toLocaleDateString('en-US', {
                weekday: 'short', month: 'short', day: 'numeric', year: 'numeric'
            });

            const takenSlots = bookedSlotsByDate[calSelectedIso] || [];
            const myAppts = clientApptsByDate[calSelectedIso] || [];
            const todayIso = formatIsoDate(new Date());
            const isPast = calSelectedIso < todayIso;
            const isFull = isDateFullyBooked(calSelectedIso);

            let html = '<div class="cal-selected-date">' + escapeHtml(readableDate) +
                (isFull ? ' <span style="font-size:11px;color:#fb7185;font-weight:700;">• Fully Booked</span>' : '') +
                '</div>';

            if (myAppts.length > 0) {
                myAppts.forEach(a => {
                    html += '<div class="cal-appt-pill"><strong>' + escapeHtml(a.service) + '</strong> • ' +
                        escapeHtml(a.time_slot || '') + ' <span style="color:#f9a8d4;">(' + escapeHtml(a.status) + ')</span></div>';
                });
            }

            html += '<div style="font-size:11px;color:rgba(255,255,255,0.62);margin-bottom:6px;">Daily Session Slots:</div>';
            html += '<div class="cal-slot-chips">';
            standardSlots.forEach(slot => {
                const isTaken = takenSlots.includes(slot);
                if (isTaken || isPast) {
                    html += '<span class="cal-slot-chip taken">' + escapeHtml(slot) + (isTaken ? ' • Booked' : '') + '</span>';
                } else {
                    html += '<button type="button" class="cal-slot-chip" onclick="openBookingWithDateSlot(\'' +
                        calSelectedIso + '\', \'' + slot + '\')">' + escapeHtml(slot) + '</button>';
                }
            });
            html += '</div>';

            if (!isPast) {
                html += '<button type="button" class="pink-btn" style="width:100%;padding:9px 14px;font-size:12px;" ' +
                    (isFull ? 'disabled' : 'onclick="openBookingWithDateSlot(\'' + calSelectedIso + '\', \'\')"') +
                    '>' + (isFull ? 'No Slots Available' : '+ Book on ' + dtObj.toLocaleDateString('en-US', { month: 'short', day: 'numeric' })) +
                    '</button>';
            }

            container.innerHTML = html;
        }

        function escapeHtml(str) {
            return String(str || '')
                .replace(/&/g, '&amp;')
                .replace(/</g, '&lt;')
                .replace(/>/g, '&gt;')
                .replace(/"/g, '&quot;');
        }

        function changeCalendarMonth(delta) {
            calViewDate = new Date(calViewDate.getFullYear(), calViewDate.getMonth() + delta, 1);
            renderLiveCalendar();
        }

        function jumpToToday() {
            const now = new Date();
            calViewDate = new Date(now.getFullYear(), now.getMonth(), 1);
            calSelectedIso = formatIsoDate(now);
            renderLiveCalendar();
        }

        function openBookingWithDateSlot(isoDate, slotText) {
            openBookingModal();
            const dateInput = document.getElementById('modalDate');
            if (dateInput && isoDate) {
                dateInput.value = isoDate;
            }
            if (slotText) {
                document.querySelectorAll('.slot-pill').forEach(p => {
                    const match = p.textContent.trim() === slotText;
                    p.classList.toggle('selected', match);
                });
                document.getElementById('modalTimeSlot').value = slotText;
            }
        }

        function sanitizeDigits(input) {
            const cleaned = input.value.replace(/\D/g, '').slice(0, 11);
            if (input.value !== cleaned) input.value = cleaned;
        }
        function handleDigitPaste(event) {
            event.preventDefault();
            const text = (event.clipboardData || window.clipboardData).getData('text') || '';
            event.target.value = text.replace(/\D/g, '').slice(0, 11);
        }
        function previewAvatar(event) {
            const file = event.target.files[0];
            if (!file) return;
            const reader = new FileReader();
            reader.onload = function(e) {
                document.getElementById('avatarPreview').src = e.target.result;
            };
            reader.readAsDataURL(file);
        }
        function filterAppointmentsByStatus(status, clickedBtn) {
            activeApptStatusFilter = status;
            if (clickedBtn && clickedBtn.parentElement) {
                clickedBtn.parentElement.querySelectorAll('.filter-pill-btn').forEach(btn => {
                    btn.classList.remove('active');
                });
                clickedBtn.classList.add('active');
            }
            filterContent();
        }
        function filterMessagesByType(msgType, clickedBtn) {
            activeMsgTypeFilter = msgType;
            if (clickedBtn && clickedBtn.parentElement) {
                clickedBtn.parentElement.querySelectorAll('.filter-pill-btn').forEach(btn => {
                    btn.classList.remove('active');
                });
                clickedBtn.classList.add('active');
            }
            filterContent();
        }
        function matchesBrochurePriceRange(price, rangeKey) {
            if (rangeKey === 'all') return true;
            if (rangeKey === 'under400') return price < 400;
            if (rangeKey === '400to550') return price >= 400 && price <= 550;
            if (rangeKey === 'over550') return price > 550;
            return true;
        }
        function filterContent() {
            const query = (document.getElementById('dashboardSearch').value || '').toLowerCase();
            const selectedCategory = (document.getElementById('brochureCategoryFilter')?.value || 'all').toLowerCase();
            const selectedShape = (document.getElementById('brochureShapeFilter')?.value || 'all').toLowerCase();
            const selectedPriceRange = document.getElementById('brochurePriceFilter')?.value || 'all';

            let visibleApptCards = 0;
            let visibleMsgCards = 0;
            let visibleBrochureCards = 0;

            const apptCards = document.querySelectorAll('#appointmentsList .appointment-filter-card');
            const msgCards = document.querySelectorAll('#messagesListContainer .message-filter-card');
            const brochureCards = document.querySelectorAll('#brochureListWrapper .brochure-filter-card');

            document.querySelectorAll('.searchable-item').forEach(el => {
                const matchesSearch = el.textContent.toLowerCase().includes(query);

                if (el.classList.contains('appointment-filter-card')) {
                    const itemStatus = (el.getAttribute('data-status') || '').toLowerCase();
                    const matchesStatus = (activeApptStatusFilter === 'all' || itemStatus === activeApptStatusFilter);
                    const shouldShow = matchesSearch && matchesStatus;
                    el.style.display = shouldShow ? '' : 'none';
                    if (shouldShow) visibleApptCards++;
                } else if (el.classList.contains('message-filter-card')) {
                    const itemMsgType = (el.getAttribute('data-msg-type') || '').toLowerCase();
                    const matchesMsg = (activeMsgTypeFilter === 'all' || itemMsgType === activeMsgTypeFilter);
                    const shouldShow = matchesSearch && matchesMsg;
                    el.style.display = shouldShow ? '' : 'none';
                    if (shouldShow) visibleMsgCards++;
                } else if (el.classList.contains('brochure-filter-card')) {
                    const itemCat = (el.getAttribute('data-category') || '').toLowerCase();
                    const itemShape = (el.getAttribute('data-shape') || '').toLowerCase();
                    const itemPrice = parseFloat(el.getAttribute('data-price') || '0');

                    const matchesCat = (selectedCategory === 'all' || itemCat === selectedCategory);
                    const matchesShape = (selectedShape === 'all' || itemShape === selectedShape);
                    const matchesPrice = matchesBrochurePriceRange(itemPrice, selectedPriceRange);

                    const shouldShow = matchesSearch && matchesCat && matchesShape && matchesPrice;
                    el.style.display = shouldShow ? '' : 'none';
                    if (shouldShow) visibleBrochureCards++;
                } else {
                    el.style.display = matchesSearch ? '' : 'none';
                }
            });

            document.querySelectorAll('#brochureListWrapper .brochure-category-block').forEach(block => {
                const cardsInBlock = block.querySelectorAll('.brochure-filter-card');
                if (cardsInBlock.length === 0) {
                    const blockCat = (block.getAttribute('data-category') || '').toLowerCase();
                    const showEmptyBlock = (selectedCategory === 'all' || blockCat === selectedCategory) &&
                        selectedShape === 'all' && selectedPriceRange === 'all' && query === '';
                    block.style.display = showEmptyBlock ? '' : 'none';
                    return;
                }
                const anyVisible = Array.from(cardsInBlock).some(c => c.style.display !== 'none');
                block.style.display = anyVisible ? '' : 'none';
            });

            const emptyApptNotice = document.getElementById('appointmentsFilterEmpty');
            if (emptyApptNotice && apptCards.length > 0) {
                emptyApptNotice.style.display = visibleApptCards === 0 ? 'block' : 'none';
            }

            const emptyMsgNotice = document.getElementById('messagesFilterEmpty');
            if (emptyMsgNotice && msgCards.length > 0) {
                emptyMsgNotice.style.display = visibleMsgCards === 0 ? 'block' : 'none';
            }

            const emptyBrochureNotice = document.getElementById('brochureFilterEmpty');
            if (emptyBrochureNotice && brochureCards.length > 0) {
                emptyBrochureNotice.style.display = visibleBrochureCards === 0 ? 'block' : 'none';
            }
        }
        function openPegLightbox(payload) {
            if (!payload || !payload.photo_url) return;
            activeLightboxPayload = payload;
            document.getElementById('lightboxTitle').textContent = payload.design_title || 'Nail Peg Preview';
            document.getElementById('lightboxImg').src = payload.photo_url;
            document.getElementById('lightboxShape').textContent = 'Shape: ' + (payload.nail_shape || 'Almond');
            document.getElementById('lightboxPrice').textContent = '₱' + parseFloat(payload.total_price || 350).toFixed(2);
            document.getElementById('lightboxBookBtn').onclick = function() {
                const chosen = activeLightboxPayload;
                closePegLightbox();
                bookFromBrochure(chosen);
            };
            document.getElementById('pegLightbox').style.display = 'flex';
        }
        function closePegLightbox() {
            document.getElementById('pegLightbox').style.display = 'none';
        }
        function refreshBrochureBannerText() {
            const currentShape = document.getElementById('modalShape').value || 'Almond';
            const inspoPhoto = document.getElementById('brochureInspoPhotoInput').value || '';
            const hasManualFile = Boolean(document.getElementById('modalPhoto').files && document.getElementById('modalPhoto').files.length > 0);
            const photoStatus = inspoPhoto
                ? 'Brochure peg photo attached'
                : (hasManualFile ? 'Reference photo attached' : 'Brochure design selected');
            document.getElementById('brochureLockSub').textContent = 'Shape: ' + currentShape + ' • ' + photoStatus;
        }
        function setBrochureMode(isBrochure) {
            document.getElementById('shapeFieldGroup').classList.remove('hidden-for-brochure');
            document.getElementById('pegPhotoFieldGroup').classList.toggle('hidden-for-brochure', isBrochure);
            document.getElementById('brochureLockBanner').classList.toggle('active', isBrochure);
            if (isBrochure) {
                document.getElementById('modalPhoto').value = '';
                refreshBrochureBannerText();
            }
        }
        function openBookingModal() {
            activeBrochureSelection = null;
            document.getElementById('customTotalPrice').value = '';
            document.getElementById('customDepositDeduction').value = '150';
            document.getElementById('brochureInspoPhotoInput').value = '';
            document.getElementById('modalPhoto').value = '';
            const thumbEl = document.getElementById('brochureLockThumb');
            thumbEl.removeAttribute('src');
            thumbEl.style.display = 'none';
            setBrochureMode(false);
            document.getElementById('bookingModal').style.display = 'flex';
            updateModalEstimate();
        }
        function closeBookingModal() {
            document.getElementById('bookingModal').style.display = 'none';
        }
        function pickSlot(el, slotText) {
            document.querySelectorAll('.slot-pill').forEach(p => p.classList.remove('selected'));
            el.classList.add('selected');
            document.getElementById('modalTimeSlot').value = slotText;
        }
        function handleShapeChange() {
            const chosenShape = document.getElementById('modalShape').value;
            if (activeBrochureSelection) {
                activeBrochureSelection.nail_shape = chosenShape;
                refreshBrochureBannerText();
            }
            updateModalEstimate();
        }
        function handleLengthChange() {
            if (activeBrochureSelection) {
                const baseBrochurePrice = parseFloat(activeBrochureSelection.total_price || 350);
                const len = document.getElementById('modalLength');
                const addon = parseInt(len.options[len.selectedIndex]?.getAttribute('data-addon') || '0', 10);
                const adjustedTotal = baseBrochurePrice + addon;
                document.getElementById('customTotalPrice').value = adjustedTotal;
                renderEstimateDisplay(adjustedTotal, parseFloat(activeBrochureSelection.deposit_deduction || 150));
                return;
            }
            updateModalEstimate();
        }
        function handleServiceChange() {
            if (activeBrochureSelection) {
                const baseBrochurePrice = parseFloat(activeBrochureSelection.total_price || 350);
                const len = document.getElementById('modalLength');
                const addon = parseInt(len.options[len.selectedIndex]?.getAttribute('data-addon') || '0', 10);
                const adjustedTotal = baseBrochurePrice + addon;
                document.getElementById('customTotalPrice').value = adjustedTotal;
                renderEstimateDisplay(adjustedTotal, parseFloat(activeBrochureSelection.deposit_deduction || 150));
                return;
            }
            clearCustomPriceAndEstimate();
        }
        function handleManualPhotoChange(event) {
            const file = event.target.files && event.target.files[0];
            const thumbEl = document.getElementById('brochureLockThumb');
            if (file && thumbEl) {
                const reader = new FileReader();
                reader.onload = function(e) {
                    thumbEl.src = e.target.result;
                    thumbEl.style.display = 'block';
                };
                reader.readAsDataURL(file);
            }
            if (activeBrochureSelection) {
                refreshBrochureBannerText();
            }
        }
        function clearCustomPriceAndEstimate() {
            activeBrochureSelection = null;
            document.getElementById('customTotalPrice').value = '';
            document.getElementById('customDepositDeduction').value = '150';
            document.getElementById('brochureInspoPhotoInput').value = '';
            setBrochureMode(false);
            updateModalEstimate();
        }
        function bookFromBrochure(payload) {
            const serviceName = payload.service || 'Gel Manicure';
            const nailShape = payload.nail_shape || 'Almond';
            const totalPrice = parseFloat(payload.total_price || 350);
            const depositDeduction = parseFloat(payload.deposit_deduction || 150);
            const designTitle = payload.design_title || serviceName;
            const inspoPhoto = payload.inspo_photo || '';
            const photoUrl = payload.photo_url || '';

            activeBrochureSelection = {
                service: serviceName,
                design_title: designTitle,
                nail_shape: nailShape,
                total_price: totalPrice,
                deposit_deduction: depositDeduction,
                inspo_photo: inspoPhoto,
                photo_url: photoUrl
            };

            const svcSelect = document.getElementById('modalService');
            for (let i = 0; i < svcSelect.options.length; i++) {
                if (svcSelect.options[i].value.toLowerCase() === serviceName.toLowerCase()) {
                    svcSelect.selectedIndex = i;
                    break;
                }
            }
            const shapeSelect = document.getElementById('modalShape');
            let shapeMatched = false;
            for (let j = 0; j < shapeSelect.options.length; j++) {
                if (shapeSelect.options[j].value.toLowerCase() === nailShape.toLowerCase()) {
                    shapeSelect.selectedIndex = j;
                    shapeMatched = true;
                    break;
                }
            }
            if (!shapeMatched) {
                const customOpt = document.createElement('option');
                customOpt.value = nailShape;
                customOpt.textContent = nailShape;
                shapeSelect.appendChild(customOpt);
                shapeSelect.value = nailShape;
            }

            const lenSelect = document.getElementById('modalLength');
            const addon = parseInt(lenSelect.options[lenSelect.selectedIndex]?.getAttribute('data-addon') || '0', 10);
            const computedTotal = totalPrice + addon;

            document.getElementById('customTotalPrice').value = computedTotal;
            document.getElementById('customDepositDeduction').value = depositDeduction;
            document.getElementById('brochureInspoPhotoInput').value = inspoPhoto;
            document.getElementById('brochureLockTitle').textContent = designTitle;

            const thumbEl = document.getElementById('brochureLockThumb');
            if (photoUrl) {
                thumbEl.src = photoUrl;
                thumbEl.style.display = 'block';
            } else {
                thumbEl.removeAttribute('src');
                thumbEl.style.display = 'none';
            }

            setBrochureMode(true);
            document.getElementById('bookingModal').style.display = 'flex';
            renderEstimateDisplay(computedTotal, depositDeduction);
        }
        function renderEstimateDisplay(total, deposit) {
            const dep = typeof deposit === 'number' && !isNaN(deposit) ? deposit : 150;
            const remaining = Math.max(0, total - dep);
            document.getElementById('modalPriceDisplay').textContent = '₱' + total.toFixed(2);
            document.getElementById('depositBalanceNote').textContent =
                '₱' + dep.toFixed(0) + ' down-payment deducted at studio (Est. Balance: ₱' + remaining.toFixed(2) + ')';
            document.getElementById('depositNoteAmount').textContent = '₱' + dep.toFixed(0) + ' deposit';
        }
        function updateModalEstimate() {
            const customVal = parseFloat(document.getElementById('customTotalPrice').value || '0');
            const customDep = parseFloat(document.getElementById('customDepositDeduction').value || '150');
            if (customVal > 0) {
                renderEstimateDisplay(customVal, customDep);
                return;
            }
            const svc = document.getElementById('modalService');
            const len = document.getElementById('modalLength');
            const base = parseInt(svc.options[svc.selectedIndex]?.getAttribute('data-price') || '350', 10);
            const addon = parseInt(len.options[len.selectedIndex]?.getAttribute('data-addon') || '0', 10);
            const total = base + addon;
            renderEstimateDisplay(total, 150);
        }

        updateLiveClock();
        setInterval(updateLiveClock, 1000);
        renderLiveCalendar();
    </script>
</body>
</html>
