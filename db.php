<?php
error_reporting(E_ALL & ~E_DEPRECATED & ~E_NOTICE & ~E_WARNING);

$DB_HOST = 'localhost';
$DB_PORT = 3306;
$DB_USER = 'root';
$DB_PASS = '';
$DB_NAME = 'eduph';

function db_fail($message) {
    http_response_code(500);
    if (!headers_sent()) {
        header('Content-Type: application/json');
    }
    die(json_encode([
        'success' => false,
        'message' => $message
    ]));
}

if (!extension_loaded('mysqli')) {
    db_fail('The mysqli PHP extension is not enabled. Open php.ini, uncomment extension=mysqli, then restart WampServer.');
}

mysqli_report(MYSQLI_REPORT_OFF);

$conn = @mysqli_connect($DB_HOST, $DB_USER, $DB_PASS, $DB_NAME, $DB_PORT);

if (!$conn) {
    $errno = mysqli_connect_errno();
    $error = mysqli_connect_error();

    if ($errno === 2002 || $errno === 2003) {
        db_fail('Cannot reach MySQL on ' . $DB_HOST . ':' . $DB_PORT . '. Make sure WampServer is running and its tray icon is fully green, not orange.');
    }

    if ($errno === 1045) {
        db_fail('MySQL rejected the username/password in db.php. Check $DB_USER and $DB_PASS.');
    }

    if ($errno === 1049) {
        db_fail('Database "' . $DB_NAME . '" does not exist yet. Create it in phpMyAdmin, or fix $DB_NAME in db.php.');
    }

    db_fail('Database connection failed (' . $errno . '): ' . $error);
}

mysqli_set_charset($conn, 'utf8mb4');
date_default_timezone_set('Asia/Manila');