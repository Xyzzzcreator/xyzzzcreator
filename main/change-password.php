<?php
/* =========================================================================
   change-password.php — Instructor Change Password endpoint (Edu-PH)
   Place this file in the SAME folder as profile.php (e.g. /main/).
   Requires: db.php one level up (../db.php) — same convention as profile.php

   NOTE: Per project requirements, passwords are stored in PLAIN TEXT in the
   `users` table (no hashing). This endpoint reads and writes the password
   column as-is, with no password_hash()/password_verify() involved.
   ========================================================================= */

session_start();
error_reporting(E_ALL & ~E_DEPRECATED & ~E_NOTICE & ~E_WARNING);
require_once __DIR__ . '/../db.php';

header('Content-Type: application/json');

if (empty($_SESSION['instructor_id'])) {
    http_response_code(401);
    echo json_encode(['success' => false, 'message' => 'You must be signed in to do this.']);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'message' => 'Invalid request method.']);
    exit;
}

$instructorId = (int) $_SESSION['instructor_id'];

$raw  = file_get_contents('php://input');
$body = json_decode($raw, true);
if (!is_array($body)) {
    $body = $_POST;
}

$currentPassword = (string)($body['current_password'] ?? '');
$newPassword     = (string)($body['new_password'] ?? '');

if ($currentPassword === '') {
    echo json_encode(['success' => false, 'field' => 'currentPass', 'message' => 'Please enter your current password.']);
    exit;
}
if (strlen($newPassword) < 6) {
    echo json_encode(['success' => false, 'field' => 'newPass', 'message' => 'Password must be at least 6 characters.']);
    exit;
}

// Make sure the users table exists before querying it.
$tableCheck = mysqli_query($conn, "SHOW TABLES LIKE 'users'");
if (!$tableCheck || mysqli_num_rows($tableCheck) === 0) {
    echo json_encode(['success' => false, 'message' => 'The "users" table was not found in the database.']);
    exit;
}

// Fetch the stored (plain-text) password for this instructor.
$stmt = mysqli_prepare($conn, "SELECT password FROM users WHERE id = ? LIMIT 1");
if ($stmt === false) {
    echo json_encode(['success' => false, 'message' => 'Database error: ' . mysqli_error($conn)]);
    exit;
}
mysqli_stmt_bind_param($stmt, 'i', $instructorId);
mysqli_stmt_execute($stmt);
$result = mysqli_stmt_get_result($stmt);
$row = $result ? mysqli_fetch_assoc($result) : null;
mysqli_stmt_close($stmt);

if (!$row) {
    echo json_encode(['success' => false, 'message' => 'Account not found.']);
    exit;
}

$storedPassword = (string)($row['password'] ?? '');

// Plain-text comparison — passwords are NOT hashed per project requirements.
if (!hash_equals($storedPassword, $currentPassword)) {
    echo json_encode(['success' => false, 'field' => 'currentPass', 'message' => 'Current password is incorrect.']);
    exit;
}

if (hash_equals($storedPassword, $newPassword)) {
    echo json_encode(['success' => false, 'field' => 'newPass', 'message' => 'New password must be different from your current password.']);
    exit;
}

// Update the password, stored as plain text (no hashing).
$updateStmt = mysqli_prepare($conn, "UPDATE users SET password = ? WHERE id = ?");
if ($updateStmt === false) {
    echo json_encode(['success' => false, 'message' => 'Database error: ' . mysqli_error($conn)]);
    exit;
}
mysqli_stmt_bind_param($updateStmt, 'si', $newPassword, $instructorId);
$success = mysqli_stmt_execute($updateStmt);
mysqli_stmt_close($updateStmt);

if (!$success) {
    echo json_encode(['success' => false, 'message' => 'Could not update password: ' . mysqli_error($conn)]);
    exit;
}

echo json_encode(['success' => true, 'message' => 'Password updated successfully.']);
exit;