<?php
session_start();
require_once __DIR__ . '/../db.php';
if (empty($_SESSION['id']) || (($_SESSION['role'] ?? 'instructor') !== 'admin')) {
    header('Location: ../auth/login.php');
    exit;
}

date_default_timezone_set('Asia/Manila');

$adminName = $_SESSION['admin_name'] ?? $_SESSION['name'] ?? 'Admin';
$adminId   = (int)$_SESSION['id'];

$COURSES = ['BSIT', 'BEED', 'BSCRIM', 'BSA', 'BSBA'];
$courseMeta = [
    'BSIT'   => ['label' => 'BS Information Technology', 'color' => '#0f766e', 'tint' => '#E6F6F4'],
    'BEED'   => ['label' => 'BS Elementary Education',   'color' => '#0F8B6C', 'tint' => '#E6F6F1'],
    'BSCRIM' => ['label' => 'BS Criminology',             'color' => '#B3261E', 'tint' => '#FBEAE9'],
    'BSA'    => ['label' => 'BS Accountancy',             'color' => '#B45309', 'tint' => '#FBF1E3'],
    'BSBA'   => ['label' => 'BS Business Administration', 'color' => '#6D28D9', 'tint' => '#F1EBFC'],
];

function eduPhTableExists($conn, $table) {
    $r = mysqli_query($conn, "SHOW TABLES LIKE '" . mysqli_real_escape_string($conn, $table) . "'");
    return $r && mysqli_num_rows($r) > 0;
}

function eduPhColumnExists($conn, $table, $column) {
    $table = mysqli_real_escape_string($conn, $table);
    $column = mysqli_real_escape_string($conn, $column);
    $r = mysqli_query($conn, "SHOW COLUMNS FROM `$table` LIKE '$column'");
    return $r && mysqli_num_rows($r) > 0;
}

