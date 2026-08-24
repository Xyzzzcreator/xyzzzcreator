<?php
/* =========================================================================
   update-info.php — AJAX endpoint, updates instructor Firstname, Middlename,
   Lastname, Address, Department, and Email.
   Place in the SAME folder as profile.php.
   Requires schema-update-instructor-info.sql to have been run.
   ========================================================================= */

session_start();
error_reporting(E_ALL & ~E_DEPRECATED & ~E_NOTICE & ~E_WARNING);
header('Content-Type: application/json');
require_once __DIR__ . '/../db.php';

function respond($success, $extra = []) {
    echo json_encode(array_merge(['success' => $success], $extra));
    exit;
}

if (empty($_SESSION['instructor_id'])) {
    respond(false, ['message' => 'Session expired. Please log in again.']);
}
if (empty($_SERVER['HTTP_X_REQUESTED_WITH'])) {
    respond(false, ['message' => 'Invalid request.']);
}

$instructorId = (int) $_SESSION['instructor_id'];

$input      = json_decode(file_get_contents('php://input'), true);
$firstname  = trim($input['firstname'] ?? '');
$middlename = trim($input['middlename'] ?? '');
$lastname   = trim($input['lastname'] ?? '');
$address    = trim($input['address'] ?? '');
$department = trim($input['department'] ?? '');
$email      = trim($input['email'] ?? '');

if ($firstname === '') {
    respond(false, ['field' => 'infoFirstname', 'message' => 'First name is required.']);
}
if ($lastname === '') {
    respond(false, ['field' => 'infoLastname', 'message' => 'Last name is required.']);
}
if ($address === '') {
    respond(false, ['field' => 'infoAddress', 'message' => 'Address is required.']);
}
$allowedDepartments = ['BSIT', 'BEED', 'BSCRIM', 'BSA', 'BSBA'];
if (!in_array($department, $allowedDepartments, true)) {
    respond(false, ['field' => 'infoDepartment', 'message' => 'Please select a valid department.']);
}
if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
    respond(false, ['field' => 'infoEmail', 'message' => 'Please enter a valid email address.']);
}

try {
    // confirm the required columns exist before referencing them
    $existingColumns = [];
    $colRes = mysqli_query($conn, "SHOW COLUMNS FROM users");
    if ($colRes) {
        while ($col = mysqli_fetch_assoc($colRes)) {
            $existingColumns[] = $col['Field'];
        }
    }
    $required = ['firstname', 'middlename', 'lastname', 'address', 'department'];
    $missing = array_diff($required, $existingColumns);
    if ($missing) {
        respond(false, ['message' => 'Missing database columns: ' . implode(', ', $missing) . '. Run schema-update-instructor-info.sql first.']);
    }

    // make sure the email isn't already used by another account
    $check = mysqli_prepare($conn, "SELECT id FROM users WHERE email = ? AND id != ? LIMIT 1");
    if ($check === false) {
        respond(false, ['message' => 'Query error: ' . mysqli_error($conn)]);
    }
    mysqli_stmt_bind_param($check, 'si', $email, $instructorId);
    mysqli_stmt_execute($check);
    $res = mysqli_stmt_get_result($check);
    if (mysqli_fetch_assoc($res)) {
        respond(false, ['field' => 'infoEmail', 'message' => 'This email is already in use.']);
    }

    $update = mysqli_prepare(
        $conn,
        "UPDATE users SET firstname = ?, middlename = ?, lastname = ?, address = ?, department = ?, email = ? WHERE id = ?"
    );
    if ($update === false) {
        respond(false, ['message' => 'Query error: ' . mysqli_error($conn)]);
    }
    mysqli_stmt_bind_param(
        $update,
        'ssssssi',
        $firstname, $middlename, $lastname, $address, $department, $email, $instructorId
    );
    mysqli_stmt_execute($update);

    respond(true);
} catch (\Throwable $e) {
    respond(false, ['message' => 'Database error: ' . $e->getMessage()]);
}