<?php
session_start();
require_once __DIR__ . '/../db.php';
if (empty($_SESSION['id']) || (($_SESSION['role'] ?? 'instructor') !== 'admin')) {
    header('Location: ../auth/login.php');
    exit;
}

$adminName = $_SESSION['admin_name'] ?? $_SESSION['name'] ?? 'Admin';

$dbError = null;

/* ---------------------------------------------------------------------
   Ensure supporting tables exist (defensive — mirrors dashboard.php /
   manage-activities.php pattern so this page never hard-crashes on a
   fresh database).
--------------------------------------------------------------------- */
function eduPhEnsureTable($conn, $table, $createSql, &$dbError)
{
    $check = mysqli_query($conn, "SHOW TABLES LIKE '{$table}'");
    if ($check && mysqli_num_rows($check) === 0) {
        if (!mysqli_query($conn, $createSql)) {
            $dbError = "Could not create the \"{$table}\" table: " . mysqli_error($conn);
        }
    }
}

eduPhEnsureTable($conn, 'users', "CREATE TABLE users (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    username VARCHAR(100) NOT NULL,
    email VARCHAR(150) NOT NULL,
    password VARCHAR(255) NOT NULL,
    role ENUM('instructor','admin') NOT NULL DEFAULT 'instructor',
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
)", $dbError);

// Older installs may have `users` without a role column — migrate it in.
if (!$dbError) {
    $roleColCheck = mysqli_query($conn, "SHOW COLUMNS FROM users LIKE 'role'");
    if ($roleColCheck && mysqli_num_rows($roleColCheck) === 0) {
        if (!mysqli_query($conn, "ALTER TABLE users ADD COLUMN role ENUM('instructor','admin') NOT NULL DEFAULT 'instructor' AFTER password")) {
            $dbError = 'Could not add "role" column to users: ' . mysqli_error($conn);
        }
    }
}

eduPhEnsureTable($conn, 'students', "CREATE TABLE students (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    firstname VARCHAR(100) NOT NULL,
    middlename VARCHAR(100) NULL,
    lastname VARCHAR(100) NOT NULL,
    suffix VARCHAR(20) NULL,
    age INT UNSIGNED NULL,
    course ENUM('BSIT','BEED','BSCRIM','BSA','BSBA') NOT NULL,
    yearlevel ENUM('1st Year','2nd Year','3rd Year','4th Year') NULL,
    status ENUM('active','drop') NOT NULL DEFAULT 'active',
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
)", $dbError);

eduPhEnsureTable($conn, 'activities', "CREATE TABLE activities (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    title VARCHAR(200) NOT NULL,
    description TEXT NULL,
    type ENUM('quiz','exam','assignment','announcement') NOT NULL DEFAULT 'announcement',
    department ENUM('ALL','BSIT','BEED','BSCRIM','BSA','BSBA') NOT NULL DEFAULT 'ALL',
    year_level ENUM('1st Year','2nd Year','3rd Year','4th Year') NULL,
    activity_date DATE NULL,
    posted_by VARCHAR(150) NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
)", $dbError);

eduPhEnsureTable($conn, 'grades', "CREATE TABLE grades (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    student_id INT UNSIGNED NOT NULL,
    instructor_id INT UNSIGNED NULL,
    subject VARCHAR(150) NOT NULL,
    grade DECIMAL(5,2) NULL,
    remarks ENUM('passed','failed','incomplete') NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
)", $dbError);

eduPhEnsureTable($conn, 'attendance', "CREATE TABLE attendance (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    student_id INT UNSIGNED NOT NULL,
    instructor_id INT UNSIGNED NULL,
    attendance_date DATE NOT NULL,
    status ENUM('present','absent','late','excused') NOT NULL DEFAULT 'present',
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
)", $dbError);

