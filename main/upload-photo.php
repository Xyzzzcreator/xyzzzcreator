<?php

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

if (empty($_FILES['photo']) || $_FILES['photo']['error'] !== UPLOAD_ERR_OK) {
    respond(false, ['message' => 'No photo received, or upload failed.']);
}

$file = $_FILES['photo'];

$allowedMime = [
    'image/jpeg' => 'jpg',
    'image/png'  => 'png',
    'image/webp' => 'webp',
];
$finfo = finfo_open(FILEINFO_MIME_TYPE);
$mime = finfo_file($finfo, $file['tmp_name']);
finfo_close($finfo);

if (!isset($allowedMime[$mime])) {
    respond(false, ['message' => 'Only JPG, PNG, or WEBP images are allowed.']);
}

if ($file['size'] > 3 * 1024 * 1024) {
    respond(false, ['message' => 'Image must be under 3MB.']);
}

$uploadDirFs  = rtrim($_SERVER['DOCUMENT_ROOT'], '/\\') . '/public/uploads/instructors/';
$uploadUrlDir = '/public/uploads/instructors/';

if (!is_dir($uploadDirFs)) {
    mkdir($uploadDirFs, 0755, true);
}

$ext      = $allowedMime[$mime];
$filename = 'instructor_' . $instructorId . '_' . time() . '.' . $ext;
$destFs   = $uploadDirFs . $filename;
$destUrl  = $uploadUrlDir . $filename;

if (!move_uploaded_file($file['tmp_name'], $destFs)) {
    respond(false, ['message' => 'Could not save the uploaded file.']);
}

$colCheck = mysqli_query($conn, "SHOW COLUMNS FROM users LIKE 'photo'");
if (!$colCheck || mysqli_num_rows($colCheck) === 0) {
    @unlink($destFs);
    respond(false, ['message' => 'The "photo" column does not exist yet. Run schema-update.sql first, then try again.']);
}

try {
  
    $stmt = mysqli_prepare($conn, "SELECT photo FROM users WHERE id = ? LIMIT 1");
    if ($stmt === false) {
        @unlink($destFs);
        respond(false, ['message' => 'Query error: ' . mysqli_error($conn)]);
    }
    mysqli_stmt_bind_param($stmt, 'i', $instructorId);
    mysqli_stmt_execute($stmt);
    $res = mysqli_stmt_get_result($stmt);
    $oldPhoto = null;
    if ($row = mysqli_fetch_assoc($res)) {
        $oldPhoto = $row['photo'] ?? null;
    }

    $update = mysqli_prepare($conn, "UPDATE users SET photo = ? WHERE id = ?");
    if ($update === false) {
        @unlink($destFs);
        respond(false, ['message' => 'Query error: ' . mysqli_error($conn)]);
    }
    mysqli_stmt_bind_param($update, 'si', $destUrl, $instructorId);
    mysqli_stmt_execute($update);

    
    if ($oldPhoto && $oldPhoto !== $destUrl) {
        $oldFs = rtrim($_SERVER['DOCUMENT_ROOT'], '/\\') . $oldPhoto;
        if (is_file($oldFs)) {
            @unlink($oldFs);
        }
    }

    respond(true, ['photo_url' => $destUrl]);
} catch (\Throwable $e) {
    // roll back the file we just saved since the DB update failed
    @unlink($destFs);
    respond(false, ['message' => 'Database error: ' . $e->getMessage()]);
}