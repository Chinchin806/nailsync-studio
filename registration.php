<?php
session_start();
require_once 'db.php';

$message = "";
$alert_class = "alert-success";

// Ensure province and municipality columns exist if your clients table was created earlier
try {
    $pdo->exec("ALTER TABLE `clients` ADD COLUMN IF NOT EXISTS `province` VARCHAR(80) NOT NULL DEFAULT ''");
    $pdo->exec("ALTER TABLE `clients` ADD COLUMN IF NOT EXISTS `municipality` VARCHAR(80) NOT NULL DEFAULT ''");
} catch (PDOException $e) {
    // Ignore if already exists or MySQL version doesn't support IF NOT EXISTS on ADD COLUMN
}

if ($_SERVER["REQUEST_METHOD"] == "POST" && isset($_POST['action']) && $_POST['action'] == 'register') {
    $firstname    = trim((string)($_POST['firstname'] ?? ''));
    $middlename   = trim((string)($_POST['middlename'] ?? ''));
    $surname      = trim((string)($_POST['surname'] ?? ''));
    $contact      = preg_replace('/\D/', '', trim((string)($_POST['contact'] ?? '')));
    $province     = trim((string)($_POST['province'] ?? ''));
    $municipality = trim((string)($_POST['municipality'] ?? ''));
    $barangay     = trim((string)($_POST['barangay'] ?? ''));
    $street       = trim((string)($_POST['street'] ?? ''));
    $email        = trim((string)($_POST['email'] ?? ''));
    $password     = (string)($_POST['password'] ?? '');
    $confirm_pwd  = (string)($_POST['confirm_password'] ?? '');
    $agree_terms  = isset($_POST['agree_terms']);
    $profile_pic  = 'default.png';
    $upload_note  = "";

    if ($province === '__other__') {
        $province = '';
    }
    if ($municipality === '__other__') {
        $municipality = '';
    }
    if ($barangay === '__other__') {
        $barangay = '';
    }

    if (!$agree_terms) {
        $message = "You must agree to the Terms & Conditions and Data Privacy Notice.";
        $alert_class = "alert-danger";
    }

    if (empty($message) && isset($_FILES['profile_pic']) && $_FILES['profile_pic']['error'] !== UPLOAD_ERR_NO_FILE) {
        if ($_FILES['profile_pic']['error'] === UPLOAD_ERR_OK) {
            $fileTmpPath = $_FILES['profile_pic']['tmp_name'];
            $fileName    = $_FILES['profile_pic']['name'];
            $fileExtension = strtolower(pathinfo($fileName, PATHINFO_EXTENSION));
            $allowedExtensions = ['jpg', 'jpeg', 'png', 'gif', 'webp'];

            if (in_array($fileExtension, $allowedExtensions)) {
                $uploadFileDir = __DIR__ . '/uploads/';
                if (!is_dir($uploadFileDir)) {
                    @mkdir($uploadFileDir, 0775, true);
                }

                if (is_dir($uploadFileDir) && is_writable($uploadFileDir)) {
                    $newFileName = md5(time() . $fileName . bin2hex(random_bytes(4))) . '.' . $fileExtension;
                    if (@move_uploaded_file($fileTmpPath, $uploadFileDir . $newFileName)) {
                        $profile_pic = $newFileName;
                    } else {
                        $upload_note = " (Profile photo could not be saved on this server; default avatar was used.)";
                    }
                } else {
                    $upload_note = " (Profile photo storage is read-only on this server; default avatar was used.)";
                }
            } else {
                $message = "Invalid image format. Allowed: JPG, JPEG, PNG, WEBP, GIF.";
                $alert_class = "alert-danger";
            }
        } else {
            $upload_note = " (Profile photo upload was skipped; default avatar was used.)";
        }
    }

    if (empty($message)) {
        if (!preg_match('/^[0-9]{11}$/', $contact)) {
            $message = "Contact number must be 11 digits (numbers only).";
            $alert_class = "alert-danger";
        } elseif ($password !== $confirm_pwd) {
            $message = "Passwords do not match!";
            $alert_class = "alert-danger";
        } else {
            $stmtCheck = $pdo->prepare("SELECT id FROM clients WHERE email = ?");
            $stmtCheck->execute([$email]);

            if ($stmtCheck->rowCount() > 0) {
                $message = "This email address is already registered!";
                $alert_class = "alert-danger";
            } else {
                $hashed_password = password_hash($password, PASSWORD_DEFAULT);
                $insertStmt = $pdo->prepare("INSERT INTO clients (firstname, middlename, surname, contact, province, municipality, barangay, street, email, password, role, profile_pic) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'client', ?)");
                if ($insertStmt->execute([$firstname, $middlename, $surname, $contact, $province, $municipality, $barangay, $street, $email, $hashed_password, $profile_pic])) {
                    $message = "Registration successful! You may now log in." . $upload_note;
                    $alert_class = "alert-success";
                } else {
                    $message = "Failed to register account. Please try again.";
                    $alert_class = "alert-danger";
                }
            }
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>NailSync - Sign Up</title>
    <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@300;400;500;600;700&display=swap" rel="stylesheet">
    <style>
        * { box-sizing: border-box; margin: 0; padding: 0; }
        body {
            font-family: 'Plus Jakarta Sans', sans-serif;
            min-height: 100vh; display: flex; justify-content: center; align-items: center;
            position: relative; background-color: #120a10; padding: 20px;
        }
        .collage-bg { position: fixed; top: 0; left: 0; width: 100vw; height: 100vh; object-fit: cover; z-index: -3; filter: brightness(0.85) contrast(1.1); }
        .ambient-blob-1 { position: fixed; top: -15vh; left: -10vw; width: 50vw; height: 50vw; background: radial-gradient(circle, rgba(236, 72, 153, 0.45) 0%, rgba(140, 40, 70, 0) 70%); z-index: -2; border-radius: 50%; filter: blur(60px); pointer-events: none; }
        .ambient-blob-2 { position: fixed; bottom: -15vh; right: -10vw; width: 50vw; height: 50vw; background: radial-gradient(circle, rgba(244, 114, 182, 0.35) 0%, rgba(120, 20, 50, 0) 70%); z-index: -2; border-radius: 50%; filter: blur(60px); pointer-events: none; }
        .bg-overlay { position: fixed; top: 0; left: 0; width: 100%; height: 100%; background: rgba(20, 10, 15, 0.45); backdrop-filter: blur(12px); -webkit-backdrop-filter: blur(12px); z-index: -1; }

        .ios-glass-card {
            background: rgba(255, 255, 255, 0.12);
            backdrop-filter: blur(25px) saturate(180%);
            -webkit-backdrop-filter: blur(25px) saturate(180%);
            border: 1px solid rgba(255, 255, 255, 0.25);
            border-radius: 32px;
            padding: 36px 42px;
            width: 580px;
            max-width: 100%;
            max-height: 90vh;
            overflow-y: auto;
            box-shadow: 0 30px 60px rgba(0, 0, 0, 0.4), inset 0 1px 0 rgba(255, 255, 255, 0.4);
            color: #fff;
        }
        .ios-glass-card::-webkit-scrollbar { width: 5px; }
        .ios-glass-card::-webkit-scrollbar-thumb { background: rgba(255, 255, 255, 0.2); border-radius: 10px; }

        .brand-header { text-align: center; margin-bottom: 24px; }
        .brand-header h1 { font-size: 24px; font-weight: 700; color: #fff; margin-bottom: 4px; }
        .brand-header p { font-size: 13px; color: rgba(255, 255, 255, 0.75); }

        .auth-switch { display: flex; background: rgba(0, 0, 0, 0.2); padding: 4px; border-radius: 16px; margin-bottom: 24px; border: 1px solid rgba(255, 255, 255, 0.08); }
        .auth-switch a { flex: 1; text-align: center; padding: 10px; font-size: 13px; font-weight: 600; color: rgba(255, 255, 255, 0.6); text-decoration: none; border-radius: 12px; transition: 0.3s; }
        .auth-switch a.active { background: rgba(255, 255, 255, 0.2); color: #fff; }

        .profile-upload-wrapper { display: flex; flex-direction: column; align-items: center; margin-bottom: 20px; }
        .avatar-preview-box { width: 85px; height: 85px; border-radius: 50%; border: 2px solid #ec4899; padding: 3px; background: rgba(255,255,255,0.1); box-shadow: 0 8px 20px rgba(236, 72, 153, 0.3); margin-bottom: 8px; }
        .avatar-preview-box img { width: 100%; height: 100%; border-radius: 50%; object-fit: cover; display: block; }
        .upload-label { display: inline-flex; align-items: center; gap: 6px; font-size: 12px; font-weight: 600; color: #f472b6; background: rgba(236, 72, 153, 0.15); border: 1px dashed rgba(236, 72, 153, 0.4); padding: 6px 14px; border-radius: 20px; cursor: pointer; transition: 0.2s; }
        .upload-label:hover { background: rgba(236, 72, 153, 0.3); color: #fff; }
        #profile_pic { display: none; }

        .section-label { font-size: 11px; font-weight: 600; color: #f472b6; margin: 15px 0 6px 4px; text-transform: uppercase; letter-spacing: 0.8px; }

        .input-group { position: relative; margin-bottom: 14px; }
        .input-group input,
        .input-group select {
            width: 100%; padding: 14px 16px 14px 44px;
            background: rgba(255, 255, 255, 0.08) !important;
            border: 1px solid rgba(255, 255, 255, 0.15);
            border-radius: 18px; font-size: 13.5px; color: #fff !important;
            font-family: 'Plus Jakarta Sans', sans-serif; outline: none; transition: 0.3s;
        }
        .input-group select {
            appearance: none;
            -webkit-appearance: none;
            padding-right: 38px;
            cursor: pointer;
            background-image: linear-gradient(45deg, transparent 50%, rgba(255,255,255,0.75) 50%), linear-gradient(135deg, rgba(255,255,255,0.75) 50%, transparent 50%);
            background-position: calc(100% - 18px) calc(50% - 2px), calc(100% - 13px) calc(50% - 2px);
            background-size: 5px 5px, 5px 5px;
            background-repeat: no-repeat;
        }
        .input-group select option {
            background-color: #1e1220;
            color: #fff;
        }
        .input-group input::placeholder { color: rgba(255, 255, 255, 0.45); }
        .input-group input:focus,
        .input-group select:focus {
            background: rgba(255, 255, 255, 0.15) !important;
            border-color: rgba(244, 114, 182, 0.8);
            box-shadow: 0 0 15px rgba(236, 72, 153, 0.3);
        }
        .input-group input:-webkit-autofill,
        .input-group input:-webkit-autofill:hover,
        .input-group input:-webkit-autofill:focus,
        .input-group input:-webkit-autofill:active {
            -webkit-background-clip: text !important;
            -webkit-text-fill-color: #ffffff !important;
            transition: background-color 5000s ease-in-out 0s;
            box-shadow: inset 0 0 20px rgba(0, 0, 0, 0.2) !important;
        }
        .icon-left { position: absolute; left: 15px; top: 50%; transform: translateY(-50%); font-size: 15px; color: rgba(255, 255, 255, 0.7); z-index: 2; pointer-events: none; }

        .row-group { display: flex; gap: 12px; }
        .row-group .input-group.col-middle { flex: 1.25; }
        .row-group .input-group.col-surname { flex: 1; }
        .row-group .input-group.half-col { flex: 1; }

        .custom-address-input { margin-top: 8px; }

        .password-strength { font-size: 11px; margin: -4px 0 12px 12px; color: rgba(255,255,255,0.6); }
        .strength-meter { height: 4px; width: 100%; background: rgba(255,255,255,0.15); border-radius: 2px; margin-top: 4px; overflow: hidden; }
        .strength-fill { height: 100%; width: 0%; transition: width 0.3s, background 0.3s; }

        .legal-consent-box {
            background: rgba(255, 255, 255, 0.05);
            border: 1px solid rgba(255, 255, 255, 0.12);
            border-radius: 16px;
            padding: 14px 16px;
            margin: 14px 0 16px 0;
            font-size: 12px;
            color: rgba(255, 255, 255, 0.8);
            line-height: 1.5;
        }
        .legal-check-row { display: flex; align-items: flex-start; gap: 10px; cursor: pointer; }
        .legal-check-row input[type="checkbox"] { accent-color: #ec4899; width: 16px; height: 16px; margin-top: 2px; cursor: pointer; flex-shrink: 0; }
        .legal-link { color: #f472b6; font-weight: 600; text-decoration: underline; cursor: pointer; }
        .legal-link:hover { color: #fff; }
        .privacy-subtext { margin-top: 8px; padding-top: 8px; border-top: 1px solid rgba(255, 255, 255, 0.08); font-size: 11px; color: rgba(255, 255, 255, 0.6); }

        .ios-btn { width: 100%; background: linear-gradient(135deg, #ec4899, #db2777); color: white; border: none; padding: 15px; border-radius: 18px; font-size: 15px; font-weight: 600; cursor: pointer; box-shadow: 0 8px 20px rgba(236, 72, 153, 0.4); transition: 0.3s; }
        .ios-btn:hover { transform: translateY(-2px); box-shadow: 0 12px 25px rgba(236, 72, 153, 0.6); }
        .alert { font-size: 12.5px; padding: 12px; border-radius: 14px; margin-bottom: 18px; text-align: center; }
        .alert-success { background: rgba(34, 197, 94, 0.2); border: 1px solid rgba(34, 197, 94, 0.4); color: #4ade80; }
        .alert-danger { background: rgba(239, 68, 68, 0.2); border: 1px solid rgba(239, 68, 68, 0.4); color: #f87171; }

        .legal-modal-overlay {
            display: none; position: fixed; top: 0; left: 0; width: 100vw; height: 100vh;
            background: rgba(10, 5, 12, 0.78); backdrop-filter: blur(14px);
            justify-content: center; align-items: center; z-index: 9999; padding: 20px;
        }
        .legal-modal-card {
            background: rgba(30, 18, 32, 0.96); border: 1px solid rgba(255, 255, 255, 0.2);
            border-radius: 26px; padding: 28px; width: 520px; max-width: 100%;
            max-height: 82vh; overflow-y: auto; color: #f3f4f6;
            box-shadow: 0 25px 50px rgba(0, 0, 0, 0.6);
        }
        .legal-modal-card h3 { color: #f472b6; font-size: 18px; margin-bottom: 12px; }
        .legal-modal-card h4 { color: #fff; font-size: 13.5px; margin: 14px 0 6px 0; }
        .legal-modal-card p { font-size: 12.5px; color: rgba(255, 255, 255, 0.72); line-height: 1.6; }
    </style>
</head>
<body>
    <img src="background.png" class="collage-bg" alt="Nail Art Background">
    <div class="ambient-blob-1"></div>
    <div class="ambient-blob-2"></div>
    <div class="bg-overlay"></div>

    <div class="ios-glass-card">
        <div class="brand-header">
            <h1>NailSync ✨</h1>
            <p>Estancia, Iloilo • Client Sign Up</p>
        </div>

        <?php if($message != ""): ?>
            <div class="alert <?php echo $alert_class; ?>"><?php echo htmlspecialchars($message, ENT_QUOTES, 'UTF-8'); ?></div>
        <?php endif; ?>

        <div class="auth-switch">
            <a href="nailsync.php">Log In</a>
            <a class="active">Sign Up</a>
        </div>

        <form method="POST" action="registration.php" enctype="multipart/form-data">
            <input type="hidden" name="action" value="register">
            <div class="profile-upload-wrapper">
                <div class="avatar-preview-box">
                    <img id="preview-img" src="https://ui-avatars.com/api/?name=Nail+Sync&background=ec4899&color=fff" alt="Profile Preview">
                </div>
                <label for="profile_pic" class="upload-label"><span>📷</span> Attach Profile Photo</label>
                <input type="file" name="profile_pic" id="profile_pic" accept="image/*" onchange="previewImage(event)">
            </div>

            <div class="section-label">Client Full Name</div>
            <div class="input-group">
                <span class="icon-left">👤</span>
                <input type="text" name="firstname" placeholder="First name" required>
            </div>
            <div class="row-group">
                <div class="input-group col-middle">
                    <span class="icon-left">👤</span>
                    <input type="text" name="middlename" placeholder="Middle name (optional)">
                </div>
                <div class="input-group col-surname">
                    <span class="icon-left">👤</span>
                    <input type="text" name="surname" placeholder="Surname" required>
                </div>
            </div>

            <div class="section-label">Contact &amp; Address</div>
            <div class="input-group">
                <span class="icon-left">📱</span>
                <input
                    type="text"
                    name="contact"
                    id="contact-input"
                    placeholder="Contact number (11 digits, e.g. 09XXXXXXXXX)"
                    inputmode="numeric"
                    pattern="[0-9]{11}"
                    maxlength="11"
                    oninput="sanitizeContactInput(this)"
                    onpaste="handleContactPaste(event)"
                    required
                >
            </div>

            <div class="row-group">
                <div class="input-group half-col">
                    <span class="icon-left">🗺️</span>
                    <select id="province-select" name="province" onchange="handleProvinceChange()" required>
                        <option value="" disabled selected>Select Province</option>
                        <option value="Iloilo">Iloilo</option>
                        <option value="Capiz">Capiz</option>
                        <option value="Aklan">Aklan</option>
                        <option value="Antique">Antique</option>
                        <option value="Guimaras">Guimaras</option>
                        <option value="Negros Occidental">Negros Occidental</option>
                        <option value="Masbate">Masbate</option>
                        <option value="__other__">Other (type manually)</option>
                    </select>
                    <input type="text" id="province-custom" class="custom-address-input" placeholder="Enter province" style="display:none;">
                </div>
                <div class="input-group half-col">
                    <span class="icon-left">🏙️</span>
                    <select id="municipality-select" name="municipality" onchange="handleMunicipalityChange()" required>
                        <option value="" disabled selected>Select Municipality</option>
                    </select>
                    <input type="text" id="municipality-custom" class="custom-address-input" placeholder="Enter municipality" style="display:none;">
                </div>
            </div>

            <div class="input-group">
                <span class="icon-left">📍</span>
                <select id="barangay-select" name="barangay" onchange="handleBarangayChange()" required>
                    <option value="" disabled selected>Select Barangay</option>
                </select>
                <input type="text" id="barangay-custom" class="custom-address-input" placeholder="Enter barangay" style="display:none;">
            </div>

            <div class="input-group">
                <span class="icon-left">🏠</span>
                <input type="text" name="street" placeholder="Street / Purok (e.g. Purok 1, Icecreaman Plaza)" required>
            </div>

            <div class="section-label">Account Security</div>
            <div class="input-group">
                <span class="icon-left">@</span>
                <input type="email" name="email" placeholder="E-mail address" required>
            </div>
            <div class="input-group" style="margin-bottom: 5px;">
                <span class="icon-left">🔑</span>
                <input type="password" name="password" id="register-password" placeholder="Password" oninput="checkPasswordStrength(this.value)" required>
            </div>
            <div class="password-strength">
                Strength: <span id="strength-text">Weak</span>
                <div class="strength-meter"><div id="strength-fill" class="strength-fill"></div></div>
            </div>
            <div class="input-group">
                <span class="icon-left">🔒</span>
                <input type="password" name="confirm_password" id="confirm-password" placeholder="Confirm password" required>
            </div>

            <div class="legal-consent-box">
                <label class="legal-check-row">
                    <input type="checkbox" name="agree_terms" id="agree_terms" required>
                    <span>
                        I have read and agree to the <span class="legal-link" onclick="openLegalModal(event)">Terms &amp; Conditions</span> of NailSync.
                    </span>
                </label>
                <div class="privacy-subtext">
                    🔒 <strong>Data Privacy Notice (RA 10173):</strong> Your name, contact number, address, and booking details are collected strictly for appointment scheduling, deposit verification, and salon reminders. We never sell or share your personal data with third parties. <span class="legal-link" onclick="openLegalModal(event)">Read Full Policy</span>
                </div>
            </div>

            <button type="submit" class="ios-btn">Create Account</button>
        </form>
    </div>

    <div id="legalModal" class="legal-modal-overlay" onclick="closeLegalModal(event)">
        <div class="legal-modal-card" onclick="event.stopPropagation()">
            <h3>Terms &amp; Conditions &amp; Data Privacy</h3>
            <h4>1. Appointment &amp; Deposit Policy</h4>
            <p>A ₱200 down-payment deposit via GCash is required to lock in your chosen time slot at Lei's Nail Collection (Tacbuyan, Estancia, Iloilo). Deposits are deducted from your total service fee.</p>
            <h4>2. Rescheduling &amp; Cancellations</h4>
            <p>Please notify us at least 24 hours before your scheduled session if you need to reschedule. Late cancellations or no-shows may forfeit the reservation deposit.</p>
            <h4>3. Data Privacy Act of 2012 (RA 10173)</h4>
            <p>By creating a NailSync account, you consent to the collection and secure storage of your personal details (name, contact number, province/municipality/barangay/street address, email, and nail reference photos) solely for managing your appointments, sending automated reminders, and verifying GCash payments. You may request updates or deletion of your account records at any time.</p>
            <div style="margin-top: 20px; text-align: right;">
                <button type="button" class="ios-btn" style="width: auto; padding: 10px 22px; font-size: 13px;" onclick="acceptAndCloseLegal()">I Understand &amp; Agree</button>
            </div>
        </div>
    </div>

    <script>
        const addressData = {
            "Iloilo": {
                "Estancia": [
                    "Bayas", "Bayuyan", "Botongon", "Bulaqueña", "Calapdan", "Cano-an",
                    "Daan Banua", "Daculan", "Gogo", "Jolog", "Loguingot", "Lonoy",
                    "Lumbia", "Malbog", "Manipulon", "Pa-on", "Poblacion Zone 1",
                    "Poblacion Zone II", "Poblacion Zone III", "San Roque", "Santa Ana",
                    "Tabu-an", "Tacbuyan", "Tanza", "Villa Pani-an"
                ],
                "Balasan": ["Poblacion", "Camambugan", "Lawis", "Quiasan"],
                "Carles": ["Poblacion", "Bancal", "Gigantes", "Granada"],
                "Batad": ["Poblacion", "Binon-an", "Tanao"],
                "San Dionisio": ["Poblacion", "Bongco", "Tamis-ac"],
                "Sara": ["Poblacion", "Ferraris", "Preciosa"],
                "Ajuy": ["Poblacion", "Culasi", "Pili"],
                "Concepcion": ["Poblacion", "Lo-ong", "Malangabang"],
                "Lemery": ["Poblacion", "Bankal", "Sincong"],
                "Iloilo City": ["Arevalo", "City Proper", "Jaro", "La Paz", "Mandurriao", "Molo"]
            },
            "Capiz": { "Roxas City": [], "Pilar": [], "President Roxas": [] },
            "Aklan": { "Kalibo": [], "Malay": [], "Numancia": [] },
            "Antique": { "San Jose de Buenavista": [], "Sibalom": [], "Culasi": [] },
            "Guimaras": { "Jordan": [], "Buenavista": [], "Nueva Valencia": [] },
            "Negros Occidental": { "Bacolod City": [], "Silay": [], "Talisay": [] },
            "Masbate": { "Masbate City": [], "San Pascual": [], "Claveria": [] }
        };

        function populateSelect(selectEl, items, placeholderText) {
            selectEl.innerHTML = "";
            const defaultOpt = document.createElement("option");
            defaultOpt.value = "";
            defaultOpt.disabled = true;
            defaultOpt.selected = true;
            defaultOpt.textContent = placeholderText;
            selectEl.appendChild(defaultOpt);

            items.forEach(item => {
                const opt = document.createElement("option");
                opt.value = item;
                opt.textContent = item;
                selectEl.appendChild(opt);
            });

            const otherOpt = document.createElement("option");
            otherOpt.value = "__other__";
            otherOpt.textContent = "Other (type manually)";
            selectEl.appendChild(otherOpt);
        }

        function syncFieldNames(selectEl, customInput) {
            const isOther = selectEl.value === "__other__";
            customInput.style.display = isOther ? "block" : "none";
            customInput.required = isOther;
            if (isOther) {
                selectEl.removeAttribute("name");
                customInput.setAttribute("name", selectEl.dataset.fieldName);
            } else {
                customInput.removeAttribute("name");
                selectEl.setAttribute("name", selectEl.dataset.fieldName);
                customInput.value = "";
            }
        }

        function handleProvinceChange() {
            const provSelect = document.getElementById("province-select");
            const provCustom = document.getElementById("province-custom");
            const muniSelect = document.getElementById("municipality-select");
            const muniCustom = document.getElementById("municipality-custom");
            const brgySelect = document.getElementById("barangay-select");
            const brgyCustom = document.getElementById("barangay-custom");

            syncFieldNames(provSelect, provCustom);

            if (provSelect.value === "__other__" || !addressData[provSelect.value]) {
                populateSelect(muniSelect, [], "Select Municipality");
                muniSelect.value = "__other__";
                syncFieldNames(muniSelect, muniCustom);

                populateSelect(brgySelect, [], "Select Barangay");
                brgySelect.value = "__other__";
                syncFieldNames(brgySelect, brgyCustom);
                return;
            }

            const municipalities = Object.keys(addressData[provSelect.value]);
            populateSelect(muniSelect, municipalities, "Select Municipality");
            syncFieldNames(muniSelect, muniCustom);

            populateSelect(brgySelect, [], "Select Barangay");
            syncFieldNames(brgySelect, brgyCustom);
        }

        function handleMunicipalityChange() {
            const provSelect = document.getElementById("province-select");
            const muniSelect = document.getElementById("municipality-select");
            const muniCustom = document.getElementById("municipality-custom");
            const brgySelect = document.getElementById("barangay-select");
            const brgyCustom = document.getElementById("barangay-custom");

            syncFieldNames(muniSelect, muniCustom);

            const barangays = addressData[provSelect.value]?.[muniSelect.value] || [];
            if (muniSelect.value === "__other__" || barangays.length === 0) {
                populateSelect(brgySelect, [], "Select Barangay");
                brgySelect.value = "__other__";
                syncFieldNames(brgySelect, brgyCustom);
                return;
            }

            populateSelect(brgySelect, barangays, "Select Barangay");
            syncFieldNames(brgySelect, brgyCustom);
        }

        function handleBarangayChange() {
            const brgySelect = document.getElementById("barangay-select");
            const brgyCustom = document.getElementById("barangay-custom");
            syncFieldNames(brgySelect, brgyCustom);
        }

        document.addEventListener("DOMContentLoaded", () => {
            document.getElementById("province-select").dataset.fieldName = "province";
            document.getElementById("municipality-select").dataset.fieldName = "municipality";
            document.getElementById("barangay-select").dataset.fieldName = "barangay";
            populateSelect(document.getElementById("municipality-select"), [], "Select Municipality");
            populateSelect(document.getElementById("barangay-select"), [], "Select Barangay");
        });

        function sanitizeContactInput(input) {
            const digitsOnly = input.value.replace(/\D/g, '').slice(0, 11);
            if (input.value !== digitsOnly) {
                input.value = digitsOnly;
            }
        }
        function handleContactPaste(event) {
            event.preventDefault();
            const pastedText = (event.clipboardData || window.clipboardData).getData('text') || '';
            event.target.value = pastedText.replace(/\D/g, '').slice(0, 11);
        }
        function previewImage(event) {
            var reader = new FileReader();
            reader.onload = function() { document.getElementById('preview-img').src = reader.result; }
            if (event.target.files[0]) reader.readAsDataURL(event.target.files[0]);
        }
        function checkPasswordStrength(password) {
            var fill = document.getElementById("strength-fill");
            var text = document.getElementById("strength-text");
            var strength = 0;
            if (password.length >= 6) strength += 1;
            if (password.length >= 10) strength += 1;
            if (/[A-Z]/.test(password)) strength += 1;
            if (/[0-9]/.test(password)) strength += 1;
            if (/[^A-Za-z0-9]/.test(password)) strength += 1;

            if (password.length === 0) { fill.style.width = "0%"; text.textContent = "Weak"; text.style.color = "rgba(255,255,255,0.6)"; }
            else if (strength <= 2) { fill.style.width = "33%"; fill.style.background = "#ef4444"; text.textContent = "Weak"; text.style.color = "#ef4444"; }
            else if (strength <= 4) { fill.style.width = "66%"; fill.style.background = "#f59e0b"; text.textContent = "Medium"; text.style.color = "#f59e0b"; }
            else { fill.style.width = "100%"; fill.style.background = "#22c55e"; text.textContent = "Strong"; text.style.color = "#22c55e"; }
        }
        function openLegalModal(e) {
            e.preventDefault();
            e.stopPropagation();
            document.getElementById('legalModal').style.display = 'flex';
        }
        function closeLegalModal() {
            document.getElementById('legalModal').style.display = 'none';
        }
        function acceptAndCloseLegal() {
            document.getElementById('agree_terms').checked = true;
            closeLegalModal();
        }
    </script>
</body>
</html>