/* ---------------------------------------------------------------------
   AJAX endpoint (this same file) — instructor account management.
--------------------------------------------------------------------- */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && !$dbError) {
    header('Content-Type: application/json');
    $raw  = file_get_contents('php://input');
    $body = json_decode($raw, true);
    if (!is_array($body)) {
        $body = $_POST;
    }
    $action = $body['action'] ?? '';

    if ($action === 'create_instructor') {
        $username = trim((string)($body['username'] ?? ''));
        $email    = trim((string)($body['email'] ?? ''));
        $password = (string)($body['password'] ?? '');
        $role     = (string)($body['role'] ?? 'instructor');

        $errors = [];
        if ($username === '' || mb_strlen($username) > 100) {
            $errors[] = 'Username is required (max 100 characters).';
        }
        if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $errors[] = 'A valid email is required.';
        }
        if (strlen($password) < 6) {
            $errors[] = 'Password must be at least 6 characters.';
        }
        if (!in_array($role, ['instructor', 'admin'], true)) {
            $errors[] = 'Invalid role.';
        }

        if (!$errors) {
            $dupCheck = mysqli_prepare($conn, "SELECT id FROM users WHERE email = ? OR username = ? LIMIT 1");
            mysqli_stmt_bind_param($dupCheck, 'ss', $email, $username);
            mysqli_stmt_execute($dupCheck);
            mysqli_stmt_store_result($dupCheck);
            if (mysqli_stmt_num_rows($dupCheck) > 0) {
                $errors[] = 'An account with that username or email already exists.';
            }
            mysqli_stmt_close($dupCheck);
        }

        if ($errors) {
            echo json_encode(['ok' => false, 'errors' => $errors]);
            exit;
        }

        // NOTE: password is stored as plain text (no hashing) per request.
        $stmt = mysqli_prepare(
            $conn,
            "INSERT INTO users (username, email, password, role) VALUES (?, ?, ?, ?)"
        );
        if (!$stmt) {
            echo json_encode(['ok' => false, 'errors' => ['Database error: ' . mysqli_error($conn)]]);
            exit;
        }
        mysqli_stmt_bind_param($stmt, 'ssss', $username, $email, $password, $role);
        $success = mysqli_stmt_execute($stmt);
        $newId   = mysqli_insert_id($conn);
        mysqli_stmt_close($stmt);

        if (!$success) {
            echo json_encode(['ok' => false, 'errors' => ['Could not create the account.']]);
            exit;
        }
        echo json_encode(['ok' => true, 'id' => $newId, 'username' => $username, 'email' => $email, 'role' => $role]);
        exit;
    }

    if ($action === 'update_role') {
        $id   = (int)($body['id'] ?? 0);
        $role = (string)($body['role'] ?? '');
        if ($id <= 0 || !in_array($role, ['instructor', 'admin'], true)) {
            echo json_encode(['ok' => false, 'errors' => ['Invalid request.']]);
            exit;
        }
        if ($id === (int)$_SESSION['id'] && $role !== 'admin') {
            echo json_encode(['ok' => false, 'errors' => ["You can't remove your own admin access."]]);
            exit;
        }
        $stmt = mysqli_prepare($conn, "UPDATE users SET role = ? WHERE id = ?");
        mysqli_stmt_bind_param($stmt, 'si', $role, $id);
        $success = mysqli_stmt_execute($stmt);
        mysqli_stmt_close($stmt);
        echo json_encode(['ok' => (bool)$success]);
        exit;
    }

    if ($action === 'delete_instructor') {
        $id = (int)($body['id'] ?? 0);
        if ($id <= 0) {
            echo json_encode(['ok' => false, 'errors' => ['Invalid id.']]);
            exit;
        }
        if ($id === (int)$_SESSION['id']) {
            echo json_encode(['ok' => false, 'errors' => ["You can't delete your own account while signed in."]]);
            exit;
        }
        $stmt = mysqli_prepare($conn, "DELETE FROM users WHERE id = ?");
        mysqli_stmt_bind_param($stmt, 'i', $id);
        $success = mysqli_stmt_execute($stmt);
        mysqli_stmt_close($stmt);
        echo json_encode(['ok' => (bool)$success]);
        exit;
    }

    echo json_encode(['ok' => false, 'errors' => ['Unknown action.']]);
    exit;
}

/* ---------------------------------------------------------------------
   Overview stats
--------------------------------------------------------------------- */
$totalInstructors = 0;
$totalAdmins      = 0;
$totalStudents    = 0;
$activeStudents   = 0;
$totalActivities  = 0;
$courses = ['BSIT', 'BEED', 'BSCRIM', 'BSA', 'BSBA'];
$courseCounts = array_fill_keys($courses, 0);

