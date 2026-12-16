<?php
declare(strict_types=1);

$hostName = (string) ($_SERVER['HTTP_HOST'] ?? '');
$isLocal = in_array($hostName, ['localhost', '127.0.0.1'], true)
    || str_starts_with($hostName, 'localhost:')
    || str_starts_with($hostName, '127.0.0.1:');

if ($isLocal) {
    $dbHost = getenv('DB_HOST') ?: '127.0.0.1';
    $dbPort = (string) (getenv('DB_PORT') ?: '3306');
    $dbName = getenv('DB_NAME') ?: 'nailsyncdb';
    $dbUser = getenv('DB_USER') ?: 'root';
    $dbPass = getenv('DB_PASS') !== false ? (string) getenv('DB_PASS') : '';
} else {
    $dbHost = getenv('DB_HOST') ?: 'sql204.infinityfree.com';
    $dbPort = (string) (getenv('DB_PORT') ?: '3306');
    $dbName = getenv('DB_NAME') ?: 'if0_43704040_NailsyncDB';
    $dbUser = getenv('DB_USER') ?: 'if0_43704040';
    $dbPass = getenv('DB_PASS') !== false ? (string) getenv('DB_PASS') : 'Totoken123';
}

$dsn = "mysql:host={$dbHost};port={$dbPort};dbname={$dbName};charset=utf8mb4";

try {
    $pdo = new PDO($dsn, $dbUser, $dbPass, [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES   => false,
    ]);
} catch (PDOException $e) {
    error_log('NailSync PDO connection failed: ' . $e->getMessage());
    http_response_code(500);
    exit('Unable to connect to the database right now. Please try again later.');
}