
admin_dashboard.php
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

// Strict Admin Session Guard
if (!isset($_SESSION['user_id']) || (int)$_SESSION['user_id'] <= 0 || strtolower(trim($_SESSION['role'] ?? '')) !== 'admin') {
    header("Location: nailsync.php");
    exit();
}

$admin_id   = (int)$_SESSION['user_id'];
$admin_name = $_SESSION['name'] ?? 'Admin';
$toast_msg  = "";
$active_tab = $_POST['active_tab'] ?? ($_GET['tab'] ?? 'overview');
if (!in_array($active_tab, ['overview', 'appointments', 'brochure', 'messages', 'reports'], true)) {
    $active_tab = 'overview';
}

// Path to circular NS logo used in the centered print report header
$printLogoCandidates = [
    'Nailsync.jpg',
    'assets/Nailsync.jpg',
    'assets/nailsync-logo.jpg',
    'assets/nailsync-logo.png',
    'uploads/Nailsync.jpg',
    'uploads/nailsync-logo.jpg',
    'uploads/nailsync-logo.png',
    'Nailsync.jpg.jpg',
    'Nailsync.jpg.png',
    'nailsync-logo.jpg',
    'nailsync-logo.png',
];
$printLogoUrl = 'Nailsync.jpg';
foreach ($printLogoCandidates as $candidate) {
    if (file_exists(__DIR__ . '/' . $candidate)) {
        $printLogoUrl = $candidate;
        break;
    }
}

// Ensure service_brochure table exists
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

// Ensure admin_notes column exists safely on appointments
try {
    $pdo->exec("ALTER TABLE `appointments` ADD COLUMN IF NOT EXISTS `admin_notes` TEXT NULL");
} catch (PDOException $e) {
    try {
        $chkNoteCol = $pdo->query("SHOW COLUMNS FROM `appointments` LIKE 'admin_notes'");
        if ($chkNoteCol && $chkNoteCol->rowCount() === 0) {
            $pdo->exec("ALTER TABLE `appointments` ADD COLUMN `admin_notes` TEXT NULL");
        }
    } catch (PDOException $e2) {
        // Ignore if table/column cannot be altered
    }
}

// Detect optional columns in appointments table
$colsStmt = $pdo->query("SHOW COLUMNS FROM appointments");
$apptCols = $colsStmt->fetchAll(PDO::FETCH_COLUMN);
$hasPaymentStatus = in_array('payment_status', $apptCols, true);
$hasReminderSent  = in_array('reminder_sent', $apptCols, true);
$hasDepositAmount = in_array('deposit_amount', $apptCols, true);
$hasAdminNotes    = in_array('admin_notes', $apptCols, true);
$hasCreatedAt     = in_array('created_at', $apptCols, true);

// Detect messages table
$hasMessagesTable = false;
$hasSenderTypeCol = false;
try {
    $mColsStmt = $pdo->query("SHOW COLUMNS FROM messages");
    $msgCols = $mColsStmt->fetchAll(PDO::FETCH_COLUMN);
    $hasMessagesTable = !empty($msgCols);
    $hasSenderTypeCol = in_array('sender_type', $msgCols, true);
} catch (Exception $e) {
    $hasMessagesTable = false;
}