if (!eduPhTableExists($conn, 'users')) {
    mysqli_query($conn, "CREATE TABLE users (
        id INT AUTO_INCREMENT PRIMARY KEY,
        firstname VARCHAR(100) NULL,
        middlename VARCHAR(100) NULL,
        lastname VARCHAR(100) NULL,
        address VARCHAR(255) NULL,
        department VARCHAR(55) NULL,
        username VARCHAR(55) NOT NULL,
        email VARCHAR(255) NOT NULL,
        photo VARCHAR(255) NULL,
        password VARCHAR(55) NOT NULL,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        role VARCHAR(55) NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
}

if (!eduPhTableExists($conn, 'students')) {
    mysqli_query($conn, "CREATE TABLE students (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        first_name VARCHAR(100) NOT NULL,
        middle_name VARCHAR(55) NOT NULL,
        last_name VARCHAR(100) NOT NULL,
        suffix VARCHAR(55) NOT NULL,
        age INT NOT NULL,
        course ENUM('BSIT','BEED','BSCRIM','BSA','BSBA') NOT NULL,
        yearlevel INT NOT NULL,
        status ENUM('active','inactive') NOT NULL DEFAULT 'active',
        instructor_id INT UNSIGNED NULL,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        INDEX idx_students_instructor (instructor_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
}

if (!eduPhTableExists($conn, 'subjects')) {
    mysqli_query($conn, "CREATE TABLE subjects (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        course ENUM('BSIT','BEED','BSCRIM','BSA','BSBA') NOT NULL,
        subject_name VARCHAR(150) NOT NULL,
        units DECIMAL(3,1) NULL,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        INDEX idx_subjects_course (course)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
}

if (!eduPhTableExists($conn, 'instructor_students')) {
    mysqli_query($conn, "CREATE TABLE instructor_students (
        id INT AUTO_INCREMENT PRIMARY KEY,
        users_id INT NOT NULL,
        student_id INT NOT NULL,
        subject_id INT UNSIGNED NOT NULL,
        assigned_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        INDEX idx_is_instructor (users_id),
        INDEX idx_is_student (student_id),
        INDEX idx_is_subject (subject_id),
        UNIQUE KEY uq_instructor_student_subject (users_id, student_id, subject_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
} elseif (!eduPhColumnExists($conn, 'instructor_students', 'subject_id')) {
    // Migrate an older install: add the subject dimension to existing assignments.
    mysqli_query($conn, "ALTER TABLE instructor_students ADD COLUMN subject_id INT UNSIGNED NOT NULL DEFAULT 0 AFTER student_id");
    mysqli_query($conn, "ALTER TABLE instructor_students ADD INDEX idx_is_subject (subject_id)");
    // Drop the old two-column unique key if present, then add the three-column one.
    $chk = mysqli_query($conn, "SHOW INDEX FROM instructor_students WHERE Key_name = 'uq_instructor_student'");
    if ($chk && mysqli_num_rows($chk) > 0) {
        mysqli_query($conn, "ALTER TABLE instructor_students DROP INDEX uq_instructor_student");
    }
    $chk2 = mysqli_query($conn, "SHOW INDEX FROM instructor_students WHERE Key_name = 'uq_instructor_student_subject'");
    if (!$chk2 || mysqli_num_rows($chk2) === 0) {
        mysqli_query($conn, "ALTER TABLE instructor_students ADD UNIQUE KEY uq_instructor_student_subject (users_id, student_id, subject_id)");
    }
}

function studentDisplayName($row) {
    $suffix = trim((string)($row['suffix'] ?? ''));
    $name = trim($row['last_name']) . ', ' . trim($row['first_name']);
    $mid = trim((string)($row['middle_name'] ?? ''));
    if ($mid !== '') $name .= ' ' . strtoupper(substr($mid, 0, 1)) . '.';
    if ($suffix !== '') $name .= ' ' . $suffix;
    return $name;
}

function yearLevelLabel($n) {
    $n = (int)$n;
    $map = [1 => '1st Year', 2 => '2nd Year', 3 => '3rd Year', 4 => '4th Year'];
    return $map[$n] ?? ('Year ' . $n);
}

function instructorDisplayName($row) {
    $parts = array_filter([
        trim((string)($row['firstname'] ?? '')),
        trim((string)($row['middlename'] ?? '')) !== '' ? strtoupper(substr(trim($row['middlename']), 0, 1)) . '.' : '',
        trim((string)($row['lastname'] ?? '')),
    ]);
    $full = trim(implode(' ', $parts));
    return $full !== '' ? $full : $row['username'];
}

function fetchInstructors($conn) {
    $rows = [];
    $sql = "SELECT u.id, u.firstname, u.middlename, u.lastname, u.address, u.username, u.email, u.department, u.created_at,
                   (SELECT COUNT(DISTINCT isx.student_id) FROM instructor_students isx WHERE isx.users_id = u.id) AS assigned_count
            FROM users u
            WHERE u.role = 'instructor'
            ORDER BY u.lastname ASC, u.firstname ASC, u.username ASC";
    $res = mysqli_query($conn, $sql);
    if ($res) { while ($row = mysqli_fetch_assoc($res)) $rows[] = $row; }
    return $rows;
}

function fetchInstructorById($conn, $id) {
    $stmt = mysqli_prepare($conn, "SELECT id, firstname, middlename, lastname, address, username, email, department FROM users WHERE id = ? AND role = 'instructor' LIMIT 1");
    mysqli_stmt_bind_param($stmt, 'i', $id);
    mysqli_stmt_execute($stmt);
    $res = mysqli_stmt_get_result($stmt);
    $row = mysqli_fetch_assoc($res);
    mysqli_stmt_close($stmt);
    return $row ?: null;
}

function fetchSubjectsForCourse($conn, $course) {
    $rows = [];
    $stmt = mysqli_prepare($conn, "SELECT id, subject_name, units FROM subjects WHERE course = ? ORDER BY subject_name ASC");
    mysqli_stmt_bind_param($stmt, 's', $course);
    mysqli_stmt_execute($stmt);
    $res = mysqli_stmt_get_result($stmt);
    while ($row = mysqli_fetch_assoc($res)) $rows[] = $row;
    mysqli_stmt_close($stmt);
    return $rows;
}

function fetchSubjectById($conn, $id, $course) {
    $stmt = mysqli_prepare($conn, "SELECT id, subject_name, units FROM subjects WHERE id = ? AND course = ? LIMIT 1");
    mysqli_stmt_bind_param($stmt, 'is', $id, $course);
    mysqli_stmt_execute($stmt);
    $res = mysqli_stmt_get_result($stmt);
    $row = mysqli_fetch_assoc($res);
    mysqli_stmt_close($stmt);
    return $row ?: null;
}

function fetchStudentCountsByCourse($conn) {
    $counts = array_fill_keys(['BSIT','BEED','BSCRIM','BSA','BSBA'], 0);
    $res = mysqli_query($conn, "SELECT course, COUNT(*) AS c FROM students WHERE LOWER(status) = 'active' GROUP BY course");
    if ($res) {
        while ($row = mysqli_fetch_assoc($res)) {
            if (isset($counts[$row['course']])) $counts[$row['course']] = (int)$row['c'];
        }
    }
    return $counts;
}

// Students for a course + a specific year level, with assignment status for one instructor + one subject.
function fetchStudentsForCourseWithAssignment($conn, $course, $instructorId, $subjectId, $yearLevel) {
    $rows = [];
    if ($subjectId > 0) {
        $sql = "SELECT s.id, s.first_name, s.middle_name, s.last_name, s.suffix, s.yearlevel, s.status,
                       isx.id AS assignment_id,
                       (SELECT COUNT(*) FROM instructor_students isx2 WHERE isx2.student_id = s.id AND isx2.subject_id = ?) AS total_assignments
                FROM students s
                LEFT JOIN instructor_students isx ON isx.student_id = s.id AND isx.users_id = ? AND isx.subject_id = ?
                WHERE s.course = ? AND s.yearlevel = ? AND LOWER(s.status) = 'active'
                ORDER BY s.last_name ASC, s.first_name ASC";
        $stmt = mysqli_prepare($conn, $sql);
        mysqli_stmt_bind_param($stmt, 'iiisi', $subjectId, $instructorId, $subjectId, $course, $yearLevel);
    } else {
        $sql = "SELECT s.id, s.first_name, s.middle_name, s.last_name, s.suffix, s.yearlevel, s.status,
                       NULL AS assignment_id, 0 AS total_assignments
                FROM students s
                WHERE s.course = ? AND s.yearlevel = ? AND LOWER(s.status) = 'active'
                ORDER BY s.last_name ASC, s.first_name ASC";
        $stmt = mysqli_prepare($conn, $sql);
        mysqli_stmt_bind_param($stmt, 'si', $course, $yearLevel);
    }
    mysqli_stmt_execute($stmt);
    $res = mysqli_stmt_get_result($stmt);
    while ($row = mysqli_fetch_assoc($res)) $rows[] = $row;
    mysqli_stmt_close($stmt);
    return $rows;
}

// Active-student counts per year level (1-4) for a course, used on the year-level chips.
function fetchYearLevelCountsForCourse($conn, $course) {
    $counts = [1 => 0, 2 => 0, 3 => 0, 4 => 0];
    $stmt = mysqli_prepare($conn, "SELECT yearlevel, COUNT(*) AS c FROM students WHERE course = ? AND LOWER(status) = 'active' GROUP BY yearlevel");
    mysqli_stmt_bind_param($stmt, 's', $course);
    mysqli_stmt_execute($stmt);
    $res = mysqli_stmt_get_result($stmt);
    while ($row = mysqli_fetch_assoc($res)) {
        $yl = (int)$row['yearlevel'];
        if (isset($counts[$yl])) $counts[$yl] = (int)$row['c'];
    }
    mysqli_stmt_close($stmt);
    return $counts;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['ajax'])) {
    header('Content-Type: application/json');
    $action = $_POST['ajax'];

    if ($action === 'add_instructor') {
        $firstname  = trim($_POST['firstname'] ?? '');
        $middlename = trim($_POST['middlename'] ?? '');
        $lastname   = trim($_POST['lastname'] ?? '');
        $address    = trim($_POST['address'] ?? '');
        $department = trim($_POST['department'] ?? '');
        $username   = trim($_POST['username'] ?? '');
        $email      = trim($_POST['email'] ?? '');
        $password   = (string)($_POST['password'] ?? '');

        $errors = [];
        if ($firstname === '' || $lastname === '') $errors[] = 'First and last name are required.';
        if ($username === '' || mb_strlen($username) > 55) $errors[] = 'Username is required (max 55 characters).';
        if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) $errors[] = 'A valid email is required.';
        if (strlen($password) < 6 || strlen($password) > 55) $errors[] = 'Password must be 6-55 characters.';
        if ($department !== '' && !in_array($department, $GLOBALS['COURSES'], true)) $errors[] = 'Invalid department.';

        if (!$errors) {
            $dup = mysqli_prepare($conn, "SELECT id FROM users WHERE username = ? OR email = ? LIMIT 1");
            mysqli_stmt_bind_param($dup, 'ss', $username, $email);
            mysqli_stmt_execute($dup);
            mysqli_stmt_store_result($dup);
            if (mysqli_stmt_num_rows($dup) > 0) $errors[] = 'An account with that username or email already exists.';
            mysqli_stmt_close($dup);
        }

        if ($errors) { echo json_encode(['ok' => false, 'errors' => $errors]); exit; }

        $hashedPassword = password_hash($password, PASSWORD_DEFAULT);

        $stmt = mysqli_prepare($conn, "INSERT INTO users (firstname, middlename, lastname, address, department, username, email, password, role)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, 'instructor')");
        mysqli_stmt_bind_param($stmt, 'ssssssss', $firstname, $middlename, $lastname, $address, $department, $username, $email, $hashedPassword);
        $ok = mysqli_stmt_execute($stmt);
        $newId = mysqli_insert_id($conn);
        mysqli_stmt_close($stmt);

        if (!$ok) { echo json_encode(['ok' => false, 'errors' => ['Could not create the instructor account.']]); exit; }

        echo json_encode([
            'ok' => true, 'id' => $newId,
            'name' => trim($firstname . ' ' . ($middlename !== '' ? strtoupper(substr($middlename,0,1)).'. ' : '') . $lastname),
            'username' => $username, 'email' => $email, 'department' => $department,
        ]);
        exit;
    }

    if ($action === 'edit_instructor') {
        $id         = (int)($_POST['id'] ?? 0);
        $firstname  = trim($_POST['firstname'] ?? '');
        $middlename = trim($_POST['middlename'] ?? '');
        $lastname   = trim($_POST['lastname'] ?? '');
        $address    = trim($_POST['address'] ?? '');
        $department = trim($_POST['department'] ?? '');
        $username   = trim($_POST['username'] ?? '');
        $email      = trim($_POST['email'] ?? '');
        $password   = (string)($_POST['password'] ?? ''); // optional: blank means "keep current password"

        $errors = [];
        if (!$id) $errors[] = 'Invalid instructor.';
        if ($firstname === '' || $lastname === '') $errors[] = 'First and last name are required.';
        if ($username === '' || mb_strlen($username) > 55) $errors[] = 'Username is required (max 55 characters).';
        if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) $errors[] = 'A valid email is required.';
        if ($password !== '' && (strlen($password) < 6 || strlen($password) > 55)) $errors[] = 'Password must be 6-55 characters, or left blank to keep the current one.';
        if ($department !== '' && !in_array($department, $GLOBALS['COURSES'], true)) $errors[] = 'Invalid department.';

        if (!$errors && !fetchInstructorById($conn, $id)) $errors[] = 'Instructor not found.';

        if (!$errors) {
            $dup = mysqli_prepare($conn, "SELECT id FROM users WHERE (username = ? OR email = ?) AND id <> ? LIMIT 1");
            mysqli_stmt_bind_param($dup, 'ssi', $username, $email, $id);
            mysqli_stmt_execute($dup);
            mysqli_stmt_store_result($dup);
            if (mysqli_stmt_num_rows($dup) > 0) $errors[] = 'Another account already uses that username or email.';
            mysqli_stmt_close($dup);
        }

        if ($errors) { echo json_encode(['ok' => false, 'errors' => $errors]); exit; }

        if ($password !== '') {
            $hashedPassword = password_hash($password, PASSWORD_DEFAULT);
            $stmt = mysqli_prepare($conn, "UPDATE users SET firstname=?, middlename=?, lastname=?, address=?, department=?, username=?, email=?, password=? WHERE id=? AND role='instructor'");
            mysqli_stmt_bind_param($stmt, 'ssssssssi', $firstname, $middlename, $lastname, $address, $department, $username, $email, $hashedPassword, $id);
        } else {
            $stmt = mysqli_prepare($conn, "UPDATE users SET firstname=?, middlename=?, lastname=?, address=?, department=?, username=?, email=? WHERE id=? AND role='instructor'");
            mysqli_stmt_bind_param($stmt, 'sssssssi', $firstname, $middlename, $lastname, $address, $department, $username, $email, $id);
        }
        $ok = mysqli_stmt_execute($stmt);
        mysqli_stmt_close($stmt);

        if (!$ok) { echo json_encode(['ok' => false, 'errors' => ['Could not update this instructor.']]); exit; }

        echo json_encode([
            'ok' => true, 'id' => $id,
            'name' => trim($firstname . ' ' . ($middlename !== '' ? strtoupper(substr($middlename,0,1)).'. ' : '') . $lastname),
            'username' => $username, 'email' => $email, 'department' => $department,
            'firstname' => $firstname, 'middlename' => $middlename, 'lastname' => $lastname, 'address' => $address,
        ]);
        exit;
    }

    if ($action === 'delete_instructor') {
        $id = (int)($_POST['id'] ?? 0);
        if (!$id) { echo json_encode(['ok' => false, 'errors' => ['Invalid id.']]); exit; }

        mysqli_begin_transaction($conn);
        try {
            $del1 = mysqli_prepare($conn, "DELETE FROM instructor_students WHERE users_id = ?");
            mysqli_stmt_bind_param($del1, 'i', $id);
            mysqli_stmt_execute($del1);
            mysqli_stmt_close($del1);

            $del2 = mysqli_prepare($conn, "DELETE FROM users WHERE id = ? AND role = 'instructor'");
            mysqli_stmt_bind_param($del2, 'i', $id);
            $ok = mysqli_stmt_execute($del2);
            $affected = mysqli_stmt_affected_rows($del2);
            mysqli_stmt_close($del2);

            if (!$ok || $affected === 0) {
                mysqli_rollback($conn);
                echo json_encode(['ok' => false, 'errors' => ['Instructor not found or could not be deleted.']]);
                exit;
            }

            mysqli_commit($conn);
            echo json_encode(['ok' => true]);
        } catch (Throwable $e) {
            mysqli_rollback($conn);
            echo json_encode(['ok' => false, 'errors' => ['Could not delete this instructor.']]);
        }
        exit;
    }

    if ($action === 'assign_student') {
        $instructorId = (int)($_POST['instructor_id'] ?? 0);
        $studentId    = (int)($_POST['student_id'] ?? 0);
        $subjectId    = (int)($_POST['subject_id'] ?? 0);
        if (!$instructorId || !$studentId) { echo json_encode(['ok' => false, 'errors' => ['Invalid request.']]); exit; }
        if (!$subjectId) { echo json_encode(['ok' => false, 'errors' => ['Select a subject first before assigning students.']]); exit; }

        if (!fetchInstructorById($conn, $instructorId)) {
            echo json_encode(['ok' => false, 'errors' => ['Instructor not found.']]);
            exit;
        }

        $subjCheck = mysqli_prepare($conn, "SELECT id FROM subjects WHERE id = ? LIMIT 1");
        mysqli_stmt_bind_param($subjCheck, 'i', $subjectId);
        mysqli_stmt_execute($subjCheck);
        mysqli_stmt_store_result($subjCheck);
        $subjExists = mysqli_stmt_num_rows($subjCheck) > 0;
        mysqli_stmt_close($subjCheck);
        if (!$subjExists) { echo json_encode(['ok' => false, 'errors' => ['Subject not found.']]); exit; }

        $stmt = mysqli_prepare($conn, "INSERT IGNORE INTO instructor_students (users_id, student_id, subject_id) VALUES (?, ?, ?)");
        mysqli_stmt_bind_param($stmt, 'iii', $instructorId, $studentId, $subjectId);
        $ok = mysqli_stmt_execute($stmt);
        mysqli_stmt_close($stmt);
        echo json_encode(['ok' => (bool)$ok]);
        exit;
    }

    if ($action === 'unassign_student') {
        $instructorId = (int)($_POST['instructor_id'] ?? 0);
        $studentId    = (int)($_POST['student_id'] ?? 0);
        $subjectId    = (int)($_POST['subject_id'] ?? 0);
        if (!$instructorId || !$studentId || !$subjectId) { echo json_encode(['ok' => false, 'errors' => ['Invalid request.']]); exit; }

        $stmt = mysqli_prepare($conn, "DELETE FROM instructor_students WHERE users_id = ? AND student_id = ? AND subject_id = ?");
        mysqli_stmt_bind_param($stmt, 'iii', $instructorId, $studentId, $subjectId);
        $ok = mysqli_stmt_execute($stmt);
        mysqli_stmt_close($stmt);
        echo json_encode(['ok' => (bool)$ok]);
        exit;
    }

    echo json_encode(['ok' => false, 'errors' => ['Unknown action.']]);
    exit;
}

$selectedInstructorId = isset($_GET['instructor_id']) ? (int)$_GET['instructor_id'] : 0;
$selectedInstructor = $selectedInstructorId ? fetchInstructorById($conn, $selectedInstructorId) : null;

$view = $selectedInstructor ? 'manage' : 'list';

$instructors = fetchInstructors($conn);

$selectedCourse = '';
$subjects = [];
$students = [];
$studentCounts = [];
$yearLevelCounts = [1 => 0, 2 => 0, 3 => 0, 4 => 0];
$selectedSubjectId = 0;
$selectedSubject = null;
$selectedYearLevel = 0;
$YEAR_LEVELS = [1, 2, 3, 4];

if ($view === 'manage') {
    $selectedCourse = isset($_GET['course']) && in_array($_GET['course'], $COURSES, true) ? $_GET['course'] : $COURSES[0];
    $subjects = fetchSubjectsForCourse($conn, $selectedCourse);

    $selectedSubjectId = isset($_GET['subject_id']) ? (int)$_GET['subject_id'] : 0;
    if ($selectedSubjectId > 0) {
        $selectedSubject = fetchSubjectById($conn, $selectedSubjectId, $selectedCourse);
        if (!$selectedSubject) $selectedSubjectId = 0; // subject didn't belong to this course, ignore it
    }

    // Year level is only meaningful once a subject has been chosen.
    if ($selectedSubjectId > 0) {
        $requestedYearLevel = isset($_GET['year_level']) ? (int)$_GET['year_level'] : 0;
        if (in_array($requestedYearLevel, $YEAR_LEVELS, true)) $selectedYearLevel = $requestedYearLevel;
    }

    $studentCounts = fetchStudentCountsByCourse($conn);
    $yearLevelCounts = fetchYearLevelCountsForCourse($conn, $selectedCourse);

    if ($selectedSubjectId > 0 && $selectedYearLevel > 0) {
        $students = fetchStudentsForCourseWithAssignment($conn, $selectedCourse, $selectedInstructorId, $selectedSubjectId, $selectedYearLevel);
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Manage Instructors — Edu-PH Admin</title>
<link rel="preconnect" href="https://fonts.googleapis.com">
<link href="https://fonts.googleapis.com/css2?family=Space+Grotesk:wght@500;600;700&family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet">
<style>
  :root{
    --teal:#0f766e; --teal-dark:#0b5b54; --teal-deep:#042f2b;
    --ink:#151A33; --paper:#FFFFFF; --bg:#F5FAF9; --line:#DDEAE8;
    --sub:#5B6866; --text-3:#93A3A0; --accent:#5EEAD4;
    --ok:#0F8B6C; --ok-tint:#E6F6F1; --red:#B3261E; --red-tint:#FBEAE9;
    --warn:#B45309; --warn-tint:#FBF1E3;
    --sidebar-w:248px; --sidebar-w-collapsed:78px;
  }
  *{box-sizing:border-box;margin:0;padding:0;}
  body{font-family:'Inter',sans-serif;color:var(--ink);background:var(--bg);overflow-x:hidden;}

  .sidebar{position:fixed;top:0;left:0;bottom:0;width:var(--sidebar-w);background:var(--teal-deep);color:#fff;display:flex;flex-direction:column;z-index:100;transition:width .32s cubic-bezier(.4,0,.2,1);overflow:hidden;}
  .sidebar.collapsed{width:var(--sidebar-w-collapsed);}
  .sidebar-head{display:flex;align-items:center;gap:12px;padding:22px 20px;border-bottom:1px solid rgba(255,255,255,.1);min-height:76px;}
  .mark{width:34px;height:34px;border-radius:8px;background:var(--teal);display:flex;align-items:center;justify-content:center;flex-shrink:0;}
  .mark svg{width:18px;height:18px;}
  .mark-wordmark{font-family:'Space Grotesk',sans-serif;font-weight:700;font-size:17px;letter-spacing:-0.01em;white-space:nowrap;opacity:1;transition:opacity .2s ease;}
  .sidebar.collapsed .mark-wordmark{opacity:0;width:0;}
  .mark-wordmark span{color:var(--accent);}
  .sidebar-nav{flex:1;padding:18px 12px;overflow:hidden;}
  .nav-item{display:flex;align-items:center;gap:14px;padding:12px 14px;border-radius:10px;color:rgba(255,255,255,.72);text-decoration:none;font-size:14.5px;font-weight:500;margin-bottom:4px;white-space:nowrap;transition:background .15s ease, color .15s ease;}
  .nav-item svg{width:19px;height:19px;flex-shrink:0;}
  .nav-item:hover{background:rgba(255,255,255,.08);color:#fff;}
  .nav-item.active{background:var(--teal);color:#fff;}
  .nav-label{opacity:1;transition:opacity .18s ease;}
  .sidebar.collapsed .nav-label{opacity:0;width:0;overflow:hidden;}
  .nav-group-label{padding:14px 14px 6px;font-size:11px;font-weight:700;text-transform:uppercase;letter-spacing:.06em;color:rgba(255,255,255,.35);white-space:nowrap;}
  .sidebar.collapsed .nav-group-label{opacity:0;}
  .sidebar-foot{padding:18px 20px;border-top:1px solid rgba(255,255,255,.1);display:flex;align-items:center;gap:12px;}
  .avatar{width:36px;height:36px;border-radius:50%;background:var(--teal);display:flex;align-items:center;justify-content:center;font-family:'Space Grotesk',sans-serif;font-weight:700;font-size:14px;flex-shrink:0;}
  .foot-text{opacity:1;transition:opacity .18s ease;overflow:hidden;white-space:nowrap;}
  .sidebar.collapsed .foot-text{opacity:0;width:0;}
  .foot-text b{display:block;font-size:13.5px;}
  .foot-text a{font-size:12px;color:rgba(255,255,255,.55);text-decoration:none;}
  .foot-text a:hover{color:#fff;}

  .main{margin-left:var(--sidebar-w);transition:margin-left .32s cubic-bezier(.4,0,.2,1);min-height:100vh;}
  .main.collapsed{margin-left:var(--sidebar-w-collapsed);}
  .topbar{position:sticky;top:0;z-index:50;background:var(--paper);border-bottom:1px solid var(--line);display:flex;align-items:center;justify-content:space-between;padding:16px 32px;}
  .topbar-left{display:flex;align-items:center;gap:18px;}
  .hamburger{width:40px;height:40px;border-radius:9px;border:1px solid var(--line);background:var(--paper);display:flex;align-items:center;justify-content:center;cursor:pointer;flex-shrink:0;transition:background .15s ease;}
  .hamburger:hover{background:var(--bg);}
  .hamburger .bars{width:18px;height:13px;position:relative;}
  .hamburger .bars span{position:absolute;left:0;width:100%;height:2px;background:var(--ink);border-radius:2px;transition:transform .28s ease, opacity .2s ease, top .28s ease;}
  .hamburger .bars span:nth-child(1){top:0;}
  .hamburger .bars span:nth-child(2){top:5.5px;}
  .hamburger .bars span:nth-child(3){top:11px;}
  .hamburger.is-open .bars span:nth-child(1){top:5.5px;transform:rotate(45deg);}
  .hamburger.is-open .bars span:nth-child(2){opacity:0;}
  .hamburger.is-open .bars span:nth-child(3){top:5.5px;transform:rotate(-45deg);}
  .page-title{font-family:'Space Grotesk',sans-serif;font-weight:700;font-size:18px;}
  .page-sub{font-size:12.5px;color:var(--sub);}
  .clock-box{display:flex;align-items:center;gap:12px;background:var(--bg);border:1px solid var(--line);border-radius:11px;padding:9px 16px;}
  .clock-dot{width:7px;height:7px;border-radius:50%;background:#16A34A;animation:pulse 1.6s ease-in-out infinite;flex-shrink:0;}
  @keyframes pulse{0%,100%{box-shadow:0 0 0 0 rgba(22,163,74,.5);}50%{box-shadow:0 0 0 5px rgba(22,163,74,0);}}
  .clock-text{line-height:1.3;}
  .clock-date{font-size:11.5px;color:var(--sub);font-weight:500;}
  .clock-time{font-family:'Space Grotesk',sans-serif;font-weight:700;font-size:15px;font-variant-numeric:tabular-nums;letter-spacing:.02em;}
  .clock-time .tick{display:inline-block;animation:tickfade .4s ease;}
  @keyframes tickfade{0%{opacity:.35;transform:translateY(-2px);}100%{opacity:1;transform:translateY(0);}}

  .content{padding:32px;}
  .content-head{display:flex;align-items:flex-start;justify-content:space-between;gap:20px;margin-bottom:26px;flex-wrap:wrap;}
  .content-head h1{font-family:'Space Grotesk',sans-serif;font-size:24px;font-weight:700;margin-bottom:6px;}
  .content-head p{color:var(--sub);font-size:14.5px;}

  .btn-primary{display:flex;align-items:center;gap:8px;background:var(--teal);color:#fff;border:none;border-radius:10px;padding:12px 18px;font-family:'Inter',sans-serif;font-weight:600;font-size:14px;cursor:pointer;transition:background .15s ease;white-space:nowrap;}
  .btn-primary:hover{background:var(--teal-dark);}
  .btn-primary svg{width:16px;height:16px;}
  .btn-primary:disabled{opacity:.6;cursor:not-allowed;}
  .btn-ghost{border:1px solid var(--line);background:var(--paper);color:var(--ink);border-radius:10px;padding:11px 16px;font-weight:600;font-size:13.5px;cursor:pointer;}
  .btn-ghost:hover{background:var(--bg);}

  .back-link{display:inline-flex;align-items:center;gap:7px;color:var(--teal);text-decoration:none;font-size:13.5px;font-weight:600;margin-bottom:16px;}
  .back-link:hover{text-decoration:underline;}
  .back-link svg{width:15px;height:15px;}

  .search-box{display:flex;align-items:center;gap:8px;background:var(--paper);border:1px solid var(--line);border-radius:10px;padding:9px 14px;min-width:220px;}
  .search-box svg{width:15px;height:15px;color:var(--sub);flex-shrink:0;}
  .search-box input{border:none;outline:none;background:transparent;font-family:'Inter',sans-serif;font-size:13.5px;width:100%;color:var(--ink);}

  .table-card{background:var(--paper);border:1px solid var(--line);border-radius:14px;overflow:hidden;margin-bottom:28px;}
  table{width:100%;border-collapse:collapse;}
  thead th{text-align:left;font-size:11.5px;font-weight:700;text-transform:uppercase;letter-spacing:.04em;color:var(--sub);background:var(--bg);padding:13px 20px;border-bottom:1px solid var(--line);}
  tbody td{padding:14px 20px;font-size:13.5px;border-bottom:1px solid var(--line);vertical-align:middle;}
  tbody tr:last-child td{border-bottom:none;}
  tbody tr:hover{background:var(--bg);}
  .user-cell{display:flex;align-items:center;gap:10px;}
  .user-avatar{width:32px;height:32px;border-radius:50%;background:var(--teal-deep);color:#fff;display:flex;align-items:center;justify-content:center;font-family:'Space Grotesk',sans-serif;font-weight:700;font-size:12.5px;flex-shrink:0;}
  .user-name{font-weight:600;}
  .user-email{font-size:12px;color:var(--sub);}
  .badge{font-size:11px;font-weight:700;text-transform:uppercase;letter-spacing:.03em;padding:3px 9px;border-radius:20px;white-space:nowrap;display:inline-block;background:var(--bg);color:var(--sub);}
  .badge.count{background:#E6F6F4;color:#0f766e;}
  .row-actions{display:flex;gap:8px;justify-content:flex-end;flex-wrap:wrap;}
  .icon-btn{border:none;background:transparent;color:var(--sub);cursor:pointer;padding:7px;border-radius:8px;transition:background .15s ease, color .15s ease;}
  .icon-btn:hover{background:#FDEDEF;color:#B3261E;}
  .icon-btn.edit-btn:hover{background:#E6F6F4;color:var(--teal);}
  .icon-btn:disabled{opacity:.5;cursor:not-allowed;}
  .icon-btn svg{width:16px;height:16px;display:block;}
  .manage-btn{display:inline-flex;align-items:center;gap:6px;border:1px solid var(--line);background:var(--paper);color:var(--teal);padding:8px 14px;border-radius:9px;font-size:12.5px;font-weight:700;cursor:pointer;text-decoration:none;white-space:nowrap;transition:background .15s ease,border-color .15s ease;}
  .manage-btn:hover{background:var(--ok-tint);border-color:var(--teal);}
  .manage-btn svg{width:14px;height:14px;}
  .empty-row td{text-align:center;color:var(--sub);padding:40px 20px;}

  .instructor-badge{display:flex;align-items:center;gap:12px;background:var(--paper);border:1px solid var(--line);border-radius:11px;padding:12px 18px;margin-bottom:18px;}
  .instructor-badge .user-avatar{width:40px;height:40px;font-size:15px;}
  .instructor-badge b{font-family:'Space Grotesk',sans-serif;font-size:15px;}
  .instructor-badge span{font-size:12.5px;color:var(--sub);display:block;}

  .course-tabs{display:flex;gap:8px;flex-wrap:wrap;margin-bottom:20px;}
  .course-tab{display:flex;flex-direction:column;gap:2px;background:var(--paper);border:1px solid var(--line);border-radius:11px;padding:10px 16px;text-decoration:none;color:var(--ink);transition:border-color .15s ease, background .15s ease;min-width:110px;}
  .course-tab:hover{border-color:var(--teal);}
  .course-tab.active{border-color:var(--teal);background:#F0F9F7;}
  .course-tab b{font-family:'Space Grotesk',sans-serif;font-size:14px;}
  .course-tab span{font-size:11.5px;color:var(--sub);}

  .subjects-panel{background:var(--paper);border:1px solid var(--line);border-radius:14px;padding:18px 20px;margin-bottom:22px;}
  .subjects-panel h2{font-family:'Space Grotesk',sans-serif;font-size:16px;font-weight:700;margin-bottom:4px;}
  .subjects-panel p.hint{font-size:12.5px;color:var(--sub);margin-bottom:12px;}
  .subject-chip-list{display:flex;flex-wrap:wrap;gap:8px;}
  .subject-chip{display:flex;align-items:center;gap:6px;background:var(--bg);border:1px solid var(--line);border-radius:100px;padding:8px 14px;font-size:12.5px;font-weight:600;text-decoration:none;color:var(--ink);cursor:pointer;transition:border-color .15s ease, background .15s ease;}
  .subject-chip:hover{border-color:var(--teal);}
  .subject-chip.active{background:var(--teal);border-color:var(--teal);color:#fff;}
  .subject-chip.active .units{color:rgba(255,255,255,.8);}
  .subject-chip .units{color:var(--sub);font-weight:500;}
  .subject-empty{color:var(--sub);font-size:13px;line-height:1.6;}
  .subject-empty a{color:var(--teal);font-weight:600;}

  .roster-toolbar{display:flex;align-items:center;justify-content:space-between;gap:16px;flex-wrap:wrap;margin-bottom:18px;}

  .subject-notice{display:flex;align-items:center;gap:10px;background:var(--warn-tint);border:1px solid #F1DBB0;color:var(--warn);border-radius:11px;padding:12px 16px;font-size:13px;font-weight:600;margin-bottom:18px;}
  .subject-notice svg{width:17px;height:17px;flex-shrink:0;}

  .assign-btn{display:inline-flex;align-items:center;gap:6px;border:1px solid var(--teal);background:var(--teal);color:#fff;padding:8px 16px;border-radius:9px;font-size:12.5px;font-weight:700;cursor:pointer;white-space:nowrap;transition:background .15s ease;}
  .assign-btn:hover{background:var(--teal-dark);}
  .assign-btn:disabled{opacity:.6;cursor:not-allowed;}
  .assign-btn svg{width:14px;height:14px;}
  .assigned-pill{display:inline-flex;align-items:center;gap:8px;}
  .assigned-tag{display:inline-flex;align-items:center;gap:5px;background:var(--ok-tint);color:var(--ok);font-weight:700;font-size:12px;padding:6px 12px;border-radius:100px;}
  .assigned-tag svg{width:13px;height:13px;}
  .unassign-btn{border:1px solid var(--line);background:var(--paper);color:var(--red);padding:6px 12px;border-radius:9px;font-size:12px;font-weight:700;cursor:pointer;white-space:nowrap;transition:background .15s ease,border-color .15s ease;}
  .unassign-btn:hover{background:var(--red-tint);border-color:var(--red);}
  .unassign-btn:disabled{opacity:.6;cursor:not-allowed;}
  .other-note{font-size:11.5px;color:var(--text-3);margin-top:3px;}
  .no-subject-note{font-size:12px;color:var(--text-3);font-style:italic;}

  .year-header td{background:var(--bg);font-family:'Space Grotesk',sans-serif;font-weight:700;font-size:12.5px;letter-spacing:.02em;color:var(--teal-dark);padding:11px 20px;border-bottom:1px solid var(--line);}
  .year-header td span.badge{margin-left:8px;}
  tbody.year-group:first-of-type .year-header td{border-top:none;}
  tbody.year-group .year-header td{border-top:1px solid var(--line);}

  .modal-overlay{position:fixed;inset:0;background:rgba(4,47,43,.45);display:none;align-items:center;justify-content:center;z-index:200;padding:20px;}
  .modal-overlay.open{display:flex;}
  .modal{background:var(--paper);border-radius:16px;width:100%;max-width:460px;padding:26px;max-height:90vh;overflow-y:auto;}
  .modal h3{font-family:'Space Grotesk',sans-serif;font-size:18px;margin-bottom:4px;}
  .modal p.sub{color:var(--sub);font-size:13px;margin-bottom:20px;}
  .field{margin-bottom:16px;}
  .field-row{display:flex;gap:12px;}
  .field-row .field{flex:1;}
  .field label{display:block;font-size:12.5px;font-weight:600;color:var(--sub);margin-bottom:6px;}
  .field input, .field select{width:100%;border:1px solid var(--line);border-radius:9px;padding:10px 12px;font-family:'Inter',sans-serif;font-size:13.5px;color:var(--ink);background:var(--bg);}
  .field .field-note{display:block;font-size:11.5px;color:var(--text-3);margin-top:5px;font-weight:500;}
  .form-error{background:#FDEDEF;border:1px solid #F6C7CE;color:#B3261E;padding:10px 12px;border-radius:9px;font-size:12.5px;margin-bottom:14px;display:none;}
  .modal-actions{display:flex;justify-content:flex-end;gap:10px;margin-top:6px;}

  footer.page-footer{padding:20px 32px 32px;font-size:12.5px;color:var(--sub);display:flex;justify-content:space-between;}

  @media (max-width: 860px){
    .sidebar{transform:translateX(-100%);width:var(--sidebar-w);}
    .sidebar.collapsed{transform:translateX(-100%);width:var(--sidebar-w);}
    .sidebar.mobile-open{transform:translateX(0);}
    .main, .main.collapsed{margin-left:0;}
    .topbar{padding:14px 18px;}
    .content{padding:20px;}
    .clock-box{display:none;}
    .table-card{overflow-x:auto;}
    table{min-width:640px;}
    .field-row{flex-direction:column;}
  }
</style>
</head>
<body>
<aside class="sidebar" id="sidebar">
  <div class="sidebar-head">
    <div class="mark">
      <svg viewBox="0 0 24 24" fill="none" stroke="#fff" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
        <path d="M22 10 12 5 2 10l10 5 10-5Z"></path>
        <path d="M6 12v5c0 1.5 2.7 3 6 3s6-1.5 6-3v-5"></path>
      </svg>
    </div>
    <div class="mark-wordmark">Edu<span>-PH</span></div>
  </div>

  <nav class="sidebar-nav">
    <a href="admin-dashboard.php" class="nav-item">
      <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="3" width="7" height="9" rx="1.5"></rect><rect x="14" y="3" width="7" height="5" rx="1.5"></rect><rect x="14" y="12" width="7" height="9" rx="1.5"></rect><rect x="3" y="16" width="7" height="5" rx="1.5"></rect></svg>
      <span class="nav-label">Dashboard</span>
    </a>
    <div class="nav-group-label">People</div>
    <a href="manage-instructors.php" class="nav-item active">
      <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M20 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2"></path><circle cx="12" cy="7" r="4"></circle></svg>
      <span class="nav-label">Manage Instructors</span>
    </a>
    <a href="manage-students.php" class="nav-item">
      <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"></path><circle cx="9" cy="7" r="4"></circle><path d="M23 21v-2a4 4 0 0 0-3-3.87"></path><path d="M16 3.13a4 4 0 0 1 0 7.75"></path></svg>
      <span class="nav-label">Manage Students</span>
    </a>
    <div class="nav-group-label">Academics</div>
    <a href="manage-activities.php" class="nav-item">
      <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"></path><path d="M14 2v6h6"></path><path d="M9 13h6"></path><path d="M9 17h6"></path></svg>
      <span class="nav-label">Manage Activities</span>
    </a>
    <a href="grades.php" class="nav-item">
      <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M22 10v6M2 10l10-5 10 5-10 5-10-5Z"></path><path d="M6 12v5c0 1.5 2.7 3 6 3s6-1.5 6-3v-5"></path></svg>
      <span class="nav-label">Grades</span>
    </a>
    <a href="attendance.php" class="nav-item">
      <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="4" width="18" height="18" rx="2"></rect><line x1="16" y1="2" x2="16" y2="6"></line><line x1="8" y1="2" x2="8" y2="6"></line><line x1="3" y1="10" x2="21" y2="10"></line><path d="m9 16 2 2 4-4"></path></svg>
      <span class="nav-label">Attendance</span>
    </a>
    <div class="nav-group-label">System</div>
    <a href="settings.php" class="nav-item">
      <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="3"></circle><path d="M19.4 15a1.65 1.65 0 0 0 .33 1.82l.06.06a2 2 0 1 1-2.83 2.83l-.06-.06a1.65 1.65 0 0 0-1.82-.33 1.65 1.65 0 0 0-1 1.51V21a2 2 0 0 1-4 0v-.09A1.65 1.65 0 0 0 9 19.4a1.65 1.65 0 0 0-1.82.33l-.06.06a2 2 0 1 1-2.83-2.83l.06-.06a1.65 1.65 0 0 0 .33-1.82 1.65 1.65 0 0 0-1.51-1H3a2 2 0 0 1 0-4h.09A1.65 1.65 0 0 0 4.6 9a1.65 1.65 0 0 0-.33-1.82l-.06-.06a2 2 0 1 1 2.83-2.83l.06.06a1.65 1.65 0 0 0 1.82.33H9a1.65 1.65 0 0 0 1-1.51V3a2 2 0 0 1 4 0v.09a1.65 1.65 0 0 0 1 1.51 1.65 1.65 0 0 0 1.82-.33l.06-.06a2 2 0 1 1 2.83 2.83l-.06.06a1.65 1.65 0 0 0-.33 1.82V9a1.65 1.65 0 0 0 1.51 1H21a2 2 0 0 1 0 4h-.09a1.65 1.65 0 0 0-1.51 1z"></path></svg>
      <span class="nav-label">Settings</span>
    </a>
  </nav>

  <div class="sidebar-foot">
    <div class="avatar"><?php echo strtoupper(substr($adminName, 0, 1)); ?></div>
    <div class="foot-text">
      <b><?php echo htmlspecialchars($adminName); ?></b>
      <a href="../main/logout.php">Sign out</a>
    </div>
  </div>
</aside>

<div class="main" id="main">
  <div class="topbar">
    <div class="topbar-left">
      <button class="hamburger is-open" id="hamburgerBtn" aria-label="Toggle menu">
        <div class="bars"><span></span><span></span><span></span></div>
      </button>
      <div>
        <div class="page-title">Manage Instructors</div>
        <div class="page-sub">Welcome back, <?php echo htmlspecialchars($adminName); ?></div>
      </div>
    </div>
    <div class="clock-box">
      <span class="clock-dot"></span>
      <div class="clock-text">
        <div class="clock-date" id="clockDate">—</div>
        <div class="clock-time" id="clockTime">--:--:--</div>
      </div>
    </div>
  </div>

  <div class="content">

    <?php if ($view === 'list'): ?>

      <div class="content-head">
        <div>
          <h1>Instructors</h1>
          <p>Create instructor accounts, then open one to assign the students they'll take attendance and grades for.</p>
        </div>
        <button class="btn-primary" id="openModalBtn" type="button">
          <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><line x1="12" y1="5" x2="12" y2="19"></line><line x1="5" y1="12" x2="19" y2="12"></line></svg>
          New Instructor
        </button>
      </div>

      <div class="roster-toolbar">
        <div class="search-box">
          <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="11" cy="11" r="8"></circle><line x1="21" y1="21" x2="16.65" y2="16.65"></line></svg>
          <input type="text" id="instructorSearch" placeholder="Search by name, username, or email...">
        </div>
      </div>

      <div class="table-card">
        <table>
          <thead>
            <tr>
              <th>Instructor</th>
              <th>Department</th>
              <th>Assigned Students</th>
              <th style="text-align:right;">Actions</th>
            </tr>
          </thead>
          <tbody id="instructorsBody">
            <?php if (empty($instructors)): ?>
              <tr class="empty-row" id="emptyInstructorsRow"><td colspan="4">No instructors yet. Click "New Instructor" to add one.</td></tr>
            <?php else: foreach ($instructors as $ins):
                $name = instructorDisplayName($ins);
                $initial = strtoupper(substr($name, 0, 1));
            ?>
              <tr data-id="<?php echo (int)$ins['id']; ?>"
                  data-search="<?php echo htmlspecialchars(strtolower($name . ' ' . $ins['username'] . ' ' . $ins['email'])); ?>"
                  data-firstname="<?php echo htmlspecialchars($ins['firstname'] ?? ''); ?>"
                  data-middlename="<?php echo htmlspecialchars($ins['middlename'] ?? ''); ?>"
                  data-lastname="<?php echo htmlspecialchars($ins['lastname'] ?? ''); ?>"
                  data-address="<?php echo htmlspecialchars($ins['address'] ?? ''); ?>"
                  data-department="<?php echo htmlspecialchars($ins['department'] ?? ''); ?>"
                  data-username="<?php echo htmlspecialchars($ins['username']); ?>"
                  data-email="<?php echo htmlspecialchars($ins['email']); ?>">
                <td>
                  <div class="user-cell">
                    <div class="user-avatar"><?php echo htmlspecialchars($initial); ?></div>
                    <div>
                      <div class="user-name"><?php echo htmlspecialchars($name); ?></div>
                      <div class="user-email"><?php echo htmlspecialchars($ins['username']); ?> · <?php echo htmlspecialchars($ins['email']); ?></div>
                    </div>
                  </div>
                </td>
                <td><?php echo $ins['department'] !== '' && $ins['department'] !== null ? htmlspecialchars($ins['department']) : '<span style="color:var(--text-3);">—</span>'; ?></td>
                <td><span class="badge count"><?php echo (int)$ins['assigned_count']; ?> student<?php echo ((int)$ins['assigned_count'] === 1 ? '' : 's'); ?></span></td>
                <td>
                  <div class="row-actions">
                    <a class="manage-btn" href="manage-instructors.php?instructor_id=<?php echo (int)$ins['id']; ?>">
                      <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"></path><circle cx="9" cy="7" r="4"></circle><path d="M23 21v-2a4 4 0 0 0-3-3.87"></path><path d="M16 3.13a4 4 0 0 1 0 7.75"></path></svg>
                      Manage Students
                    </a>
                    <button class="icon-btn edit-btn edit-instructor-btn" type="button" title="Edit instructor" data-id="<?php echo (int)$ins['id']; ?>">
                      <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M12 20h9"></path><path d="M16.5 3.5a2.121 2.121 0 0 1 3 3L7 19l-4 1 1-4Z"></path></svg>
                    </button>
                    <button class="icon-btn del-instructor-btn" type="button" title="Delete instructor" data-id="<?php echo (int)$ins['id']; ?>">
                      <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="3 6 5 6 21 6"></polyline><path d="M19 6l-1 14a2 2 0 0 1-2 2H8a2 2 0 0 1-2-2L5 6"></path><path d="M10 11v6"></path><path d="M14 11v6"></path><path d="M9 6V4a1 1 0 0 1 1-1h4a1 1 0 0 1 1 1v2"></path></svg>
                    </button>
                  </div>
                </td>
              </tr>
            <?php endforeach; endif; ?>
          </tbody>
        </table>
      </div>

    <?php elseif ($view === 'manage'): ?>

      <a class="back-link" href="manage-instructors.php">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M19 12H5"></path><path d="m12 19-7-7 7-7"></path></svg>
        All Instructors
      </a>

      <div class="content-head">
        <div>
          <h1>Assign Students</h1>
          <p>Pick a course, then a subject, then assign students from that course to this instructor for that subject.</p>
        </div>
      </div>

      <div class="instructor-badge">
        <div class="user-avatar"><?php echo strtoupper(substr(instructorDisplayName($selectedInstructor), 0, 1)); ?></div>
        <div>
          <b><?php echo htmlspecialchars(instructorDisplayName($selectedInstructor)); ?></b>
          <span><?php echo htmlspecialchars($selectedInstructor['username']); ?> · <?php echo htmlspecialchars($selectedInstructor['email']); ?></span>
        </div>
      </div>

      <div class="course-tabs">
        <?php foreach ($COURSES as $c): $meta = $courseMeta[$c]; ?>
          <a class="course-tab<?php echo $c === $selectedCourse ? ' active' : ''; ?>" href="manage-instructors.php?instructor_id=<?php echo $selectedInstructorId; ?>&course=<?php echo urlencode($c); ?>">
            <b><?php echo $c; ?></b>
            <span><?php echo $studentCounts[$c] ?? 0; ?> student<?php echo (($studentCounts[$c] ?? 0) === 1 ? '' : 's'); ?></span>
          </a>
        <?php endforeach; ?>
      </div>

      <div class="subjects-panel">
        <h2>Subjects under <?php echo htmlspecialchars($selectedCourse); ?></h2>
        <?php if (empty($subjects)): ?>
          <div class="subject-empty">No subjects defined yet for <?php echo htmlspecialchars($selectedCourse); ?>. Add subjects under <a href="attendance.php?course=<?php echo urlencode($selectedCourse); ?>">Attendance &rarr; <?php echo htmlspecialchars($selectedCourse); ?></a> before assigning students, so the instructor has something to record attendance for.</div>
        <?php else: ?>
          <p class="hint">Select a subject to assign students to it.</p>
          <div class="subject-chip-list">
            <?php foreach ($subjects as $sub): ?>
              <a class="subject-chip<?php echo (int)$sub['id'] === $selectedSubjectId ? ' active' : ''; ?>"
                 href="manage-instructors.php?instructor_id=<?php echo $selectedInstructorId; ?>&course=<?php echo urlencode($selectedCourse); ?>&subject_id=<?php echo (int)$sub['id']; ?>">
                <?php echo htmlspecialchars($sub['subject_name']); ?>
                <?php if ($sub['units'] !== null): ?><span class="units">· <?php echo rtrim(rtrim(number_format((float)$sub['units'], 1), '0'), '.'); ?>u</span><?php endif; ?>
              </a>
            <?php endforeach; ?>
          </div>
        <?php endif; ?>
      </div>

      <?php if (!empty($subjects) && $selectedSubjectId === 0): ?>
        <div class="subject-notice">
          <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M10.29 3.86 1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0Z"></path><line x1="12" y1="9" x2="12" y2="13"></line><line x1="12" y1="17" x2="12.01" y2="17"></line></svg>
          Select a subject above before you can assign students.
        </div>
      <?php endif; ?>

      <?php if ($selectedSubjectId > 0): ?>
        <div class="subjects-panel">
          <h2>Year level</h2>
          <p class="hint">Select a year level to view and assign <?php echo htmlspecialchars($selectedSubject['subject_name']); ?> students.</p>
          <div class="subject-chip-list">
            <?php foreach ($YEAR_LEVELS as $yl): ?>
              <a class="subject-chip<?php echo $yl === $selectedYearLevel ? ' active' : ''; ?>"
                 href="manage-instructors.php?instructor_id=<?php echo $selectedInstructorId; ?>&course=<?php echo urlencode($selectedCourse); ?>&subject_id=<?php echo $selectedSubjectId; ?>&year_level=<?php echo $yl; ?>">
                <?php echo htmlspecialchars(yearLevelLabel($yl)); ?>
                <span class="units">· <?php echo $yearLevelCounts[$yl] ?? 0; ?></span>
              </a>
            <?php endforeach; ?>
          </div>
        </div>

        <?php if ($selectedYearLevel === 0): ?>
          <div class="subject-notice">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M10.29 3.86 1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0Z"></path><line x1="12" y1="9" x2="12" y2="13"></line><line x1="12" y1="17" x2="12.01" y2="17"></line></svg>
            Select a year level above before you can view and assign students.
          </div>
        <?php endif; ?>
      <?php endif; ?>

      <?php if ($selectedSubjectId > 0 && $selectedYearLevel > 0): ?>
        <div class="roster-toolbar">
          <div class="search-box">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="11" cy="11" r="8"></circle><line x1="21" y1="21" x2="16.65" y2="16.65"></line></svg>
            <input type="text" id="studentSearch" placeholder="Filter by name...">
          </div>
        </div>

        <div class="table-card">
          <table id="studentsTable">
            <thead>
              <tr>
                <th>Student</th>
                <th>Course</th>
                <th>Year Level</th>
                <th style="text-align:right;">Assignment</th>
              </tr>
            </thead>
            <tbody id="studentsBody">
              <?php if (empty($students)): ?>
                <tr class="empty-row"><td colspan="4">No active <?php echo htmlspecialchars(yearLevelLabel($selectedYearLevel)); ?> students found for <?php echo htmlspecialchars($selectedCourse); ?>.</td></tr>
              <?php else: foreach ($students as $s):
                  $sid = (int)$s['id'];
                  $displayName = studentDisplayName($s);
                  $initial = strtoupper(substr($s['first_name'], 0, 1));
                  $isAssignedHere = !empty($s['assignment_id']);
                  $otherCount = (int)$s['total_assignments'] - ($isAssignedHere ? 1 : 0);
              ?>
                <tr data-id="<?php echo $sid; ?>" data-search="<?php echo htmlspecialchars(strtolower($s['last_name'] . ' ' . $s['first_name'] . ' ' . $s['middle_name'])); ?>">
                  <td>
                    <div class="user-cell">
                      <div class="user-avatar"><?php echo htmlspecialchars($initial); ?></div>
                      <div class="user-name"><?php echo htmlspecialchars($displayName); ?></div>
                    </div>
                  </td>
                  <td><?php echo htmlspecialchars($selectedCourse); ?></td>
                  <td><?php echo htmlspecialchars(yearLevelLabel($s['yearlevel'])); ?></td>
                  <td style="text-align:right;">
                    <div class="assign-cell" data-student-id="<?php echo $sid; ?>">
                      <?php if ($isAssignedHere): ?>
                        <span class="assigned-pill">
                          <span class="assigned-tag">
                            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3" stroke-linecap="round" stroke-linejoin="round"><path d="M20 6 9 17l-5-5"></path></svg>
                            Assigned
                          </span>
                          <button type="button" class="unassign-btn">Unassign</button>
                        </span>
                      <?php else: ?>
                        <button type="button" class="assign-btn">
                          <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><line x1="12" y1="5" x2="12" y2="19"></line><line x1="5" y1="12" x2="19" y2="12"></line></svg>
                          Assign
                        </button>
                      <?php endif; ?>
                      <?php if ($otherCount > 0): ?>
                        <div class="other-note">Also assigned to <?php echo $otherCount; ?> other instructor<?php echo $otherCount === 1 ? '' : 's'; ?> for this subject</div>
                      <?php endif; ?>
                    </div>
                  </td>
                </tr>
              <?php endforeach; endif; ?>
            </tbody>
          </table>
        </div>
      <?php endif; ?>

    <?php endif; ?>

  </div>

  <footer class="page-footer">
    <span>&copy; 2026 Edu-PH</span>
    <span>Admin Portal v1.0</span>
  </footer>
</div>

<div class="modal-overlay" id="modalOverlay">
  <div class="modal">
    <h3>New Instructor</h3>
    <p class="sub">Create a portal account for an instructor.</p>
    <div class="form-error" id="formError"></div>
    <form id="instructorForm">
      <div class="field-row">
        <div class="field">
          <label for="f-firstname">First name</label>
          <input type="text" id="f-firstname" maxlength="100" required>
        </div>
        <div class="field">
          <label for="f-lastname">Last name</label>
          <input type="text" id="f-lastname" maxlength="100" required>
        </div>
      </div>
      <div class="field">
        <label for="f-middlename">Middle name (optional)</label>
        <input type="text" id="f-middlename" maxlength="100">
      </div>
      <div class="field">
        <label for="f-department">Department</label>
        <select id="f-department">
          <option value="">— Not specified —</option>
          <?php foreach ($COURSES as $c): ?>
            <option value="<?php echo $c; ?>"><?php echo $c; ?> — <?php echo htmlspecialchars($courseMeta[$c]['label']); ?></option>
          <?php endforeach; ?>
        </select>
      </div>
      <div class="field-row">
        <div class="field">
          <label for="f-username">Username</label>
          <input type="text" id="f-username" maxlength="55" required>
        </div>
        <div class="field">
          <label for="f-email">Email</label>
          <input type="email" id="f-email" maxlength="150" required>
        </div>
      </div>
      <div class="field">
        <label for="f-address">Address (optional)</label>
        <input type="text" id="f-address" maxlength="255">
      </div>
      <div class="field">
        <label for="f-password">Temporary password</label>
        <input type="text" id="f-password" placeholder="6-55 characters" required>
      </div>
      <div class="modal-actions">
        <button type="button" class="btn-ghost" id="cancelModalBtn">Cancel</button>
        <button type="submit" class="btn-primary" id="submitBtn">Create Account</button>
      </div>
    </form>
  </div>
</div>

<div class="modal-overlay" id="editModalOverlay">
  <div class="modal">
    <h3>Edit Instructor</h3>
    <p class="sub">Update this instructor's account information.</p>
    <div class="form-error" id="editFormError"></div>
    <form id="editInstructorForm">
      <input type="hidden" id="ef-id">
      <div class="field-row">
        <div class="field">
          <label for="ef-firstname">First name</label>
          <input type="text" id="ef-firstname" maxlength="100" required>
        </div>
        <div class="field">
          <label for="ef-lastname">Last name</label>
          <input type="text" id="ef-lastname" maxlength="100" required>
        </div>
      </div>
      <div class="field">
        <label for="ef-middlename">Middle name (optional)</label>
        <input type="text" id="ef-middlename" maxlength="100">
      </div>
      <div class="field">
        <label for="ef-department">Department</label>
        <select id="ef-department">
          <option value="">— Not specified —</option>
          <?php foreach ($COURSES as $c): ?>
            <option value="<?php echo $c; ?>"><?php echo $c; ?> — <?php echo htmlspecialchars($courseMeta[$c]['label']); ?></option>
          <?php endforeach; ?>
        </select>
      </div>
      <div class="field-row">
        <div class="field">
          <label for="ef-username">Username</label>
          <input type="text" id="ef-username" maxlength="55" required>
        </div>
        <div class="field">
          <label for="ef-email">Email</label>
          <input type="email" id="ef-email" maxlength="150" required>
        </div>
      </div>
      <div class="field">
        <label for="ef-address">Address (optional)</label>
        <input type="text" id="ef-address" maxlength="255">
      </div>
      <div class="field">
        <label for="ef-password">New password (optional)</label>
        <input type="text" id="ef-password" placeholder="Leave blank to keep current password">
        <span class="field-note">Only fill this in if you want to reset the password.</span>
      </div>
      <div class="modal-actions">
        <button type="button" class="btn-ghost" id="cancelEditModalBtn">Cancel</button>
        <button type="submit" class="btn-primary" id="editSubmitBtn">Save Changes</button>
      </div>
    </form>
  </div>
</div>

<script>
  const sidebar = document.getElementById('sidebar');
  const main = document.getElementById('main');
  const hamburgerBtn = document.getElementById('hamburgerBtn');
  const isMobile = () => window.innerWidth <= 860;
  let sidebarOpen = true;
  function applySidebarState(){
    if (isMobile()) {
      sidebar.classList.toggle('mobile-open', sidebarOpen);
      sidebar.classList.remove('collapsed');
      main.classList.remove('collapsed');
    } else {
      sidebar.classList.remove('mobile-open');
      sidebar.classList.toggle('collapsed', !sidebarOpen);
      main.classList.toggle('collapsed', !sidebarOpen);
    }
    hamburgerBtn.classList.toggle('is-open', sidebarOpen);
  }
  hamburgerBtn.addEventListener('click', () => { sidebarOpen = !sidebarOpen; applySidebarState(); });
  window.addEventListener('resize', applySidebarState);
  applySidebarState();

  const clockDate = document.getElementById('clockDate');
  const clockTime = document.getElementById('clockTime');
  function renderClock(){
    const now = new Date();
    const dateStr = now.toLocaleDateString('en-PH', { timeZone: 'Asia/Manila', weekday: 'long', year: 'numeric', month: 'long', day: 'numeric' });
    const timeStr = now.toLocaleTimeString('en-PH', { timeZone: 'Asia/Manila', hour: '2-digit', minute: '2-digit', second: '2-digit', hour12: true });
    clockDate.textContent = dateStr + ' · PH Time';
    const parts = timeStr.split(':');
    clockTime.innerHTML = parts.slice(0, 2).join(':') + ':<span class="tick">' + parts[2] + '</span>';
  }
  renderClock();
  setInterval(renderClock, 1000);

  function escapeHtml(str){
    const div = document.createElement('div');
    div.textContent = str == null ? '' : str;
    return div.innerHTML;
  }

  <?php if ($view === 'list'): ?>
  const instructorSearch = document.getElementById('instructorSearch');
  const instructorsBody = document.getElementById('instructorsBody');
  instructorSearch.addEventListener('input', () => {
    const q = instructorSearch.value.trim().toLowerCase();
    instructorsBody.querySelectorAll('tr[data-search]').forEach(row => {
      row.style.display = row.dataset.search.includes(q) ? '' : 'none';
    });
  });

  // ---- Add instructor modal ----
  const modalOverlay = document.getElementById('modalOverlay');
  const openModalBtn = document.getElementById('openModalBtn');
  const cancelModalBtn = document.getElementById('cancelModalBtn');
  const instructorForm = document.getElementById('instructorForm');
  const formError = document.getElementById('formError');
  const submitBtn = document.getElementById('submitBtn');

  function openModal(){ modalOverlay.classList.add('open'); formError.style.display = 'none'; instructorForm.reset(); }
  function closeModal(){ modalOverlay.classList.remove('open'); }
  openModalBtn.addEventListener('click', openModal);
  cancelModalBtn.addEventListener('click', closeModal);
  modalOverlay.addEventListener('click', (e) => { if (e.target === modalOverlay) closeModal(); });
  document.addEventListener('keydown', (e) => {
    if (e.key === 'Escape') {
      if (modalOverlay.classList.contains('open')) closeModal();
      if (editModalOverlay.classList.contains('open')) closeEditModal();
    }
  });

  function buildInstructorRow(id, name, username, email, department, extra){
    extra = extra || {};
    const tr = document.createElement('tr');
    tr.dataset.id = id;
    tr.dataset.search = (name + ' ' + username + ' ' + email).toLowerCase();
    tr.dataset.firstname = extra.firstname || '';
    tr.dataset.middlename = extra.middlename || '';
    tr.dataset.lastname = extra.lastname || '';
    tr.dataset.address = extra.address || '';
    tr.dataset.department = department || '';
    tr.dataset.username = username;
    tr.dataset.email = email;
    const initial = name.charAt(0).toUpperCase();
    tr.innerHTML = `
      <td>
        <div class="user-cell">
          <div class="user-avatar">${escapeHtml(initial)}</div>
          <div>
            <div class="user-name">${escapeHtml(name)}</div>
            <div class="user-email">${escapeHtml(username)} · ${escapeHtml(email)}</div>
          </div>
        </div>
      </td>
      <td>${department ? escapeHtml(department) : '<span style="color:var(--text-3);">—</span>'}</td>
      <td><span class="badge count">0 students</span></td>
      <td>
        <div class="row-actions">
          <a class="manage-btn" href="manage-instructors.php?instructor_id=${id}">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"></path><circle cx="9" cy="7" r="4"></circle><path d="M23 21v-2a4 4 0 0 0-3-3.87"></path><path d="M16 3.13a4 4 0 0 1 0 7.75"></path></svg>
            Manage Students
          </a>
          <button class="icon-btn edit-btn edit-instructor-btn" type="button" title="Edit instructor" data-id="${id}">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M12 20h9"></path><path d="M16.5 3.5a2.121 2.121 0 0 1 3 3L7 19l-4 1 1-4Z"></path></svg>
          </button>
          <button class="icon-btn del-instructor-btn" type="button" title="Delete instructor" data-id="${id}">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="3 6 5 6 21 6"></polyline><path d="M19 6l-1 14a2 2 0 0 1-2 2H8a2 2 0 0 1-2-2L5 6"></path><path d="M10 11v6"></path><path d="M14 11v6"></path><path d="M9 6V4a1 1 0 0 1 1-1h4a1 1 0 0 1 1 1v2"></path></svg>
          </button>
        </div>
      </td>
    `;
    return tr;
  }

  instructorForm.addEventListener('submit', async (e) => {
    e.preventDefault();
    formError.style.display = 'none';

    const firstname  = document.getElementById('f-firstname').value.trim();
    const middlename = document.getElementById('f-middlename').value.trim();
    const lastname   = document.getElementById('f-lastname').value.trim();
    const department = document.getElementById('f-department').value;
    const username    = document.getElementById('f-username').value.trim();
    const email       = document.getElementById('f-email').value.trim();
    const address     = document.getElementById('f-address').value.trim();
    const password    = document.getElementById('f-password').value;

    if (!firstname || !lastname || !username || !email || password.length < 6) {
      formError.textContent = 'Please fill in the required fields (password at least 6 characters).';
      formError.style.display = 'block';
      return;
    }

    submitBtn.disabled = true;
    submitBtn.textContent = 'Creating...';

    try {
      const body = new URLSearchParams({
        ajax: 'add_instructor', firstname, middlename, lastname, department, username, email, address, password
      });
      const res = await fetch('manage-instructors.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
        body: body.toString()
      });
      if (!res.ok) throw new Error('Request failed');
      const data = await res.json();

      if (!data.ok) {
        formError.textContent = (data.errors && data.errors[0]) || 'Something went wrong.';
        formError.style.display = 'block';
        return;
      }

      const emptyRow = document.getElementById('emptyInstructorsRow');
      if (emptyRow) emptyRow.remove();

      instructorsBody.appendChild(buildInstructorRow(data.id, data.name, data.username, data.email, data.department, {
        firstname, middlename, lastname, address
      }));
      closeModal();
    } catch (err) {
      formError.textContent = 'Network error. Please try again.';
      formError.style.display = 'block';
    } finally {
      submitBtn.disabled = false;
      submitBtn.textContent = 'Create Account';
    }
  });

  // ---- Edit instructor modal ----
  const editModalOverlay = document.getElementById('editModalOverlay');
  const cancelEditModalBtn = document.getElementById('cancelEditModalBtn');
  const editInstructorForm = document.getElementById('editInstructorForm');
  const editFormError = document.getElementById('editFormError');
  const editSubmitBtn = document.getElementById('editSubmitBtn');
  let editingRow = null;

  function openEditModal(row){
    editingRow = row;
    editFormError.style.display = 'none';
    document.getElementById('ef-id').value = row.dataset.id;
    document.getElementById('ef-firstname').value = row.dataset.firstname || '';
    document.getElementById('ef-middlename').value = row.dataset.middlename || '';
    document.getElementById('ef-lastname').value = row.dataset.lastname || '';
    document.getElementById('ef-address').value = row.dataset.address || '';
    document.getElementById('ef-department').value = row.dataset.department || '';
    document.getElementById('ef-username').value = row.dataset.username || '';
    document.getElementById('ef-email').value = row.dataset.email || '';
    document.getElementById('ef-password').value = '';
    editModalOverlay.classList.add('open');
  }
  function closeEditModal(){ editModalOverlay.classList.remove('open'); editingRow = null; }
  cancelEditModalBtn.addEventListener('click', closeEditModal);
  editModalOverlay.addEventListener('click', (e) => { if (e.target === editModalOverlay) closeEditModal(); });

  function updateInstructorRow(row, data){
    row.dataset.firstname = data.firstname || '';
    row.dataset.middlename = data.middlename || '';
    row.dataset.lastname = data.lastname || '';
    row.dataset.address = data.address || '';
    row.dataset.department = data.department || '';
    row.dataset.username = data.username;
    row.dataset.email = data.email;
    row.dataset.search = (data.name + ' ' + data.username + ' ' + data.email).toLowerCase();

    const initial = data.name.charAt(0).toUpperCase();
    row.querySelector('.user-avatar').textContent = initial;
    row.querySelector('.user-name').textContent = data.name;
    row.querySelector('.user-email').textContent = data.username + ' · ' + data.email;
    const deptCell = row.children[1];
    deptCell.innerHTML = data.department ? escapeHtml(data.department) : '<span style="color:var(--text-3);">—</span>';
  }

  instructorsBody.addEventListener('click', (e) => {
    const editBtn = e.target.closest('.edit-instructor-btn');
    if (!editBtn) return;
    const row = editBtn.closest('tr');
    if (row) openEditModal(row);
  });

  editInstructorForm.addEventListener('submit', async (e) => {
    e.preventDefault();
    editFormError.style.display = 'none';

    const id          = document.getElementById('ef-id').value;
    const firstname   = document.getElementById('ef-firstname').value.trim();
    const middlename  = document.getElementById('ef-middlename').value.trim();
    const lastname    = document.getElementById('ef-lastname').value.trim();
    const department  = document.getElementById('ef-department').value;
    const username    = document.getElementById('ef-username').value.trim();
    const email       = document.getElementById('ef-email').value.trim();
    const address     = document.getElementById('ef-address').value.trim();
    const password    = document.getElementById('ef-password').value;

    if (!firstname || !lastname || !username || !email) {
      editFormError.textContent = 'Please fill in the required fields.';
      editFormError.style.display = 'block';
      return;
    }
    if (password && password.length < 6) {
      editFormError.textContent = 'New password must be at least 6 characters, or left blank.';
      editFormError.style.display = 'block';
      return;
    }

    editSubmitBtn.disabled = true;
    editSubmitBtn.textContent = 'Saving...';

    try {
      const body = new URLSearchParams({
        ajax: 'edit_instructor', id, firstname, middlename, lastname, department, username, email, address, password
      });
      const res = await fetch('manage-instructors.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
        body: body.toString()
      });
      if (!res.ok) throw new Error('Request failed');
      const data = await res.json();

      if (!data.ok) {
        editFormError.textContent = (data.errors && data.errors[0]) || 'Something went wrong.';
        editFormError.style.display = 'block';
        return;
      }

      if (editingRow) updateInstructorRow(editingRow, data);
      closeEditModal();
    } catch (err) {
      editFormError.textContent = 'Network error. Please try again.';
      editFormError.style.display = 'block';
    } finally {
      editSubmitBtn.disabled = false;
      editSubmitBtn.textContent = 'Save Changes';
    }
  });

  // ---- Delete instructor ----
  instructorsBody.addEventListener('click', async (e) => {
    const btn = e.target.closest('.del-instructor-btn');
    if (!btn) return;
    const id = btn.dataset.id;
    if (!confirm('Delete this instructor? Their student assignments will also be removed.')) return;
    btn.disabled = true;
    try {
      const res = await fetch('manage-instructors.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
        body: 'ajax=delete_instructor&id=' + encodeURIComponent(id)
      });
      if (!res.ok) throw new Error('Request failed');
      const data = await res.json();
      if (data.ok) {
        const row = btn.closest('tr');
        row.remove();
        if (!instructorsBody.querySelector('tr[data-id]')) {
          const tr = document.createElement('tr');
          tr.className = 'empty-row';
          tr.id = 'emptyInstructorsRow';
          tr.innerHTML = '<td colspan="4">No instructors yet. Click "New Instructor" to add one.</td>';
          instructorsBody.appendChild(tr);
        }
      } else {
        alert((data.errors && data.errors[0]) || 'Could not delete this instructor.');
        btn.disabled = false;
      }
    } catch (err) {
      alert('Network error. Please try again.');
      btn.disabled = false;
    }
  });
  <?php endif; ?>

  <?php if ($view === 'manage'): ?>
  const INSTRUCTOR_ID = <?php echo (int)$selectedInstructorId; ?>;
  const SUBJECT_ID = <?php echo (int)$selectedSubjectId; ?>;

  const studentSearch = document.getElementById('studentSearch');
  const studentsTable = document.getElementById('studentsTable');
  const studentsBody = document.getElementById('studentsBody');
  if (studentSearch && studentsBody) {
    studentSearch.addEventListener('input', () => {
      const q = studentSearch.value.trim().toLowerCase();
      studentsBody.querySelectorAll('tr[data-search]').forEach(row => {
        row.style.display = row.dataset.search.includes(q) ? '' : 'none';
      });
    });
  }

  function assignedCellHtml(otherCount){
    let html = `
      <span class="assigned-pill">
        <span class="assigned-tag">
          <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3" stroke-linecap="round" stroke-linejoin="round"><path d="M20 6 9 17l-5-5"></path></svg>
          Assigned
        </span>
        <button type="button" class="unassign-btn">Unassign</button>
      </span>`;
    if (otherCount > 0) {
      html += `<div class="other-note">Also assigned to ${otherCount} other instructor${otherCount === 1 ? '' : 's'} for this subject</div>`;
    }
    return html;
  }

  function unassignedCellHtml(otherCount){
    let html = `
      <button type="button" class="assign-btn">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><line x1="12" y1="5" x2="12" y2="19"></line><line x1="5" y1="12" x2="19" y2="12"></line></svg>
        Assign
      </button>`;
    if (otherCount > 0) {
      html += `<div class="other-note">Also assigned to ${otherCount} other instructor${otherCount === 1 ? '' : 's'} for this subject</div>`;
    }
    return html;
  }

  if (studentsTable) {
    studentsTable.addEventListener('click', async (e) => {
      const assignBtn = e.target.closest('.assign-btn');
      const unassignBtn = e.target.closest('.unassign-btn');
      if (!assignBtn && !unassignBtn) return;

      if (!SUBJECT_ID) {
        alert('Select a subject first before assigning students.');
        return;
      }

      const cell = e.target.closest('.assign-cell');
      const studentId = cell.dataset.studentId;
      const action = assignBtn ? 'assign_student' : 'unassign_student';
      const btnEl = assignBtn || unassignBtn;
      btnEl.disabled = true;

      try {
        const res = await fetch('manage-instructors.php', {
          method: 'POST',
          headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
          body: 'ajax=' + action + '&instructor_id=' + encodeURIComponent(INSTRUCTOR_ID) + '&student_id=' + encodeURIComponent(studentId) + '&subject_id=' + encodeURIComponent(SUBJECT_ID)
        });
        if (!res.ok) throw new Error('Request failed');
        const data = await res.json();
        if (!data.ok) {
          alert((data.errors && data.errors[0]) || 'Could not update assignment.');
          btnEl.disabled = false;
          return;
        }
        const otherNote = cell.querySelector('.other-note');
        const otherCount = otherNote ? parseInt(otherNote.textContent, 10) || 0 : 0;
        cell.innerHTML = action === 'assign_student' ? assignedCellHtml(otherCount) : unassignedCellHtml(otherCount);
      } catch (err) {
        alert('Network error. Please try again.');
        btnEl.disabled = false;
      }
    });
  }
  <?php endif; ?>
</script>
</body>
</html>