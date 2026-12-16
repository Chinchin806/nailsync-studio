<?php
error_reporting(E_ALL);
ini_set('display_errors', 1);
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

$message = "";
$alert_class = "alert-success";

if ($_SERVER["REQUEST_METHOD"] === "POST") {
    if (isset($_POST['action']) && $_POST['action'] === 'login') {
        $email = trim($_POST['email'] ?? '');
        $password = trim($_POST['password'] ?? '');

        // 1. Check clients table first
        $stmt = $pdo->prepare("SELECT * FROM clients WHERE LOWER(TRIM(email)) = LOWER(?) LIMIT 1");
        $stmt->execute([$email]);
        $user = $stmt->fetch(PDO::FETCH_ASSOC);

        if ($user && password_verify($password, (string)($user['password'] ?? ''))) {
            session_regenerate_id(true);

            $role = strtolower(trim((string)($user['role'] ?? 'client')));
            $client_display_name = trim(
                ($user['firstname'] ?? '') . ' ' .
                (!empty($user['middlename']) ? $user['middlename'] . ' ' : '') .
                ($user['surname'] ?? '')
            );

            $_SESSION['user_id']     = (int)$user['id'];
            $_SESSION['role']        = $role;
            $_SESSION['name']        = $client_display_name ?: ($user['firstname'] ?? 'Client');
            $_SESSION['email']       = $user['email'];
            $_SESSION['profile_pic'] = $user['profile_pic'] ?? 'default.png';

            session_write_close();

            if ($role === 'admin') {
                header("Location: admin_dashboard.php");
            } else {
                header("Location: dashboard.php");
            }
            exit();
        }

        // 2. Check existing admins table (uses 'username' and 'password' columns)
        $stmtAdmin = $pdo->prepare("SELECT * FROM admins WHERE LOWER(TRIM(username)) = LOWER(?) LIMIT 1");
        $stmtAdmin->execute([$email]);
        $admin = $stmtAdmin->fetch(PDO::FETCH_ASSOC);

        if ($admin) {
            $dbPass = trim((string)($admin['password'] ?? ''));
            $validPassword = password_verify($password, $dbPass) || ($dbPass !== '' && hash_equals($dbPass, $password));

            if ($validPassword) {
                session_regenerate_id(true);

                $_SESSION['user_id']     = (int)$admin['id'];
                $_SESSION['role']        = 'admin';
                $_SESSION['name']        = 'Admin';
                $_SESSION['email']       = $admin['username'];
                $_SESSION['profile_pic'] = 'default.png';

                session_write_close();

                header("Location: admin_dashboard.php");
                exit();
            } else {
                $message = "Password did not match the admin account in database.";
                $alert_class = "alert-danger";
            }
        } else {
            $dbName = $pdo->query("SELECT DATABASE()")->fetchColumn();
            $message = "Invalid email or password. (Connected DB: " . htmlspecialchars((string)$dbName) . ")";
            $alert_class = "alert-danger";
        }
    } elseif (isset($_POST['action']) && $_POST['action'] === 'forgot_password') {
        $email = trim($_POST['email'] ?? '');
        $message = "Password reset instructions sent to: " . htmlspecialchars($email);
        $alert_class = "alert-success";
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>NailSync - Login</title>
    <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@300;400;500;600;700&display=swap" rel="stylesheet">
    <style>
        * { box-sizing: border-box; margin: 0; padding: 0; }
        body {
            font-family: 'Plus Jakarta Sans', sans-serif;
            min-height: 100vh;
            display: flex;
            justify-content: center;
            align-items: center;
            position: relative;
            overflow: hidden;
            background-color: #120a10;
            padding: 20px;
        }
        .collage-bg {
            position: fixed; top: 0; left: 0; width: 100vw; height: 100vh;
            object-fit: cover; z-index: -3; filter: brightness(0.85) contrast(1.1);
        }
        .ambient-blob-1 {
            position: fixed; top: -15vh; left: -10vw; width: 50vw; height: 50vw;
            background: radial-gradient(circle, rgba(236, 72, 153, 0.45) 0%, rgba(140, 40, 70, 0) 70%);
            z-index: -2; border-radius: 50%; filter: blur(60px); pointer-events: none;
        }
        .ambient-blob-2 {
            position: fixed; bottom: -15vh; right: -10vw; width: 50vw; height: 50vw;
            background: radial-gradient(circle, rgba(244, 114, 182, 0.35) 0%, rgba(120, 20, 50, 0) 70%);
            z-index: -2; border-radius: 50%; filter: blur(60px); pointer-events: none;
        }
        .bg-overlay {
            position: fixed; top: 0; left: 0; width: 100%; height: 100%;
            background: rgba(20, 10, 15, 0.45);
            z-index: -1;
        }
        .ios-glass-card {
            background: rgba(255, 255, 255, 0.12);
            backdrop-filter: blur(25px) saturate(180%);
            -webkit-backdrop-filter: blur(25px) saturate(180%);
            border: 1px solid rgba(255, 255, 255, 0.25);
            border-radius: 32px;
            padding: 38px;
            width: 460px;
            max-width: 100%;
            box-shadow: 0 30px 60px rgba(0, 0, 0, 0.4), inset 0 1px 0 rgba(255, 255, 255, 0.4);
            color: #fff;
            animation: fadeIn 0.6s ease-out;
        }
        @keyframes fadeIn {
            from { opacity: 0; transform: translateY(15px); }
            to { opacity: 1; transform: translateY(0); }
        }
        .brand-header { text-align: center; margin-bottom: 25px; }
        .brand-header h1 { font-size: 24px; font-weight: 700; color: #fff; margin-bottom: 4px; }
        .brand-header p { font-size: 13px; color: rgba(255, 255, 255, 0.75); }
        .auth-switch {
            display: flex; background: rgba(0, 0, 0, 0.2); padding: 4px;
            border-radius: 16px; margin-bottom: 22px; border: 1px solid rgba(255, 255, 255, 0.08);
        }
        .auth-switch a {
            flex: 1; text-align: center; padding: 10px; font-size: 13px; font-weight: 600;
            color: rgba(255, 255, 255, 0.6); text-decoration: none; border-radius: 12px; transition: 0.3s;
        }
        .auth-switch a.active { background: rgba(255, 255, 255, 0.2); color: #fff; }
        .section-label {
            font-size: 11px; font-weight: 600; color: #f472b6; margin: 15px 0 6px 4px;
            text-transform: uppercase; letter-spacing: 0.8px;
        }
        .input-group { position: relative; margin-bottom: 14px; }
        .input-group input {
            width: 100%; padding: 14px 18px 14px 46px;
            background: rgba(255, 255, 255, 0.08) !important;
            border: 1px solid rgba(255, 255, 255, 0.15);
            border-radius: 18px; font-size: 13.5px; color: #fff !important;
            font-family: 'Plus Jakarta Sans', sans-serif; outline: none; transition: 0.3s;
        }
        .input-group input::placeholder { color: rgba(255, 255, 255, 0.45); }
        .input-group input:focus {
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
        .icon-left {
            position: absolute; left: 16px; top: 50%; transform: translateY(-50%);
            font-size: 15px; color: rgba(255, 255, 255, 0.7); z-index: 2;
        }
        .forgot-row { display: flex; justify-content: flex-end; margin: -4px 5px 20px 0; }
        .forgot-row a { font-size: 12px; color: rgba(255, 255, 255, 0.75); cursor: pointer; }
        .forgot-row a:hover { color: #f472b6; }
        .ios-btn {
            width: 100%; background: linear-gradient(135deg, #ec4899, #db2777);
            color: white; border: none; padding: 15px; border-radius: 18px;
            font-size: 15px; font-weight: 600; cursor: pointer;
            box-shadow: 0 8px 20px rgba(236, 72, 153, 0.4); transition: 0.3s;
        }
        .ios-btn:hover { transform: translateY(-2px); box-shadow: 0 12px 25px rgba(236, 72, 153, 0.6); }
        .alert { font-size: 12.5px; padding: 12px; border-radius: 14px; margin-bottom: 18px; text-align: center; }
        .alert-success { background: rgba(34, 197, 94, 0.2); border: 1px solid rgba(34, 197, 94, 0.4); color: #4ade80; }
        .alert-danger { background: rgba(239, 68, 68, 0.2); border: 1px solid rgba(239, 68, 68, 0.4); color: #f87171; }
        #forgot-form { display: none; }
        .form-desc { font-size: 12.5px; color: rgba(255,255,255,0.7); line-height: 1.5; margin-bottom: 20px; text-align: center; }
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
            <p>Estancia, Iloilo</p>
        </div>

        <?php if ($message !== ""): ?>
            <div class="alert <?php echo htmlspecialchars($alert_class); ?>"><?php echo htmlspecialchars($message); ?></div>
        <?php endif; ?>

        <div id="login-form">
            <div class="auth-switch">
                <a class="active">Log In</a>
                <a href="registration.php">Sign Up</a>
            </div>
            <form method="POST" action="nailsync.php">
                <input type="hidden" name="action" value="login">
                <div class="section-label">Account Credentials</div>
                <div class="input-group">
                    <span class="icon-left">@</span>
                    <input type="email" name="email" placeholder="E-mail address" required autocomplete="off">
                </div>
                <div class="input-group">
                    <span class="icon-left">🔑</span>
                    <input type="password" name="password" placeholder="Password" required autocomplete="off">
                </div>
                <div class="forgot-row">
                    <a onclick="showForgotForm()">Forgot password?</a>
                </div>
                <button type="submit" class="ios-btn">Sign In</button>
            </form>
        </div>

        <div id="forgot-form">
            <div class="auth-switch">
                <a onclick="showLoginForm()" style="cursor: pointer;">Back to Log In</a>
            </div>
            <form method="POST" action="nailsync.php">
                <input type="hidden" name="action" value="forgot_password">
                <p class="form-desc">Enter your registered e-mail address below and we'll send you a secure link to reset your password.</p>
                <div class="section-label">Password Recovery</div>
                <div class="input-group" style="margin-bottom: 20px;">
                    <span class="icon-left">@</span>
                    <input type="email" name="email" placeholder="E-mail address" required autocomplete="off">
                </div>
                <button type="submit" class="ios-btn">Send Reset Link</button>
            </form>
        </div>
    </div>

    <script>
        function showForgotForm() {
            document.getElementById("login-form").style.display = "none";
            document.getElementById("forgot-form").style.display = "block";
        }
        function showLoginForm() {
            document.getElementById("login-form").style.display = "block";
            document.getElementById("forgot-form").style.display = "none";
        }
    </script>
</body>
</html>