// Fetch Clients list early so general notices can target all clients safely
$clientsList = $pdo->query("
    SELECT id, CONCAT_WS(' ', firstname, NULLIF(middlename, ''), surname) AS full_name, email
    FROM clients
    ORDER BY firstname ASC
")->fetchAll(PDO::FETCH_ASSOC);

$allowedCategories = ['Gel Manicure', 'Hard Gel Overlay / BIAB', 'Soft Gel Extensions'];

function normalizeServiceFilterKey(string $serviceName): string
{
    $s = strtolower(trim($serviceName));
    if ($s === '' || strpos($s, 'gel manicure') !== false || strpos($s, 'manicure') !== false) {
        return 'gel manicure';
    }
    if (strpos($s, 'soft gel') !== false || strpos($s, 'softgel') !== false || preg_match('/\bsoft\s*gelx\b/', $s)) {
        return 'soft gel extensions';
    }
    if (strpos($s, 'hard gel') !== false || strpos($s, 'hardgel') !== false || strpos($s, 'biab') !== false) {
        return 'hard gel overlay / biab';
    }
    return $s;
}

// Handle Admin Actions (Appointments, Messages & Brochure)
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (isset($_POST['appt_id'], $_POST['admin_action'])) {
        $appt_id = (int)$_POST['appt_id'];
        $action  = $_POST['admin_action'];

        if ($action === 'confirm_deposit') {
            $sql = $hasPaymentStatus
                ? "UPDATE appointments SET payment_status = 'Verified', status = 'Confirmed' WHERE id = ?"
                : "UPDATE appointments SET status = 'Confirmed' WHERE id = ?";
            $pdo->prepare($sql)->execute([$appt_id]);

            if ($hasMessagesTable) {
                $stmtConf = $pdo->prepare("SELECT client_id, service, appointment_date, time_slot FROM appointments WHERE id = ? LIMIT 1");
                $stmtConf->execute([$appt_id]);
                $confRow = $stmtConf->fetch(PDO::FETCH_ASSOC);
                if ($confRow && !empty($confRow['client_id'])) {
                    $confText = "Booking Confirmed: Your " . ($confRow['service'] ?? 'nail session') .
                                " on " . (!empty($confRow['appointment_date']) ? date('M d, Y', strtotime($confRow['appointment_date'])) : 'your selected date') .
                                (!empty($confRow['time_slot']) ? " (" . $confRow['time_slot'] . ")" : "") .
                                " is verified and locked at Tacbuyan, Estancia.";
                    if ($hasSenderTypeCol) {
                        $pdo->prepare("INSERT INTO messages (client_id, sender_type, sender, message_text, is_read) VALUES (?, 'system', 'system', ?, 0)")
                            ->execute([(int)$confRow['client_id'], $confText]);
                    } else {
                        $pdo->prepare("INSERT INTO messages (client_id, sender, message_text, is_read) VALUES (?, 'system', ?, 0)")
                            ->execute([(int)$confRow['client_id'], $confText]);
                    }
                }
            }
            $toast_msg = "Deposit verified, appointment confirmed, and client notified!";
        } elseif ($action === 'set_pending') {
            $sql = $hasPaymentStatus
                ? "UPDATE appointments SET status = 'Pending Review', payment_status = 'Pending Verification' WHERE id = ?"
                : "UPDATE appointments SET status = 'Pending Review' WHERE id = ?";
            $pdo->prepare($sql)->execute([$appt_id]);
            $toast_msg = "Appointment set back to Pending review.";
        } elseif ($action === 'mark_completed') {
            $pdo->prepare("UPDATE appointments SET status = 'Completed' WHERE id = ?")->execute([$appt_id]);
            $toast_msg = "Session marked as completed.";
        } elseif ($action === 'revert_confirmed') {
            $pdo->prepare("UPDATE appointments SET status = 'Confirmed' WHERE id = ?")->execute([$appt_id]);
            $toast_msg = "Completion undone — appointment reverted to Confirmed.";
        } elseif ($action === 'mark_no_show') {
            $pdo->prepare("UPDATE appointments SET status = 'No-Show' WHERE id = ?")->execute([$appt_id]);
            $toast_msg = "Appointment marked as No-Show for attendance tracking.";
        } elseif ($action === 'mark_late') {
            $pdo->prepare("UPDATE appointments SET status = 'Late' WHERE id = ?")->execute([$appt_id]);
            $toast_msg = "Appointment marked as Late.";
        } elseif ($action === 'reschedule_booking') {
            $newDate = trim($_POST['new_appointment_date'] ?? '');
            $newSlot = trim($_POST['new_time_slot'] ?? '');
            if ($newDate !== '' && $newSlot !== '') {
                $pdo->prepare("UPDATE appointments SET appointment_date = ?, time_slot = ? WHERE id = ?")
                    ->execute([$newDate, $newSlot, $appt_id]);

                if ($hasMessagesTable) {
                    $stmtRes = $pdo->prepare("SELECT client_id, service FROM appointments WHERE id = ? LIMIT 1");
                    $stmtRes->execute([$appt_id]);
                    $resRow = $stmtRes->fetch(PDO::FETCH_ASSOC);
                    if ($resRow && !empty($resRow['client_id'])) {
                        $resText = "Schedule Update: Your " . ($resRow['service'] ?? 'nail session') .
                                   " has been moved to " . date('M d, Y', strtotime($newDate)) . " at " . $newSlot . ".";
                        if ($hasSenderTypeCol) {
                            $pdo->prepare("INSERT INTO messages (client_id, sender_type, sender, message_text, is_read) VALUES (?, 'system', 'system', ?, 0)")
                                ->execute([(int)$resRow['client_id'], $resText]);
                        } else {
                            $pdo->prepare("INSERT INTO messages (client_id, sender, message_text, is_read) VALUES (?, 'system', ?, 0)")
                                ->execute([(int)$resRow['client_id'], $resText]);
                        }
                    }
                }
                $toast_msg = "Appointment rescheduled to " . date('M d, Y', strtotime($newDate)) . " (" . $newSlot . ").";
            } else {
                $toast_msg = "Please choose both a new date and time slot to reschedule.";
            }
        } elseif ($action === 'save_notes') {
            $noteText = trim($_POST['admin_notes'] ?? '');
            if ($hasAdminNotes) {
                $pdo->prepare("UPDATE appointments SET admin_notes = ? WHERE id = ?")
                    ->execute([$noteText !== '' ? $noteText : null, $appt_id]);
                $toast_msg = "Service notes / comments saved.";
            } else {
                $toast_msg = "Notes column not available on appointments table.";
            }
        } elseif ($action === 'send_reminder') {
            if ($hasReminderSent) {
                $pdo->prepare("UPDATE appointments SET reminder_sent = 1 WHERE id = ?")->execute([$appt_id]);
            }
            if ($hasMessagesTable) {
                $stmtInfo = $pdo->prepare("
                    SELECT a.client_id, a.service, a.appointment_date, a.time_slot
                    FROM appointments a WHERE a.id = ? LIMIT 1
                ");
                $stmtInfo->execute([$appt_id]);
                $apptInfo = $stmtInfo->fetch(PDO::FETCH_ASSOC);
                if ($apptInfo && !empty($apptInfo['client_id'])) {
                    $remText = "24-Hour Reminder: Your " . ($apptInfo['service'] ?? 'nail session') .
                               " at NailSync is scheduled for " .
                               (!empty($apptInfo['appointment_date']) ? date('M d, Y', strtotime($apptInfo['appointment_date'])) : 'soon') .
                               " (" . ($apptInfo['time_slot'] ?? '') . ").";
                    if ($hasSenderTypeCol) {
                        $pdo->prepare("INSERT INTO messages (client_id, sender_type, sender, message_text, is_read) VALUES (?, 'system', 'system', ?, 0)")
                            ->execute([(int)$apptInfo['client_id'], $remText]);
                    } else {
                        $pdo->prepare("INSERT INTO messages (client_id, sender, message_text, is_read) VALUES (?, 'system', ?, 0)")
                            ->execute([(int)$apptInfo['client_id'], $remText]);
                    }
                }
            }
            $toast_msg = "24-hour automated reminder logged & sent to client.";
        } elseif ($action === 'cancel_booking') {
            $sql = $hasPaymentStatus
                ? "UPDATE appointments SET status = 'Cancelled', payment_status = 'Rejected' WHERE id = ?"
                : "UPDATE appointments SET status = 'Cancelled' WHERE id = ?";
            $pdo->prepare($sql)->execute([$appt_id]);
            $toast_msg = "Appointment cancelled and time slot released.";
        }
    } elseif (isset($_POST['send_admin_message']) && $hasMessagesTable) {
        $targetClientId = (int)($_POST['client_id'] ?? 0);
        $msgText = trim($_POST['message_text'] ?? '');

        if ($msgText !== '') {
            $stmtMsg = $hasSenderTypeCol
                ? $pdo->prepare("INSERT INTO messages (client_id, sender_type, sender, message_text, is_read) VALUES (?, 'admin', 'admin', ?, 0)")
                : $pdo->prepare("INSERT INTO messages (client_id, sender, message_text, is_read) VALUES (?, 'admin', ?, 0)");
            if ($targetClientId > 0) {
                $stmtMsg->execute([$targetClientId, $msgText]);
                $toast_msg = "Studio message sent!";
            } else {
                $sentCount = 0;
                foreach ($clientsList as $cl) {
                    $stmtMsg->execute([(int)$cl['id'], $msgText]);
                    $sentCount++;
                }
                $toast_msg = $sentCount > 0
                    ? "General notice sent to $sentCount client(s)!"
                    : "No clients found to send a general notice to.";
            }
            $active_tab = 'messages';
        }
    } elseif (isset($_POST['delete_brochure_id'])) {
        $delBrochureId = (int)($_POST['delete_brochure_id'] ?? 0);
        if ($delBrochureId > 0) {
            try {
                $delStmt = $pdo->prepare("DELETE FROM service_brochure WHERE id = ?");
                $delStmt->execute([$delBrochureId]);
                $toast_msg = "Brochure design deleted.";
            } catch (PDOException $e) {
                $toast_msg = "Could not delete brochure item: " . $e->getMessage();
            }
        }
        $active_tab = 'brochure';
    } elseif (isset($_POST['save_brochure_item'])) {
        $brochureId  = (int)($_POST['brochure_id'] ?? 0);
        $category    = trim($_POST['category'] ?? 'Gel Manicure');
        $designTitle = trim($_POST['design_title'] ?? '');
        $nailShape   = trim($_POST['nail_shape'] ?? 'Almond');
        $description = trim($_POST['description'] ?? '');
        $totalPrice  = max(0, (float)($_POST['total_price'] ?? 350));
        $depositDed  = max(0, (float)($_POST['deposit_deduction'] ?? 150));

        if (!in_array($category, $allowedCategories, true)) {
            $category = 'Gel Manicure';
        }

        $photoFile = null;
        if ($brochureId > 0) {
            $curStmt = $pdo->prepare("SELECT inspo_photo FROM service_brochure WHERE id = ? LIMIT 1");
            $curStmt->execute([$brochureId]);
            $photoFile = $curStmt->fetchColumn() ?: null;
        }

        $uploadError = "";
        if (isset($_FILES['inspo_photo']) && $_FILES['inspo_photo']['error'] !== UPLOAD_ERR_NO_FILE) {
            if ($_FILES['inspo_photo']['error'] === UPLOAD_ERR_OK) {
                $tmpName = $_FILES['inspo_photo']['tmp_name'];
                $origName = $_FILES['inspo_photo']['name'];
                $ext = strtolower(pathinfo($origName, PATHINFO_EXTENSION));
                $allowedExt = ['jpg', 'jpeg', 'png', 'gif', 'webp'];
                if (in_array($ext, $allowedExt, true)) {
                    $dir = __DIR__ . '/uploads/brochure/';
                    if (!is_dir($dir)) {
                        @mkdir($dir, 0755, true);
                    }
                    $newFile = md5(time() . $origName) . '.' . $ext;
                    if (move_uploaded_file($tmpName, $dir . $newFile)) {
                        $photoFile = $newFile;
                    } else {
                        $uploadError = "Could not move uploaded file to ./uploads/brochure/.";
                    }
                } else {
                    $uploadError = "Invalid image type. Please upload JPG, JPEG, PNG, GIF, or WEBP.";
                }
            } else {
                $uploadError = "File upload error code: " . (int)$_FILES['inspo_photo']['error'];
            }
        }

        if ($uploadError !== "") {
            $toast_msg = $uploadError;
        } elseif ($designTitle === '') {
            $toast_msg = "Design title is required.";
        } else {
            try {
                if ($brochureId > 0) {
                    $updB = $pdo->prepare("
                        UPDATE service_brochure
                        SET category = ?, design_title = ?, nail_shape = ?, description = ?,
                            total_price = ?, deposit_deduction = ?, inspo_photo = ?
                        WHERE id = ?
                    ");
                    $updB->execute([$category, $designTitle, $nailShape, $description, $totalPrice, $depositDed, $photoFile, $brochureId]);
                    $toast_msg = "Brochure design updated!";
                } else {
                    $insB = $pdo->prepare("
                        INSERT INTO service_brochure
                            (category, design_title, nail_shape, description, total_price, deposit_deduction, inspo_photo)
                        VALUES (?, ?, ?, ?, ?, ?, ?)
                    ");
                    $insB->execute([$category, $designTitle, $nailShape, $description, $totalPrice, $depositDed, $photoFile]);
                    $toast_msg = "New brochure design added!";
                }
            } catch (PDOException $e) {
                $toast_msg = "Database error: " . $e->getMessage();
            }
        }
        $active_tab = 'brochure';
    }
}

// Fetch All Appointments joined with Client Info (Newest booked at Row 1, oldest at bottom)
$orderByClause = $hasCreatedAt ? "a.created_at DESC, a.id DESC" : "a.id DESC";
$stmtAll = $pdo->query("
    SELECT a.*,
           CONCAT_WS(' ', c.firstname, NULLIF(c.middlename, ''), c.surname) AS client_name,
           c.email AS client_email
    FROM appointments a
    LEFT JOIN clients c ON a.client_id = c.id
    ORDER BY {$orderByClause}
");
$all_appointments = $stmtAll->fetchAll(PDO::FETCH_ASSOC);

// Today's appointments (current server date)
$todayDate = date('Y-m-d');
$today_appointments = array_values(array_filter($all_appointments, function ($a) use ($todayDate) {
    return (string)($a['appointment_date'] ?? '') === $todayDate;
}));

// Fetch Brochure Items
$brochureItems = $pdo->query("SELECT * FROM service_brochure ORDER BY id DESC")->fetchAll(PDO::FETCH_ASSOC);

// Fetch Messages if table exists
$messagesList = [];
if ($hasMessagesTable) {
    $messagesList = $pdo->query("
        SELECT m.*,
               CONCAT_WS(' ', c.firstname, NULLIF(c.middlename, ''), c.surname) AS client_name,
               c.email AS client_email
        FROM messages m
        LEFT JOIN clients c ON m.client_id = c.id
        ORDER BY m.id DESC
        LIMIT 50
    ")->fetchAll(PDO::FETCH_ASSOC);
}

$pending_count = count(array_filter($all_appointments, function ($a) {
    $st = strtolower(trim((string)($a['status'] ?? 'Pending Review')));
    return in_array($st, ['pending', 'pending review', ''], true);
}));
$confirmed_count = count(array_filter($all_appointments, function ($a) {
    return strtolower(trim((string)($a['status'] ?? ''))) === 'confirmed';
}));
$total_revenue = array_sum(array_map(function ($a) use ($hasDepositAmount) {
    $status = strtolower(trim((string)($a['status'] ?? '')));
    $est    = (float)($a['estimated_price'] ?? 0);
    $dep    = $hasDepositAmount ? (float)($a['deposit_amount'] ?? 150) : 150;
    if ($status === 'completed') return $est;
    if ($status === 'confirmed') return $dep;
    return 0;
}, $all_appointments));

$pageTitles = [
    'overview'     => 'Studio Overview ✨',
    'appointments' => 'Appointments',
    'brochure'     => 'Brochure',
    'messages'     => 'Messages',
    'reports'      => 'Appointments & Studio Reports'
];
$currentPageTitle = $pageTitles[$active_tab] ?? 'Studio Overview ✨';
$showMetricsInitially = in_array($active_tab, ['overview', 'appointments'], true);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>NailSync - Admin Control Center</title>
    <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@300;400;500;600;700&display=swap" rel="stylesheet">
    <style>
        * { box-sizing: border-box; margin: 0; padding: 0; }
        body {
            font-family: 'Plus Jakarta Sans', sans-serif;
            background-color: #0f0710;
            color: #f3f4f6;
            display: flex;
            min-height: 100vh;
            overflow-x: hidden;
        }
        .ambient-blob-1 {
            position: fixed; top: -10vh; left: -10vw; width: 45vw; height: 45vw;
            background: radial-gradient(circle, rgba(236, 72, 153, 0.25) 0%, rgba(0,0,0,0) 70%);
            z-index: -2; border-radius: 50%; filter: blur(70px); pointer-events: none;
        }
        .sidebar {
            width: 245px;
            height: 100vh;
            position: sticky;
            top: 0;
            flex-shrink: 0;
            background: rgba(25, 15, 25, 0.85);
            backdrop-filter: blur(25px);
            border-right: 1px solid rgba(255, 255, 255, 0.1);
            padding: 20px 16px;
            display: flex;
            flex-direction: column;
            justify-content: space-between;
            overflow-y: auto;
        }
        .brand-header {
            display: flex;
            align-items: center;
            gap: 10px;
            margin-bottom: 14px;
        }
        .brand-logo {
            width: 34px;
            height: 34px;
            background: linear-gradient(135deg, #ec4899, #a855f7);
            border-radius: 11px;
            display: flex;
            justify-content: center;
            align-items: center;
            font-weight: 700;
            color: white;
            flex-shrink: 0;
        }
        .nav-list {
            list-style: none;
            display: flex;
            flex-direction: column;
            gap: 6px;
            margin-top: 8px;
        }
        .nav-list button {
            width: 100%;
            background: transparent;
            border: 1px solid transparent;
            color: rgba(255, 255, 255, 0.72);
            padding: 10px 12px;
            border-radius: 12px;
            font-family: 'Plus Jakarta Sans', sans-serif;
            font-size: 13px;
            font-weight: 500;
            text-align: left;
            cursor: pointer;
            transition: 0.2s;
        }
        .nav-list button.active, .nav-list button:hover {
            background: rgba(236, 72, 153, 0.18); color: #f472b6;
            border-color: rgba(236, 72, 153, 0.35);
        }
        .main-content { flex: 1; padding: 35px; overflow-y: auto; }
        .metrics-grid { display: grid; grid-template-columns: repeat(3, 1fr); gap: 20px; margin-bottom: 25px; }
        .metric-card {
            background: rgba(255, 255, 255, 0.05); border: 1px solid rgba(255, 255, 255, 0.1);
            border-radius: 22px; padding: 22px;
        }
        .metric-card h4 { font-size: 24px; font-weight: 700; color: #f472b6; margin-bottom: 4px; }
        .metric-card p { font-size: 12.5px; color: rgba(255,255,255,0.6); }
        .section-card {
            background: rgba(255, 255, 255, 0.05); border: 1px solid rgba(255, 255, 255, 0.1);
            border-radius: 24px; padding: 26px; overflow-x: auto; margin-bottom: 24px;
        }
        .filter-bar {
            display: grid;
            grid-template-columns: repeat(3, minmax(0, 1fr)) auto;
            gap: 12px;
            margin-top: 14px;
            margin-bottom: 6px;
            align-items: end;
        }
        .filter-group label {
            display: block;
            font-size: 11px;
            text-transform: uppercase;
            letter-spacing: 0.04em;
            color: rgba(255, 255, 255, 0.6);
            margin-bottom: 6px;
            font-weight: 600;
        }
        .filter-group select,
        .filter-group input[type="date"] {
            width: 100%;
            padding: 10px 12px;
            border-radius: 12px;
            border: 1px solid rgba(255, 255, 255, 0.15);
            background: rgba(255, 255, 255, 0.08);
            color: #fff;
            font-family: 'Plus Jakarta Sans', sans-serif;
            font-size: 13px;
        }
        .filter-group select option { background: #1a0f1a; color: #fff; }
        .report-controls-grid {
            display: grid;
            grid-template-columns: repeat(3, minmax(0, 1fr));
            gap: 14px;
            margin-top: 16px;
            align-items: end;
        }
        .report-actions-row {
            display: flex;
            flex-wrap: wrap;
            gap: 10px;
            margin-top: 16px;
            align-items: center;
        }
        .today-banner {
            display: flex;
            flex-wrap: wrap;
            justify-content: space-between;
            align-items: center;
            gap: 12px;
            padding: 16px 20px;
            border-radius: 18px;
            background: rgba(236, 72, 153, 0.12);
            border: 1px solid rgba(236, 72, 153, 0.32);
            margin-top: 14px;
        }
        .print-header {
            display: none;
        }
        .print-logo-highlight {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            padding: 6px;
            border-radius: 50%;
            background: linear-gradient(135deg, #fce7f3 0%, #fbcfe8 100%);
            box-shadow: 0 0 0 3px rgba(219, 39, 119, 0.22), 0 8px 20px rgba(219, 39, 119, 0.24);
            margin: 0 auto 10px auto;
            -webkit-print-color-adjust: exact;
            print-color-adjust: exact;
        }
        .print-logo-circle {
            width: 88px;
            height: 88px;
            border-radius: 50%;
            object-fit: cover;
            transform: scale(1.04);
            display: block;
            border: 2.5px solid #db2777;
            background-color: #ffffff;
            -webkit-print-color-adjust: exact;
            print-color-adjust: exact;
        }
        .report-header-bar {
            margin-top: 20px;
            padding-bottom: 10px;
            border-bottom: 1px solid rgba(255, 255, 255, 0.12);
            display: flex;
            flex-wrap: wrap;
            justify-content: space-between;
            align-items: center;
            gap: 10px;
        }
        .report-footer-summary {
            margin-top: 18px;
            padding-top: 14px;
            border-top: 1px solid rgba(255, 255, 255, 0.14);
            display: flex;
            flex-direction: column;
            align-items: flex-end;
            gap: 6px;
            text-align: right;
        }
        .report-total-line {
            font-size: 14px;
            font-weight: 700;
            color: #f472b6;
        }
        .report-system-note {
            width: 100%;
            text-align: center;
            margin-top: 4px;
            font-size: 12px;
            font-style: italic;
            color: rgba(255, 255, 255, 0.65);
        }
        table { width: 100%; border-collapse: collapse; margin-top: 15px; font-size: 13px; }
        th, td { text-align: left; padding: 14px 12px; border-bottom: 1px solid rgba(255,255,255,0.08); vertical-align: top; }
        th { color: rgba(255,255,255,0.5); font-weight: 600; font-size: 11.5px; text-transform: uppercase; }
        .btn-sm {
            padding: 7px 11px; border-radius: 10px; border: none; font-size: 11px;
            font-weight: 600; cursor: pointer; margin-right: 4px; margin-bottom: 4px;
            font-family: 'Plus Jakarta Sans', sans-serif;
        }
        .btn-verify { background: rgba(34, 197, 94, 0.2); color: #4ade80; border: 1px solid rgba(34, 197, 94, 0.4); }
        .btn-complete { background: rgba(168, 85, 247, 0.2); color: #c084fc; border: 1px solid rgba(168, 85, 247, 0.4); }
        .btn-remind { background: rgba(236, 72, 153, 0.2); color: #f472b6; border: 1px solid rgba(236, 72, 153, 0.4); }
        .btn-reschedule { background: rgba(56, 189, 248, 0.16); color: #7dd3fc; border: 1px solid rgba(56, 189, 248, 0.35); }
        .btn-note { background: rgba(255, 255, 255, 0.08); color: #f3f4f6; border: 1px solid rgba(255, 255, 255, 0.18); }
        .btn-pending { background: rgba(250, 204, 21, 0.14); color: #fde047; border: 1px solid rgba(250, 204, 21, 0.32); }
        .btn-noshow { background: rgba(251, 146, 60, 0.16); color: #fdba74; border: 1px solid rgba(251, 146, 60, 0.35); }
        .btn-cancel { background: rgba(239, 68, 68, 0.15); color: #f87171; border: 1px solid rgba(239, 68, 68, 0.3); }
        .note-preview {
            margin-top: 6px; padding: 6px 9px; border-radius: 9px;
            background: rgba(255, 255, 255, 0.04); border-left: 2px solid #f472b6;
            font-size: 11px; color: rgba(255, 255, 255, 0.75);
        }
        .logout-btn {
            display: block;
            text-align: center;
            padding: 10px 12px;
            margin-top: 10px;
            color: #f87171;
            background: rgba(239, 68, 68, 0.12);
            border: 1px solid rgba(248, 113, 113, 0.28);
            border-radius: 12px;
            text-decoration: none;
            font-size: 13px;
            font-weight: 600;
            flex-shrink: 0;
        }
        .toast {
            background: rgba(34, 197, 94, 0.2); border: 1px solid rgba(34, 197, 94, 0.4);
            color: #4ade80; padding: 12px 18px; border-radius: 14px; margin-bottom: 20px; font-size: 13px;
        }
        .msg-box {
            background: rgba(255, 255, 255, 0.04); border: 1px solid rgba(255, 255, 255, 0.08);
            border-radius: 16px; padding: 14px 18px; margin-bottom: 12px;
        }
        .form-row { display: grid; grid-template-columns: 1fr 2fr auto; gap: 12px; margin-top: 14px; }
        .brochure-form-grid { display: grid; grid-template-columns: repeat(2, 1fr); gap: 12px; margin-top: 14px; }
        .form-row select, .form-row input,
        .brochure-form-grid select, .brochure-form-grid input {
            padding: 11px 14px; border-radius: 12px; border: 1px solid rgba(255,255,255,0.15);
            background: rgba(255,255,255,0.08); color: #fff; font-family: 'Plus Jakarta Sans', sans-serif; font-size: 13px;
        }
        .form-row select option, .brochure-form-grid select option { background: #1a0f1a; color: #fff; }
        .brochure-thumb-sm { width: 48px; height: 48px; border-radius: 10px; object-fit: cover; border: 1px solid rgba(244,114,182,0.35); }
        .tab-panel { display: none; }
        .tab-panel.active { display: block; }

        .admin-modal-overlay {
            display: none; position: fixed; top: 0; left: 0; width: 100vw; height: 100vh;
            background: rgba(8, 4, 12, 0.78); backdrop-filter: blur(12px);
            justify-content: center; align-items: center; z-index: 9999; padding: 20px;
        }
        .admin-modal-card {
            background: #1b0d18; border: 1px solid rgba(255, 255, 255, 0.16);
            border-radius: 22px; padding: 24px; width: 440px; max-width: 100%; color: #fff;
            box-shadow: 0 24px 50px rgba(0, 0, 0, 0.65);
        }
        .admin-modal-title { font-size: 17px; font-weight: 700; color: #f472b6; margin-bottom: 6px; }
        .admin-modal-sub { font-size: 12px; color: rgba(255,255,255,0.6); margin-bottom: 16px; }
        .modal-field { margin-bottom: 14px; }
        .modal-field label { display: block; font-size: 12px; color: rgba(255,255,255,0.8); margin-bottom: 6px; }
        .modal-field input, .modal-field select, .modal-field textarea {
            width: 100%; padding: 10px 12px; border-radius: 12px;
            background: rgba(255,255,255,0.07); border: 1px solid rgba(255,255,255,0.15);
            color: #fff; font-family: 'Plus Jakarta Sans', sans-serif; font-size: 13px;
        }
        .modal-field select option { background: #1b0d18; color: #fff; }
        .modal-field textarea { min-height: 90px; resize: vertical; }
        .modal-actions { display: flex; justify-content: flex-end; gap: 8px; margin-top: 16px; }

        @media (max-width: 768px) {
            body { flex-direction: column; }
            .sidebar {
                width: 100%;
                height: auto;
                position: static;
                border-right: none;
                border-bottom: 1px solid rgba(255, 255, 255, 0.1);
            }
            .metrics-grid, .form-row, .brochure-form-grid, .filter-bar, .report-controls-grid { grid-template-columns: 1fr; }
        }

        @media print {
            @page {
                margin: 12mm;
            }
            body {
                display: block;
                background: #ffffff !important;
                color: #111827 !important;
                overflow: visible;
            }
            .ambient-blob-1,
            .sidebar,
            .toast,
            .no-print,
            .admin-modal-overlay {
                display: none !important;
            }
            .main-content {
                padding: 0 !important;
                overflow: visible !important;
            }
            .print-header {
                display: block !important;
                text-align: center;
                margin-bottom: 16px;
                padding-bottom: 12px;
                border-bottom: 2px solid #db2777;
            }
            .section-card {
                background: #ffffff !important;
                border: 1px solid #d1d5db !important;
                border-radius: 8px !important;
                padding: 16px !important;
                overflow: visible !important;
            }
            .report-header-bar {
                border-bottom: 1px solid #d1d5db !important;
            }
            .report-footer-summary {
                border-top: 1px solid #d1d5db !important;
            }
            .report-total-line {
                color: #111827 !important;
            }
            .report-system-note {
                color: #4b5563 !important;
            }
            th, td {
                color: #111827 !important;
                border-bottom: 1px solid #d1d5db !important;
                padding: 8px 10px !important;
            }
            th {
                color: #374151 !important;
            }
        }
    </style>
</head>
<body>
    <div class="ambient-blob-1"></div>

    <aside class="sidebar">
        <div>
            <div class="brand-header">
                <div class="brand-logo">N</div>
                <div>
                    <div style="font-weight:700; font-size:18px;">NailSync</div>
                    <div style="font-size:11px; color:#f472b6;">Admin Studio Panel</div>
                </div>
            </div>
            <ul class="nav-list">
                <li><button type="button" id="btn-tab-overview" class="<?php echo $active_tab === 'overview' ? 'active' : ''; ?>" onclick="switchAdminTab('overview')">📊 Studio Overview</button></li>
                <li><button type="button" id="btn-tab-appointments" class="<?php echo $active_tab === 'appointments' ? 'active' : ''; ?>" onclick="switchAdminTab('appointments')">💅 Appointments (<?php echo count($all_appointments); ?>)</button></li>
                <li><button type="button" id="btn-tab-brochure" class="<?php echo $active_tab === 'brochure' ? 'active' : ''; ?>" onclick="switchAdminTab('brochure')">📖 Brochure (<?php echo count($brochureItems); ?>)</button></li>
                <li><button type="button" id="btn-tab-messages" class="<?php echo $active_tab === 'messages' ? 'active' : ''; ?>" onclick="switchAdminTab('messages')">💬 Messages (<?php echo count($messagesList); ?>)</button></li>
                <li><button type="button" id="btn-tab-reports" class="<?php echo $active_tab === 'reports' ? 'active' : ''; ?>" onclick="switchAdminTab('reports')">🖨️ Reports</button></li>
            </ul>
        </div>
        <a href="logout.php" class="logout-btn">Log Out</a>
    </aside>

    <main class="main-content">
        <h2 id="adminPageHeading" style="margin-bottom:20px; font-size:22px;"><?php echo htmlspecialchars($currentPageTitle); ?></h2>

        <?php if ($toast_msg): ?>
            <div class="toast">✅ <?php echo htmlspecialchars($toast_msg); ?></div>
        <?php endif; ?>

        <div id="adminMetricsGrid" class="metrics-grid" style="<?php echo $showMetricsInitially ? '' : 'display:none;'; ?>">
            <div class="metric-card">
                <h4><?php echo $pending_count; ?></h4>
                <p>Pending Deposit Reviews</p>
            </div>
            <div class="metric-card">
                <h4><?php echo $confirmed_count; ?></h4>
                <p>Confirmed Upcoming Sessions</p>
            </div>
            <div class="metric-card">
                <h4>₱<?php echo number_format($total_revenue, 2); ?></h4>
                <p>Verified Deposits &amp; Completed Sales</p>
            </div>
        </div>

        <div id="panel-appointments" class="tab-panel <?php echo in_array($active_tab, ['overview', 'appointments'], true) ? 'active' : ''; ?>">
            <div class="section-card">
                <div style="display:flex; flex-wrap:wrap; justify-content:space-between; align-items:center; gap:8px;">
                    <h3 style="font-size:16px;">Client Appointments &amp; Deposit Verification</h3>
                    <span id="apptFilterSummary" style="font-size:12px; color:#f472b6;">Showing <?php echo count($all_appointments); ?> of <?php echo count($all_appointments); ?></span>
                </div>

                <div class="filter-bar">
                    <div class="filter-group">
                        <label for="filterServiceSelect">Filter by Service</label>
                        <select id="filterServiceSelect" onchange="applyAppointmentFilters()">
                            <option value="all">All Services</option>
                            <option value="gel manicure">Gel Manicure</option>
                            <option value="hard gel overlay / biab">Hard Gel Overlay / BIAB</option>
                            <option value="soft gel extensions">Soft Gel Extensions</option>
                        </select>
                    </div>

                    <div class="filter-group">
                        <label for="filterStatusSelect">Filter by Status / Action</label>
                        <select id="filterStatusSelect" onchange="applyAppointmentFilters()">
                            <option value="all">All Statuses</option>
                            <option value="pending review">Pending Review</option>
                            <option value="confirmed">Confirmed</option>
                            <option value="completed">Completed</option>
                            <option value="no-show">No-Show</option>
                            <option value="late">Late</option>
                            <option value="cancelled">Cancelled</option>
                        </select>
                    </div>

                    <div class="filter-group">
                        <label for="filterDateInput">Filter by Appointment Date</label>
                        <input type="date" id="filterDateInput" onchange="applyAppointmentFilters()">
                    </div>

                    <div>
                        <button type="button" class="btn-sm btn-note" style="padding:10px 14px; margin:0;" onclick="resetAppointmentFilters()">Reset</button>
                    </div>
                </div>

                <table>
                    <thead>
                        <tr>
                            <th>Client</th>
                            <th>Service</th>
                            <th>Date &amp; Slot</th>
                            <th>Est. Total / GCash Ref</th>
                            <th>Nail Design</th>
                            <th>Status</th>
                            <th>Actions</th>
                        </tr>
                    </thead>
                    <tbody id="appointmentsTableBody">
                        <?php if (empty($all_appointments)): ?>
                            <tr><td colspan="7" style="text-align:center; color:rgba(255,255,255,0.5);">No appointments found.</td></tr>
                        <?php else: ?>
                            <?php foreach ($all_appointments as $row): ?>
                                <?php
                                    $statusVal = $row['status'] ?? 'Pending Review';
                                    $stLower   = strtolower(trim($statusVal));
                                    $filterStatusKey = in_array($stLower, ['pending', 'pending review', ''], true) ? 'pending review' : $stLower;
                                    $svcFilterKey = normalizeServiceFilterKey((string)($row['service'] ?? ''));
                                    $apptDateRaw = (string)($row['appointment_date'] ?? '');
                                    $clientLabel = !empty(trim((string)($row['client_name'] ?? '')))
                                        ? $row['client_name']
                                        : 'Client #' . ($row['client_id'] ?? '');
                                    $noteVal = (string)($row['admin_notes'] ?? '');
                                ?>
                                <tr
                                    class="appt-row"
                                    data-service="<?php echo htmlspecialchars($svcFilterKey); ?>"
                                    data-status="<?php echo htmlspecialchars($filterStatusKey); ?>"
                                    data-date="<?php echo htmlspecialchars($apptDateRaw); ?>"
                                >
                                    <td>
                                        <b><?php echo htmlspecialchars($clientLabel); ?></b><br>
                                        <span style="font-size:11px; color:rgba(255,255,255,0.5);"><?php echo htmlspecialchars($row['client_email'] ?? ''); ?></span>
                                        <?php if ($noteVal !== ''): ?>
                                            <div class="note-preview">📝 <?php echo htmlspecialchars($noteVal); ?></div>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <?php echo htmlspecialchars($row['service'] ?? 'Nail Session'); ?><br>
                                        <span style="font-size:11px; color:#f472b6;"><?php echo htmlspecialchars(($row['nail_length'] ?? '') . ' • ' . ($row['nail_shape'] ?? '')); ?></span>
                                    </td>
                                    <td>
                                        <?php echo !empty($row['appointment_date']) ? date('M d, Y', strtotime($row['appointment_date'])) : 'N/A'; ?><br>
                                        <span style="font-size:11.5px; color:rgba(255,255,255,0.6);"><?php echo htmlspecialchars($row['time_slot'] ?? ''); ?></span>
                                    </td>
                                    <td>
                                        ₱<?php echo number_format((float)($row['estimated_price'] ?? 0), 2); ?><br>
                                        <span style="font-size:11px; color:#4ade80;">Ref: <?php echo htmlspecialchars($row['deposit_ref'] ?? ''); ?></span>
                                    </td>
                                    <td>
                                        <?php
                                            $pegRaw  = trim((string)($row['reference_photo'] ?? ''));
                                            $pegFile = basename($pegRaw);
                                            $pegUrl  = '';
                                            if ($pegFile !== '') {
                                                if (file_exists(__DIR__ . '/uploads/inspo/' . $pegFile)) {
                                                    $pegUrl = 'uploads/inspo/' . rawurlencode($pegFile);
                                                } elseif (file_exists(__DIR__ . '/uploads/brochure/' . $pegFile)) {
                                                    $pegUrl = 'uploads/brochure/' . rawurlencode($pegFile);
                                                } elseif (file_exists(__DIR__ . '/' . ltrim($pegRaw, '/'))) {
                                                    $pegUrl = ltrim($pegRaw, '/');
                                                }
                                            }
                                        ?>
                                        <?php if ($pegUrl !== ''): ?>
                                            <a href="<?php echo htmlspecialchars($pegUrl); ?>" target="_blank" style="color:#f472b6; text-decoration:underline;">Nail Design</a>
                                        <?php else: ?>
                                            <span style="color:rgba(255,255,255,0.4);">None</span>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <b><?php echo htmlspecialchars($statusVal); ?></b><br>
                                        <span style="font-size:11px; color:rgba(255,255,255,0.5);">
                                            <?php echo !empty($row['reminder_sent']) ? '🔔 24h Reminder Sent' : '⏳ Reminder Queued'; ?>
                                        </span>
                                    </td>
                                    <td>
                                        <form method="POST" style="display:inline;">
                                            <input type="hidden" name="appt_id" value="<?php echo (int)$row['id']; ?>">
                                            <?php if (in_array($stLower, ['pending', 'pending review', 'pending verification', ''], true)): ?>
                                                <button type="submit" name="admin_action" value="confirm_deposit" class="btn-sm btn-verify">Verify &amp; Confirm</button>
                                            <?php endif; ?>
                                            <?php if ($stLower === 'confirmed'): ?>
                                                <button type="submit" name="admin_action" value="mark_completed" class="btn-sm btn-complete">Complete</button>
                                                <button type="submit" name="admin_action" value="set_pending" class="btn-sm btn-pending">Set Pending</button>
                                                <?php if (empty($row['reminder_sent'])): ?>
                                                    <button type="submit" name="admin_action" value="send_reminder" class="btn-sm btn-remind">Send 24h Reminder</button>
                                                <?php endif; ?>
                                            <?php endif; ?>
                                            <?php if ($stLower === 'completed'): ?>
                                                <button type="submit" name="admin_action" value="revert_confirmed" class="btn-sm btn-pending">Undo Complete</button>
                                            <?php endif; ?>

                                            <button
                                                type="button"
                                                class="btn-sm btn-reschedule"
                                                onclick='openRescheduleModal(<?php echo (int)$row["id"]; ?>, <?php echo json_encode($clientLabel); ?>, <?php echo json_encode($row["appointment_date"] ?? ""); ?>, <?php echo json_encode($row["time_slot"] ?? "9:00 AM"); ?>)'
                                            >Reschedule</button>

                                            <button
                                                type="button"
                                                class="btn-sm btn-note"
                                                onclick='openNotesModal(<?php echo (int)$row["id"]; ?>, <?php echo json_encode($clientLabel); ?>, <?php echo json_encode($noteVal); ?>)'
                                            >Notes</button>

                                            <?php if (!in_array($stLower, ['cancelled', 'completed'], true)): ?>
                                                <?php if ($stLower !== 'no-show'): ?>
                                                    <button type="submit" name="admin_action" value="mark_no_show" class="btn-sm btn-noshow">No-Show</button>
                                                <?php endif; ?>
                                                <?php if ($stLower !== 'late'): ?>
                                                    <button type="submit" name="admin_action" value="mark_late" class="btn-sm btn-noshow">Late</button>
                                                <?php endif; ?>
                                                <button type="submit" name="admin_action" value="cancel_booking" class="btn-sm btn-cancel" onclick="return confirm('Cancel this appointment and release the time slot?');">Cancel</button>
                                            <?php endif; ?>
                                        </form>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                            <tr id="noFilterMatchRow" style="display:none;">
                                <td colspan="7" style="text-align:center; color:rgba(255,255,255,0.5);">No appointments match the selected filters.</td>
                            </tr>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>

        <div id="panel-brochure" class="tab-panel <?php echo in_array($active_tab, ['overview', 'brochure'], true) ? 'active' : ''; ?>">
            <div class="section-card">
                <h3 style="font-size:16px;">Nail Services Brochure Manager</h3>

                <form method="POST" enctype="multipart/form-data" class="brochure-form-grid">
                    <input type="hidden" name="active_tab" value="brochure">
                    <input type="hidden" id="brochureIdField" name="brochure_id" value="0">

                    <select id="brochureCategoryField" name="category" required>
                        <option value="Gel Manicure">Gel Manicure</option>
                        <option value="Hard Gel Overlay / BIAB">Hard Gel Overlay / BIAB</option>
                        <option value="Soft Gel Extensions">Soft Gel Extensions</option>
                    </select>

                    <input type="text" id="brochureTitleField" name="design_title" placeholder="Design title (e.g. Velvet Cat-Eye Set)" required>

                    <input type="text" id="brochureShapeField" name="nail_shape" placeholder="Nail shape title (e.g. Almond, Coffin, Square)" value="Almond" required>

                    <input type="number" step="0.01" min="0" id="brochurePriceField" name="total_price" placeholder="Total Price (e.g. 550.00)" required>

                    <input type="number" step="0.01" min="0" id="brochureDepositField" name="deposit_deduction" placeholder="Deposit Deduction (e.g. 150.00)" value="150.00" required>

                    <input type="text" id="brochureDescField" name="description" placeholder="Short description or nail design notes">

                    <input type="file" name="inspo_photo" accept="image/*">

                    <div style="display:flex; gap:8px; align-items:center;">
                        <button type="submit" name="save_brochure_item" class="btn-sm btn-verify" style="padding: 11px 16px; margin: 0;">Save Brochure Item</button>
                        <button type="button" onclick="resetBrochureForm()" class="btn-sm btn-cancel" style="padding: 11px 14px; margin: 0;">Clear</button>
                    </div>
                </form>

                <table>
                    <thead>
                        <tr>
                            <th>Photo</th>
                            <th>Category &amp; Design</th>
                            <th>Nail Shape</th>
                            <th>Total / After Deposit</th>
                            <th>Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($brochureItems)): ?>
                            <tr><td colspan="5" style="text-align:center; color:rgba(255,255,255,0.5);">No custom brochure items added yet.</td></tr>
                        <?php else: ?>
                            <?php foreach ($brochureItems as $bItem): ?>
                                <?php
                                    $totP = (float)($bItem['total_price'] ?? 0);
                                    $depP = (float)($bItem['deposit_deduction'] ?? 150);
                                    $balP = max(0, $totP - $depP);
                                ?>
                                <tr>
                                    <td>
                                        <?php if (!empty($bItem['inspo_photo']) && file_exists('./uploads/brochure/' . $bItem['inspo_photo'])): ?>
                                            <img src="<?php echo './uploads/brochure/' . htmlspecialchars($bItem['inspo_photo']); ?>" alt="" class="brochure-thumb-sm">
                                        <?php else: ?>
                                            <span style="color:rgba(255,255,255,0.4);">None</span>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <b><?php echo htmlspecialchars($bItem['design_title'] ?? ''); ?></b><br>
                                        <span style="font-size:11px; color:#f472b6;"><?php echo htmlspecialchars($bItem['category'] ?? ''); ?></span>
                                    </td>
                                    <td><?php echo htmlspecialchars($bItem['nail_shape'] ?? ''); ?></td>
                                    <td>
                                        ₱<?php echo number_format($totP, 2); ?><br>
                                        <span style="font-size:11px; color:#4ade80;">Balance after ₱<?php echo number_format($depP, 0); ?> deposit: ₱<?php echo number_format($balP, 2); ?></span>
                                    </td>
                                    <td>
                                        <button
                                            type="button"
                                            class="btn-sm btn-remind"
                                            onclick='editBrochureRow(<?php echo json_encode($bItem, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP); ?>)'
                                        >Edit</button>
                                        <form method="POST" style="display:inline;">
                                            <input type="hidden" name="active_tab" value="brochure">
                                            <input type="hidden" name="delete_brochure_id" value="<?php echo (int)$bItem['id']; ?>">
                                            <button type="submit" class="btn-sm btn-cancel">Delete</button>
                                        </form>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>

        <div id="panel-messages" class="tab-panel <?php echo in_array($active_tab, ['overview', 'messages'], true) ? 'active' : ''; ?>">
            <div class="section-card">
                <h3 style="font-size:16px;">Client Messages &amp; Studio Reminders</h3>

                <?php if ($hasMessagesTable): ?>
                    <form method="POST" class="form-row">
                        <input type="hidden" name="active_tab" value="messages">
                        <select name="client_id">
                            <option value="0">All Clients / General Notice</option>
                            <?php foreach ($clientsList as $cl): ?>
                                <option value="<?php echo (int)$cl['id']; ?>">
                                    <?php echo htmlspecialchars($cl['full_name'] ?: $cl['email']); ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                        <input type="text" name="message_text" placeholder="Write a reminder or reply to client..." required>
                        <button type="submit" name="send_admin_message" class="btn-sm btn-remind" style="padding: 11px 16px; margin: 0;">Send Message</button>
                    </form>

                    <div style="margin-top: 18px;">
                        <?php if (empty($messagesList)): ?>
                            <p style="color:rgba(255,255,255,0.5); font-size:13px;">No messages yet.</p>
                        <?php else: ?>
                            <?php foreach ($messagesList as $m): ?>
                                <?php
                                    $mBody   = $m['message_text'] ?? '';
                                    $mRole   = strtolower(trim((string)($m['sender_type'] ?? ($m['sender'] ?? 'admin'))));
                                    $mSender = !empty($m['client_name'])
                                        ? ($mRole . ' → ' . $m['client_name'])
                                        : ($mRole . ' (Client #' . ($m['client_id'] ?? '') . ')');
                                    $mTime   = $m['created_at'] ?? ($m['sent_at'] ?? '');
                                ?>
                                <div class="msg-box">
                                    <div style="display:flex; justify-content:space-between; font-size:12px; color:#f472b6; margin-bottom:4px;">
                                        <b><?php echo htmlspecialchars((string)$mSender); ?></b>
                                        <span style="color:rgba(255,255,255,0.45);"><?php echo htmlspecialchars((string)$mTime); ?></span>
                                    </div>
                                    <div style="font-size:13px; color:#f3f4f6;"><?php echo htmlspecialchars((string)$mBody); ?></div>
                                </div>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </div>
                <?php else: ?>
                    <p style="color:rgba(255,255,255,0.55); font-size:13px; margin-top:10px;">
                        No <code>messages</code> table detected yet in <code>nailsyncdb</code>.
                    </p>
                <?php endif; ?>
            </div>
        </div>

        <div id="panel-reports" class="tab-panel <?php echo $active_tab === 'reports' ? 'active' : ''; ?>">
            <div class="section-card">
                <div class="print-header">
                    <div class="print-logo-highlight">
                        <img src="<?php echo htmlspecialchars($printLogoUrl); ?>" alt="NailSync Logo" class="print-logo-circle">
                    </div>
                </div>

                <div class="no-print">
                    <h3 style="font-size:16px;">Appointment Reports &amp; Summary</h3>

                    <div class="today-banner">
                        <div>
                            <div style="font-size:12px; color:#f472b6; font-weight:600;">TODAY'S APPOINTMENTS (<?php echo htmlspecialchars(date('M d, Y')); ?>)</div>
                            <div style="font-size:15px; font-weight:700; margin-top:2px;">
                                Total Client Appointments Today: <?php echo count($today_appointments); ?>
                            </div>
                        </div>
                        <button type="button" class="btn-sm btn-remind" style="padding:9px 14px; margin:0;" onclick="loadTodayReport()">
                            View Today's Appointments
                        </button>
                    </div>

                    <div class="report-controls-grid">
                        <div class="filter-group">
                            <label for="reportFromDate">From</label>
                            <input type="date" id="reportFromDate" value="<?php echo htmlspecialchars($todayDate); ?>">
                        </div>
                        <div class="filter-group">
                            <label for="reportToDate">To</label>
                            <input type="date" id="reportToDate" value="<?php echo htmlspecialchars($todayDate); ?>">
                        </div>
                        <div class="filter-group">
                            <label for="reportStatusFilter">Status Filter</label>
                            <select id="reportStatusFilter">
                                <option value="all">All Statuses</option>
                                <option value="pending review">Pending Review</option>
                                <option value="confirmed">Confirmed</option>
                                <option value="completed">Completed</option>
                                <option value="no-show">No-Show</option>
                                <option value="late">Late</option>
                                <option value="cancelled">Cancelled</option>
                            </select>
                        </div>
                    </div>

                    <div class="report-actions-row">
                        <button type="button" class="btn-sm btn-verify" style="padding:10px 16px; margin:0;" onclick="generateCustomReport()">
                            Generate Report
                        </button>
                        <button type="button" class="btn-sm btn-complete" style="padding:10px 16px; margin:0;" onclick="printGeneratedReport()">
                            Print Report
                        </button>
                    </div>
                </div>

                <div class="report-header-bar">
                    <b id="reportScopeLabel" style="font-size:15px; color:#f472b6;">
                        Today's Appointments Report (<?php echo htmlspecialchars(date('M d, Y')); ?>)
                    </b>
                </div>

                <table>
                    <thead>
                        <tr>
                            <th>No.</th>
                            <th>Client</th>
                            <th>Service &amp; Specs</th>
                            <th>Appointment Date &amp; Slot</th>
                            <th>Est. Total / Ref</th>
                            <th>Status</th>
                        </tr>
                    </thead>
                    <tbody id="reportTableBody"></tbody>
                </table>

                <div class="report-footer-summary">
                    <div id="reportTotalsBadge" class="report-total-line">
                        Total Clients: <?php echo count($today_appointments); ?>
                    </div>
                   <div class="report-system-note">
                        <p>This is a system generated report.</p>
                    </div>
                </div>
            </div>
        </div>
    </main>

    <div id="rescheduleModal" class="admin-modal-overlay" onclick="closeAdminModals()">
        <div class="admin-modal-card" onclick="event.stopPropagation()">
            <div class="admin-modal-title">Reschedule / Re-book Session</div>
            <div class="admin-modal-sub" id="rescheduleClientSub">Move appointment to a new date &amp; time slot.</div>
            <form method="POST">
                <input type="hidden" name="appt_id" id="rescheduleApptId" value="">
                <input type="hidden" name="admin_action" value="reschedule_booking">
                <div class="modal-field">
                    <label for="rescheduleDateInput">New Date</label>
                    <input type="date" id="rescheduleDateInput" name="new_appointment_date" required>
                </div>
                <div class="modal-field">
                    <label for="rescheduleSlotSelect">New Time Slot</label>
                    <select id="rescheduleSlotSelect" name="new_time_slot" required>
                        <option value="9:00 AM">9:00 AM</option>
                        <option value="1:30 PM">1:30 PM</option>
                        <option value="5:30 PM">5:30 PM</option>
                    </select>
                </div>
                <div class="modal-actions">
                    <button type="button" class="btn-sm btn-cancel" onclick="closeAdminModals()">Cancel</button>
                    <button type="submit" class="btn-sm btn-verify">Save New Schedule</button>
                </div>
            </form>
        </div>
    </div>

    <div id="notesModal" class="admin-modal-overlay" onclick="closeAdminModals()">
        <div class="admin-modal-card" onclick="event.stopPropagation()">
            <div class="admin-modal-title">Service Notes &amp; Comments</div>
            <div class="admin-modal-sub" id="notesClientSub">Record special requests, soak-off notes, or client preferences.</div>
            <form method="POST">
                <input type="hidden" name="appt_id" id="notesApptId" value="">
                <input type="hidden" name="admin_action" value="save_notes">
                <div class="modal-field">
                    <label for="notesTextarea">Studio Notes / Comments</label>
                    <textarea id="notesTextarea" name="admin_notes" placeholder="e.g. Needs gel removal first, prefers sheer pink base, late arrival note..."></textarea>
                </div>
                <div class="modal-actions">
                    <button type="button" class="btn-sm btn-cancel" onclick="closeAdminModals()">Cancel</button>
                    <button type="submit" class="btn-sm btn-verify">Save Notes</button>
                </div>
            </form>
        </div>
    </div>

    <?php
        $reportDataset = array_map(function ($a) {
            $statusVal = (string)($a['status'] ?? 'Pending Review');
            $stLower   = strtolower(trim($statusVal));
            $statusKey = in_array($stLower, ['pending', 'pending review', ''], true) ? 'pending review' : $stLower;
            $clientLabel = !empty(trim((string)($a['client_name'] ?? '')))
                ? (string)$a['client_name']
                : 'Client #' . (string)($a['client_id'] ?? '');
            return [
                'id'              => (int)($a['id'] ?? 0),
                'client_name'     => $clientLabel,
                'client_email'    => (string)($a['client_email'] ?? ''),
                'service'         => (string)($a['service'] ?? 'Nail Session'),
                'nail_length'     => (string)($a['nail_length'] ?? ''),
                'nail_shape'      => (string)($a['nail_shape'] ?? ''),
                'appointment_date'=> (string)($a['appointment_date'] ?? ''),
                'time_slot'       => (string)($a['time_slot'] ?? ''),
                'estimated_price' => (float)($a['estimated_price'] ?? 0),
                'deposit_ref'     => (string)($a['deposit_ref'] ?? ''),
                'status'          => $statusVal,
                'status_key'      => $statusKey,
            ];
        }, $all_appointments);
    ?>

    <script>
        const nailsyncReportData = <?php echo json_encode($reportDataset, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP); ?>;
        const nailsyncTodayDate  = <?php echo json_encode($todayDate); ?>;

        const adminTabHeadings = {
            overview: 'Studio Overview ✨',
            appointments: 'Appointments',
            brochure: 'Brochure',
            messages: 'Messages',
            reports: 'Appointments & Studio Reports'
        };

        function switchAdminTab(tab) {
            document.querySelectorAll('.nav-list button').forEach(b => b.classList.remove('active'));
            var activeBtn = document.getElementById('btn-tab-' + tab);
            if (activeBtn) activeBtn.classList.add('active');

            var headingEl = document.getElementById('adminPageHeading');
            if (headingEl) {
                headingEl.textContent = adminTabHeadings[tab] || adminTabHeadings.overview;
            }

            var metricsEl = document.getElementById('adminMetricsGrid');
            if (metricsEl) {
                metricsEl.style.display = (tab === 'overview' || tab === 'appointments') ? '' : 'none';
            }

            var apptPanel = document.getElementById('panel-appointments');
            var broPanel  = document.getElementById('panel-brochure');
            var msgPanel  = document.getElementById('panel-messages');
            var repPanel  = document.getElementById('panel-reports');

            apptPanel.classList.remove('active');
            broPanel.classList.remove('active');
            msgPanel.classList.remove('active');
            repPanel.classList.remove('active');

            if (tab === 'overview') {
                apptPanel.classList.add('active');
                broPanel.classList.add('active');
                msgPanel.classList.add('active');
            } else if (tab === 'appointments') {
                apptPanel.classList.add('active');
            } else if (tab === 'brochure') {
                broPanel.classList.add('active');
            } else if (tab === 'messages') {
                msgPanel.classList.add('active');
            } else if (tab === 'reports') {
                repPanel.classList.add('active');
            }
        }

        function applyAppointmentFilters() {
            var svcSel  = document.getElementById('filterServiceSelect');
            var stSel   = document.getElementById('filterStatusSelect');
            var dateInp = document.getElementById('filterDateInput');

            var selService = svcSel ? svcSel.value : 'all';
            var selStatus  = stSel ? stSel.value : 'all';
            var selDate    = dateInp ? dateInp.value : '';

            var rows = document.querySelectorAll('#appointmentsTableBody .appt-row');
            var totalRows = rows.length;
            var visibleCount = 0;

            rows.forEach(function(row) {
                var rSvc    = row.getAttribute('data-service') || '';
                var rStatus = row.getAttribute('data-status') || '';
                var rDate   = row.getAttribute('data-date') || '';

                var matchSvc    = (selService === 'all') || (rSvc === selService);
                var matchStatus = (selStatus === 'all') || (rStatus === selStatus);
                var matchDate   = (selDate === '') || (rDate === selDate);

                if (matchSvc && matchStatus && matchDate) {
                    row.style.display = '';
                    visibleCount++;
                } else {
                    row.style.display = 'none';
                }
            });

            var noMatchRow = document.getElementById('noFilterMatchRow');
            if (noMatchRow) {
                noMatchRow.style.display = (totalRows > 0 && visibleCount === 0) ? '' : 'none';
            }

            var summaryEl = document.getElementById('apptFilterSummary');
            if (summaryEl) {
                summaryEl.textContent = 'Showing ' + visibleCount + ' of ' + totalRows;
            }
        }

        function resetAppointmentFilters() {
            var svcSel  = document.getElementById('filterServiceSelect');
            var stSel   = document.getElementById('filterStatusSelect');
            var dateInp = document.getElementById('filterDateInput');
            if (svcSel) svcSel.value = 'all';
            if (stSel) stSel.value = 'all';
            if (dateInp) dateInp.value = '';
            applyAppointmentFilters();
        }

        function escapeHtml(str) {
            return String(str || '')
                .replace(/&/g, '&amp;')
                .replace(/</g, '&lt;')
                .replace(/>/g, '&gt;')
                .replace(/"/g, '&quot;')
                .replace(/'/g, '&#039;');
        }

        function formatPeso(amount) {
            var num = Number(amount || 0);
            return '₱' + num.toLocaleString('en-PH', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
        }

        function renderReportRows(rows, scopeText) {
            var tbody = document.getElementById('reportTableBody');
            var scopeEl = document.getElementById('reportScopeLabel');
            var totalsEl = document.getElementById('reportTotalsBadge');

            if (scopeEl) scopeEl.textContent = scopeText;

            var estSum = rows.reduce(function(acc, item) {
                return acc + Number(item.estimated_price || 0);
            }, 0);

            if (totalsEl) {
                totalsEl.textContent = 'Total Clients: ' + rows.length + ' • Est. Total: ' + formatPeso(estSum);
            }

            if (!tbody) return;

            if (rows.length === 0) {
                tbody.innerHTML = '<tr><td colspan="6" style="text-align:center; color:rgba(255,255,255,0.5);">No appointments found for this selection.</td></tr>';
                return;
            }

            var html = '';
            rows.forEach(function(item, idx) {
                var specs = [item.nail_length, item.nail_shape].filter(Boolean).join(' • ');
                html += '<tr>' +
                    '<td>' + (idx + 1) + '</td>' +
                    '<td><b>' + escapeHtml(item.client_name) + '</b><br><span style="font-size:11px; opacity:0.7;">' + escapeHtml(item.client_email) + '</span></td>' +
                    '<td>' + escapeHtml(item.service) + (specs ? '<br><span style="font-size:11px; color:#f472b6;">' + escapeHtml(specs) + '</span>' : '') + '</td>' +
                    '<td>' + escapeHtml(item.appointment_date || 'N/A') + '<br><span style="font-size:11.5px; opacity:0.75;">' + escapeHtml(item.time_slot) + '</span></td>' +
                    '<td>' + formatPeso(item.estimated_price) + (item.deposit_ref ? '<br><span style="font-size:11px; color:#4ade80;">Ref: ' + escapeHtml(item.deposit_ref) + '</span>' : '') + '</td>' +
                    '<td><b>' + escapeHtml(item.status) + '</b></td>' +
                    '</tr>';
            });
            tbody.innerHTML = html;
        }

        function loadTodayReport() {
            var fromInp = document.getElementById('reportFromDate');
            var toInp   = document.getElementById('reportToDate');
            var stSel   = document.getElementById('reportStatusFilter');
            if (fromInp) fromInp.value = nailsyncTodayDate;
            if (toInp) toInp.value = nailsyncTodayDate;
            if (stSel) stSel.value = 'all';

            var todayRows = nailsyncReportData.filter(function(item) {
                return item.appointment_date === nailsyncTodayDate;
            });
            renderReportRows(todayRows, "Today's Appointments Report (" + nailsyncTodayDate + ")");
        }

        function generateCustomReport() {
            var fromDate = (document.getElementById('reportFromDate') || {}).value || '';
            var toDate   = (document.getElementById('reportToDate') || {}).value || '';
            var stFilter = (document.getElementById('reportStatusFilter') || {}).value || 'all';

            if (fromDate && toDate && fromDate > toDate) {
                alert('The "From" date cannot be later than the "To" date.');
                return;
            }

            var filtered = nailsyncReportData.filter(function(item) {
                var d = item.appointment_date || '';
                if (fromDate && (!d || d < fromDate)) return false;
                if (toDate && (!d || d > toDate)) return false;
                if (stFilter !== 'all' && item.status_key !== stFilter) return false;
                return true;
            });

            var rangeLabel = 'Appointments Report';
            if (fromDate && toDate) {
                rangeLabel = (fromDate === toDate)
                    ? 'Appointments Report (' + fromDate + ')'
                    : 'Appointments Report (' + fromDate + ' to ' + toDate + ')';
            } else if (fromDate) {
                rangeLabel = 'Appointments Report (From ' + fromDate + ')';
            } else if (toDate) {
                rangeLabel = 'Appointments Report (Up to ' + toDate + ')';
            }

            if (stFilter !== 'all') {
                rangeLabel += ' • Status: ' + stFilter.toUpperCase();
            }

            renderReportRows(filtered, rangeLabel);
        }

        function printGeneratedReport() {
            switchAdminTab('reports');
            window.print();
        }

        function openRescheduleModal(apptId, clientName, currentDate, currentSlot) {
            document.getElementById('rescheduleApptId').value = apptId;
            document.getElementById('rescheduleClientSub').textContent = 'Client: ' + (clientName || 'Client');
            document.getElementById('rescheduleDateInput').value = currentDate || '';
            document.getElementById('rescheduleSlotSelect').value = currentSlot || '9:00 AM';
            document.getElementById('rescheduleModal').style.display = 'flex';
        }

        function openNotesModal(apptId, clientName, existingNote) {
            document.getElementById('notesApptId').value = apptId;
            document.getElementById('notesClientSub').textContent = 'Client: ' + (clientName || 'Client');
            document.getElementById('notesTextarea').value = existingNote || '';
            document.getElementById('notesModal').style.display = 'flex';
        }

        function closeAdminModals() {
            document.getElementById('rescheduleModal').style.display = 'none';
            document.getElementById('notesModal').style.display = 'none';
        }

        function editBrochureRow(item) {
            document.getElementById('brochureIdField').value = item.id || 0;
            document.getElementById('brochureCategoryField').value = item.category || 'Gel Manicure';
            document.getElementById('brochureTitleField').value = item.design_title || '';
            document.getElementById('brochureShapeField').value = item.nail_shape || 'Almond';
            document.getElementById('brochurePriceField').value = item.total_price || '';
            document.getElementById('brochureDepositField').value = item.deposit_deduction || '150.00';
            document.getElementById('brochureDescField').value = item.description || '';
            switchAdminTab('brochure');
        }

        function resetBrochureForm() {
            document.getElementById('brochureIdField').value = 0;
            document.getElementById('brochureTitleField').value = '';
            document.getElementById('brochureShapeField').value = 'Almond';
            document.getElementById('brochurePriceField').value = '';
            document.getElementById('brochureDepositField').value = '150.00';
            document.getElementById('brochureDescField').value = '';
        }

        loadTodayReport();
        switchAdminTab(<?php echo json_encode($active_tab); ?>);
    </script>
</body>
</html>