if (!$dbError) {
    $r = mysqli_query($conn, "SELECT role, COUNT(*) AS total FROM users GROUP BY role");
    if ($r) {
        while ($row = mysqli_fetch_assoc($r)) {
            if ($row['role'] === 'admin') {
                $totalAdmins = (int)$row['total'];
            } else {
                $totalInstructors = (int)$row['total'];
            }
        }
    }

    $r = mysqli_query($conn, "SELECT COUNT(*) AS total FROM students");
    if ($r) { $totalStudents = (int)(mysqli_fetch_assoc($r)['total'] ?? 0); }

    $r = mysqli_query($conn, "SELECT course, COUNT(*) AS total FROM students WHERE status = 'active' GROUP BY course");
    if ($r) {
        while ($row = mysqli_fetch_assoc($r)) {
            if (isset($courseCounts[$row['course']])) {
                $courseCounts[$row['course']] = (int)$row['total'];
                $activeStudents += (int)$row['total'];
            }
        }
    }

    $r = mysqli_query($conn, "SELECT COUNT(*) AS total FROM activities");
    if ($r) { $totalActivities = (int)(mysqli_fetch_assoc($r)['total'] ?? 0); }
}

/* ---------------------------------------------------------------------
   Instructor / admin account list
--------------------------------------------------------------------- */
$accounts = [];
if (!$dbError) {
    $r = mysqli_query($conn, "SELECT id, username, email, role, created_at FROM users ORDER BY role DESC, username ASC");
    if ($r) {
        while ($row = mysqli_fetch_assoc($r)) {
            $accounts[] = $row;
        }
    } else {
        $dbError = 'Could not read user accounts: ' . mysqli_error($conn);
    }
}

