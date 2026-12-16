
logout.php
100%
<?php
session_start();

// Unset all session variables
$_SESSION = [];

// Delete the session cookie if cookies are used for sessions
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

// Destroy the session on the server
session_destroy();

// Redirect to the login page
header("Location: nailsync.php");
exit();