$courseMeta = [
    'BSIT'   => ['label' => 'BS Information Technology', 'color' => '#0f766e', 'tint' => '#E6F6F4'],
    'BEED'   => ['label' => 'BS Elementary Education',   'color' => '#0F8B6C', 'tint' => '#E6F6F1'],
    'BSCRIM' => ['label' => 'BS Criminology',             'color' => '#B3261E', 'tint' => '#FBEAE9'],
    'BSA'    => ['label' => 'BS Accountancy',             'color' => '#B45309', 'tint' => '#FBF1E3'],
    'BSBA'   => ['label' => 'BS Business Administration', 'color' => '#6D28D9', 'tint' => '#F1EBFC'],
];
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Admin Dashboard — Edu-PH</title>
<link rel="preconnect" href="https://fonts.googleapis.com">
<link href="https://fonts.googleapis.com/css2?family=Space+Grotesk:wght@500;600;700&family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet">
<style>
  :root{
    --teal:#0f766e;
    --teal-dark:#0b5b54;
    --teal-deep:#042f2b;
    --ink:#151A33;
    --paper:#FFFFFF;
    --bg:#F5FAF9;
    --line:#DDEAE8;
    --sub:#5B6866;
    --accent:#5EEAD4;
    --sidebar-w:248px;
    --sidebar-w-collapsed:78px;
  }
  *{box-sizing:border-box;margin:0;padding:0;}
  body{font-family:'Inter',sans-serif;color:var(--ink);background:var(--bg);overflow-x:hidden;}
  .sidebar{
    position:fixed;top:0;left:0;bottom:0;width:var(--sidebar-w);
    background:var(--teal-deep);color:#fff;display:flex;flex-direction:column;
    z-index:100;transition:width .32s cubic-bezier(.4,0,.2,1);overflow:hidden;
  }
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
  .db-error{display:flex;gap:10px;align-items:flex-start;background:#FDEDEF;border:1px solid #F6C7CE;color:#B3261E;padding:13px 16px;border-radius:10px;font-size:13.5px;line-height:1.55;margin-bottom:24px;}
  .db-error svg{width:17px;height:17px;flex-shrink:0;margin-top:1px;}
  .stat-grid{display:grid;grid-template-columns:repeat(5, 1fr);gap:18px;margin-bottom:30px;}
  .stat-card{background:var(--paper);border:1px solid var(--line);border-radius:14px;padding:22px 24px;display:flex;flex-direction:column;gap:14px;}
  .stat-icon{width:38px;height:38px;border-radius:10px;display:flex;align-items:center;justify-content:center;}
  .stat-icon svg{width:19px;height:19px;}
  .stat-label{font-size:12.5px;font-weight:600;text-transform:uppercase;letter-spacing:.04em;color:var(--sub);}
  .stat-value{font-family:'Space Grotesk',sans-serif;font-size:30px;font-weight:700;}
  .stat-foot{font-size:12.5px;color:var(--sub);}
  @media (max-width: 1180px){.stat-grid{grid-template-columns:repeat(3, 1fr);}}
  @media (max-width: 640px){.stat-grid{grid-template-columns:1fr;}}
  .course-grid{display:grid;grid-template-columns:repeat(5, 1fr);gap:18px;margin-bottom:34px;}
  @media (max-width: 1180px){.course-grid{grid-template-columns:repeat(3, 1fr);}}
  @media (max-width: 640px){.course-grid{grid-template-columns:1fr;}}
  .section-head{display:flex;align-items:center;justify-content:space-between;margin-bottom:16px;gap:14px;flex-wrap:wrap;}
  .section-head h2{font-family:'Space Grotesk',sans-serif;font-size:17px;font-weight:700;}
  .section-head span{font-size:13px;color:var(--sub);}
  .search-box{display:flex;align-items:center;gap:8px;background:var(--paper);border:1px solid var(--line);border-radius:10px;padding:9px 14px;min-width:220px;}
  .search-box svg{width:15px;height:15px;color:var(--sub);flex-shrink:0;}
  .search-box input{border:none;outline:none;background:transparent;font-family:'Inter',sans-serif;font-size:13.5px;width:100%;color:var(--ink);}
  .table-card{background:var(--paper);border:1px solid var(--line);border-radius:14px;overflow:hidden;margin-bottom:34px;}
  table{width:100%;border-collapse:collapse;}
  thead th{text-align:left;font-size:11.5px;font-weight:700;text-transform:uppercase;letter-spacing:.04em;color:var(--sub);background:var(--bg);padding:13px 20px;border-bottom:1px solid var(--line);}
  tbody td{padding:14px 20px;font-size:13.5px;border-bottom:1px solid var(--line);vertical-align:middle;}
  tbody tr:last-child td{border-bottom:none;}
  tbody tr:hover{background:var(--bg);}
  .user-cell{display:flex;align-items:center;gap:10px;}
  .user-avatar{width:32px;height:32px;border-radius:50%;background:var(--teal-deep);color:#fff;display:flex;align-items:center;justify-content:center;font-family:'Space Grotesk',sans-serif;font-weight:700;font-size:12.5px;flex-shrink:0;}
  .user-name{font-weight:600;}
  .user-email{font-size:12px;color:var(--sub);}
  .role-select{border:1px solid var(--line);border-radius:8px;padding:6px 10px;font-family:'Inter',sans-serif;font-size:12.5px;font-weight:600;background:var(--paper);color:var(--ink);cursor:pointer;}
  .badge{font-size:11px;font-weight:700;text-transform:uppercase;letter-spacing:.03em;padding:3px 9px;border-radius:20px;white-space:nowrap;display:inline-block;}
  .badge.role-admin{background:#F1EBFC;color:#6D28D9;}
  .badge.role-instructor{background:#E6F6F4;color:#0f766e;}
  .row-actions{display:flex;gap:6px;justify-content:flex-end;}
  .icon-btn{border:none;background:transparent;color:var(--sub);cursor:pointer;padding:7px;border-radius:8px;transition:background .15s ease, color .15s ease;}
  .icon-btn:hover{background:#FDEDEF;color:#B3261E;}
  .icon-btn svg{width:16px;height:16px;display:block;}
  .empty-row td{text-align:center;color:var(--sub);padding:40px 20px;}
  footer.page-footer{padding:20px 32px 32px;font-size:12.5px;color:var(--sub);display:flex;justify-content:space-between;}

  .modal-overlay{position:fixed;inset:0;background:rgba(4,47,43,.45);display:none;align-items:center;justify-content:center;z-index:200;padding:20px;}
  .modal-overlay.open{display:flex;}
  .modal{background:var(--paper);border-radius:16px;width:100%;max-width:440px;padding:26px;max-height:90vh;overflow-y:auto;}
  .modal h3{font-family:'Space Grotesk',sans-serif;font-size:18px;margin-bottom:4px;}
  .modal p.sub{color:var(--sub);font-size:13px;margin-bottom:20px;}
  .field{margin-bottom:16px;}
  .field label{display:block;font-size:12.5px;font-weight:600;color:var(--sub);margin-bottom:6px;}
  .field input, .field select{width:100%;border:1px solid var(--line);border-radius:9px;padding:10px 12px;font-family:'Inter',sans-serif;font-size:13.5px;color:var(--ink);background:var(--bg);}
  .form-error{background:#FDEDEF;border:1px solid #F6C7CE;color:#B3261E;padding:10px 12px;border-radius:9px;font-size:12.5px;margin-bottom:14px;display:none;}
  .modal-actions{display:flex;justify-content:flex-end;gap:10px;margin-top:6px;}
  .btn-ghost{border:1px solid var(--line);background:var(--paper);color:var(--ink);border-radius:10px;padding:11px 16px;font-weight:600;font-size:13.5px;cursor:pointer;}
  .btn-ghost:hover{background:var(--bg);}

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
    <a href="admin-dashboard.php" class="nav-item active">
      <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="3" width="7" height="9" rx="1.5"></rect><rect x="14" y="3" width="7" height="5" rx="1.5"></rect><rect x="14" y="12" width="7" height="9" rx="1.5"></rect><rect x="3" y="16" width="7" height="5" rx="1.5"></rect></svg>
      <span class="nav-label">Dashboard</span>
    </a>
    <div class="nav-group-label">People</div>
    <a href="manage-instructors.php" class="nav-item">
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
        <div class="page-title">Admin Dashboard</div>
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
    <div class="content-head">
      <div>
        <h1>Overview</h1>
        <p>Instructors, students, and activity across the whole portal.</p>
      </div>
      <button class="btn-primary" id="openModalBtn" type="button">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><line x1="12" y1="5" x2="12" y2="19"></line><line x1="5" y1="12" x2="19" y2="12"></line></svg>
        New Instructor
      </button>
    </div>

    <?php if ($dbError): ?>
      <div class="db-error">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"></circle><line x1="12" y1="8" x2="12" y2="12"></line><line x1="12" y1="16" x2="12.01" y2="16"></line></svg>
        <span><?php echo htmlspecialchars($dbError); ?></span>
      </div>
    <?php endif; ?>

    <div class="stat-grid">
      <div class="stat-card">
        <div class="stat-icon" style="background:#E6F6F4;color:#0f766e;">
          <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M20 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2"></path><circle cx="12" cy="7" r="4"></circle></svg>
        </div>
        <div class="stat-label">Instructors</div>
        <div class="stat-value"><?php echo number_format($totalInstructors); ?></div>
        <div class="stat-foot">Active teaching accounts</div>
      </div>
      <div class="stat-card">
        <div class="stat-icon" style="background:#F1EBFC;color:#6D28D9;">
          <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="11" width="18" height="10" rx="2"></rect><path d="M7 11V7a5 5 0 0 1 10 0v4"></path></svg>
        </div>
        <div class="stat-label">Admins</div>
        <div class="stat-value"><?php echo number_format($totalAdmins); ?></div>
        <div class="stat-foot">Portal administrators</div>
      </div>
      <div class="stat-card">
        <div class="stat-icon" style="background:#E6F6F1;color:#0F8B6C;">
          <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M22 10 12 5 2 10l10 5 10-5Z"></path><path d="M6 12v5c0 1.5 2.7 3 6 3s6-1.5 6-3v-5"></path></svg>
        </div>
        <div class="stat-label">Students</div>
        <div class="stat-value"><?php echo number_format($totalStudents); ?></div>
        <div class="stat-foot"><?php echo number_format($activeStudents); ?> currently active</div>
      </div>
      <div class="stat-card">
        <div class="stat-icon" style="background:#FBF1E3;color:#B45309;">
          <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"></path><path d="M14 2v6h6"></path><path d="M9 13h6"></path><path d="M9 17h6"></path></svg>
        </div>
        <div class="stat-label">Activities Posted</div>
        <div class="stat-value"><?php echo number_format($totalActivities); ?></div>
        <div class="stat-foot">Quizzes, exams &amp; announcements</div>
      </div>
      <div class="stat-card">
        <div class="stat-icon" style="background:#FBEAE9;color:#B3261E;">
          <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="4" width="18" height="18" rx="2"></rect><line x1="16" y1="2" x2="16" y2="6"></line><line x1="8" y1="2" x2="8" y2="6"></line><line x1="3" y1="10" x2="21" y2="10"></line></svg>
        </div>
        <div class="stat-label">Departments</div>
        <div class="stat-value"><?php echo count($courses); ?></div>
        <div class="stat-foot">Programs tracked</div>
      </div>
    </div>

    <div class="section-head">
      <h2>Students by department</h2>
      <span>Active enrollment only</span>
    </div>
    <div class="course-grid">
      <?php foreach ($courses as $c): $meta = $courseMeta[$c]; ?>
      <div class="stat-card">
        <div class="stat-icon" style="background:<?php echo $meta['tint']; ?>;color:<?php echo $meta['color']; ?>;">
          <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M22 10 12 5 2 10l10 5 10-5Z"></path><path d="M6 12v5c0 1.5 2.7 3 6 3s6-1.5 6-3v-5"></path></svg>
        </div>
        <div class="stat-label"><?php echo $c; ?></div>
        <div class="stat-value"><?php echo number_format($courseCounts[$c]); ?></div>
        <div class="stat-foot"><?php echo $meta['label']; ?></div>
      </div>
      <?php endforeach; ?>
    </div>

    <div class="section-head">
      <h2>Instructor &amp; admin accounts</h2>
      <div class="search-box">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="11" cy="11" r="8"></circle><line x1="21" y1="21" x2="16.65" y2="16.65"></line></svg>
        <input type="text" id="userSearch" placeholder="Search by name or email...">
      </div>
    </div>

    <div class="table-card">
      <table>
        <thead>
          <tr>
            <th>Account</th>
            <th>Role</th>
            <th>Joined</th>
            <th style="text-align:right;">Actions</th>
          </tr>
        </thead>
        <tbody id="accountsBody">
          <?php if (!$dbError && empty($accounts)): ?>
            <tr class="empty-row" id="emptyAccountsRow"><td colspan="4">No accounts yet. Click "New Instructor" to add one.</td></tr>
          <?php endif; ?>
          <?php foreach ($accounts as $acc):
              $initial = strtoupper(substr($acc['username'] ?: $acc['email'], 0, 1));
              $joined = date('M j, Y', strtotime($acc['created_at']));
          ?>
          <tr data-id="<?php echo (int)$acc['id']; ?>" data-search="<?php echo htmlspecialchars(strtolower($acc['username'] . ' ' . $acc['email'])); ?>">
            <td>
              <div class="user-cell">
                <div class="user-avatar"><?php echo $initial; ?></div>
                <div>
                  <div class="user-name"><?php echo htmlspecialchars($acc['username']); ?></div>
                  <div class="user-email"><?php echo htmlspecialchars($acc['email']); ?></div>
                </div>
              </div>
            </td>
            <td>
              <select class="role-select" data-id="<?php echo (int)$acc['id']; ?>">
                <option value="instructor" <?php echo $acc['role'] === 'instructor' ? 'selected' : ''; ?>>Instructor</option>
                <option value="admin" <?php echo $acc['role'] === 'admin' ? 'selected' : ''; ?>>Admin</option>
              </select>
            </td>
            <td><?php echo $joined; ?></td>
            <td>
              <div class="row-actions">
                <button class="icon-btn del-account-btn" type="button" title="Delete account" data-id="<?php echo (int)$acc['id']; ?>">
                  <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="3 6 5 6 21 6"></polyline><path d="M19 6l-1 14a2 2 0 0 1-2 2H8a2 2 0 0 1-2-2L5 6"></path><path d="M10 11v6"></path><path d="M14 11v6"></path><path d="M9 6V4a1 1 0 0 1 1-1h4a1 1 0 0 1 1 1v2"></path></svg>
                </button>
              </div>
            </td>
          </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  </div>

  <footer class="page-footer">
    <span>&copy; 2026 Edu-PH</span>
    <span>Admin Portal v1.0</span>
  </footer>
</div>

<!-- New Instructor Modal -->
<div class="modal-overlay" id="modalOverlay">
  <div class="modal">
    <h3>New Account</h3>
    <p class="sub">Create a portal account for an instructor or admin.</p>
    <div class="form-error" id="formError"></div>
    <form id="userForm">
      <div class="field">
        <label for="f-username">Username</label>
        <input type="text" id="f-username" maxlength="100" placeholder="e.g. jdelacruz" required>
      </div>
      <div class="field">
        <label for="f-email">Email</label>
        <input type="email" id="f-email" maxlength="150" placeholder="name@edu-ph.edu.ph" required>
      </div>
      <div class="field">
        <label for="f-password">Temporary password</label>
        <input type="text" id="f-password" placeholder="At least 6 characters" required>
      </div>
      <div class="field">
        <label for="f-role">Role</label>
        <select id="f-role">
          <option value="instructor">Instructor</option>
          <option value="admin">Admin</option>
        </select>
      </div>
      <div class="modal-actions">
        <button type="button" class="btn-ghost" id="cancelModalBtn">Cancel</button>
        <button type="submit" class="btn-primary" id="submitBtn">Create Account</button>
      </div>
    </form>
  </div>
</div>

<script>
  /* ---------------- sidebar toggle ---------------- */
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

  /* ---------------- live clock ---------------- */
  const clockDate = document.getElementById('clockDate');
  const clockTime = document.getElementById('clockTime');
  function renderClock(){
    const now = new Date();
    const dateStr = now.toLocaleDateString('en-PH', { timeZone: 'Asia/Manila', weekday: 'long', year: 'numeric', month: 'long', day: 'numeric' });
    const timeStr = now.toLocaleTimeString('en-PH', { timeZone: 'Asia/Manila', hour: '2-digit', minute: '2-digit', second: '2-digit', hour12: true });
    clockDate.textContent = dateStr + ' · PH Time';
    const parts = timeStr.split(':');
    const hm = parts.slice(0, 2).join(':');
    clockTime.innerHTML = hm + ':<span class="tick">' + parts[2] + '</span>';
  }
  renderClock();
  setInterval(renderClock, 1000);

  /* ---------------- search ---------------- */
  const userSearch = document.getElementById('userSearch');
  const accountsBody = document.getElementById('accountsBody');
  userSearch.addEventListener('input', () => {
    const q = userSearch.value.trim().toLowerCase();
    accountsBody.querySelectorAll('tr[data-search]').forEach(row => {
      row.style.display = row.dataset.search.includes(q) ? '' : 'none';
    });
  });

  /* ---------------- modal ---------------- */
  const modalOverlay = document.getElementById('modalOverlay');
  const openModalBtn = document.getElementById('openModalBtn');
  const cancelModalBtn = document.getElementById('cancelModalBtn');
  const userForm = document.getElementById('userForm');
  const formError = document.getElementById('formError');
  const submitBtn = document.getElementById('submitBtn');

  function openModal(){
    modalOverlay.classList.add('open');
    formError.style.display = 'none';
    userForm.reset();
  }
  function closeModal(){ modalOverlay.classList.remove('open'); }
  openModalBtn.addEventListener('click', openModal);
  cancelModalBtn.addEventListener('click', closeModal);
  modalOverlay.addEventListener('click', (e) => { if (e.target === modalOverlay) closeModal(); });

  function escapeHtml(str){
    const div = document.createElement('div');
    div.textContent = str == null ? '' : str;
    return div.innerHTML;
  }

  function buildAccountRow(id, username, email, role, joinedLabel){
    const tr = document.createElement('tr');
    tr.dataset.id = id;
    tr.dataset.search = (username + ' ' + email).toLowerCase();
    const initial = (username || email).charAt(0).toUpperCase();
    tr.innerHTML = `
      <td>
        <div class="user-cell">
          <div class="user-avatar">${escapeHtml(initial)}</div>
          <div>
            <div class="user-name">${escapeHtml(username)}</div>
            <div class="user-email">${escapeHtml(email)}</div>
          </div>
        </div>
      </td>
      <td>
        <select class="role-select" data-id="${id}">
          <option value="instructor" ${role === 'instructor' ? 'selected' : ''}>Instructor</option>
          <option value="admin" ${role === 'admin' ? 'selected' : ''}>Admin</option>
        </select>
      </td>
      <td>${escapeHtml(joinedLabel)}</td>
      <td>
        <div class="row-actions">
          <button class="icon-btn del-account-btn" type="button" title="Delete account" data-id="${id}">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="3 6 5 6 21 6"></polyline><path d="M19 6l-1 14a2 2 0 0 1-2 2H8a2 2 0 0 1-2-2L5 6"></path><path d="M10 11v6"></path><path d="M14 11v6"></path><path d="M9 6V4a1 1 0 0 1 1-1h4a1 1 0 0 1 1 1v2"></path></svg>
          </button>
        </div>
      </td>
    `;
    return tr;
  }

  userForm.addEventListener('submit', async (e) => {
    e.preventDefault();
    formError.style.display = 'none';

    const username = document.getElementById('f-username').value.trim();
    const email = document.getElementById('f-email').value.trim();
    const password = document.getElementById('f-password').value;
    const role = document.getElementById('f-role').value;

    if (!username || !email || password.length < 6) {
      formError.textContent = 'Please fill in all fields (password at least 6 characters).';
      formError.style.display = 'block';
      return;
    }

    submitBtn.disabled = true;
    submitBtn.textContent = 'Creating...';

    try {
      const res = await fetch(window.location.href, {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ action: 'create_instructor', username, email, password, role })
      });
      const data = await res.json();

      if (!data.ok) {
        formError.textContent = (data.errors && data.errors[0]) || 'Something went wrong.';
        formError.style.display = 'block';
        return;
      }

      const emptyRow = document.getElementById('emptyAccountsRow');
      if (emptyRow) emptyRow.remove();

      const joinedLabel = new Date().toLocaleDateString('en-US', { month: 'short', day: 'numeric', year: 'numeric' });
      accountsBody.appendChild(buildAccountRow(data.id, data.username, data.email, data.role, joinedLabel));

      closeModal();
    } catch (err) {
      formError.textContent = 'Network error. Please try again.';
      formError.style.display = 'block';
    } finally {
      submitBtn.disabled = false;
      submitBtn.textContent = 'Create Account';
    }
  });

  /* ---------------- role change ---------------- */
  accountsBody.addEventListener('change', async (e) => {
    const select = e.target.closest('.role-select');
    if (!select) return;
    const id = select.dataset.id;
    const previousValue = select.dataset.prev || (select.value === 'admin' ? 'instructor' : 'admin');
    select.disabled = true;
    try {
      const res = await fetch(window.location.href, {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ action: 'update_role', id, role: select.value })
      });
      const data = await res.json();
      if (!data.ok) {
        alert((data.errors && data.errors[0]) || 'Could not update role.');
        select.value = previousValue;
      } else {
        select.dataset.prev = select.value;
      }
    } catch (err) {
      alert('Network error. Please try again.');
      select.value = previousValue;
    } finally {
      select.disabled = false;
    }
  });

  /* ---------------- delete account ---------------- */
  accountsBody.addEventListener('click', async (e) => {
    const btn = e.target.closest('.del-account-btn');
    if (!btn) return;
    const id = btn.dataset.id;
    if (!confirm('Delete this account? This cannot be undone.')) return;
    btn.disabled = true;
    try {
      const res = await fetch(window.location.href, {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ action: 'delete_instructor', id })
      });
      const data = await res.json();
      if (data.ok) {
        const row = btn.closest('tr');
        row.remove();
        if (!accountsBody.querySelector('tr[data-id]')) {
          const tr = document.createElement('tr');
          tr.className = 'empty-row';
          tr.id = 'emptyAccountsRow';
          tr.innerHTML = '<td colspan="4">No accounts yet. Click "New Instructor" to add one.</td>';
          accountsBody.appendChild(tr);
        }
      } else {
        alert((data.errors && data.errors[0]) || 'Could not delete this account.');
        btn.disabled = false;
      }
    } catch (err) {
      alert('Network error. Please try again.');
      btn.disabled = false;
    }
  });
</script>
</body>
</html>