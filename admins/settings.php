<?php
session_start();
require_once __DIR__ . '/../db.php';
if (empty($_SESSION['id']) || (($_SESSION['role'] ?? 'instructor') !== 'admin')) {
    header('Location: ../auth/login.php');
    exit;
}

date_default_timezone_set('Asia/Manila');

$adminId = (int)$_SESSION['id'];

$COURSES = ['BSIT', 'BEED', 'BSCRIM', 'BSA', 'BSBA'];

$UPLOAD_DIR_FS  = __DIR__ . '/../uploads/avatars';
$UPLOAD_DIR_WEB = '../uploads/avatars';

function settingsFetchUser($conn, $id) {
    $stmt = mysqli_prepare($conn, "SELECT id, firstname, middlename, lastname, address, department, username, email, photo, role, created_at FROM users WHERE id = ? LIMIT 1");
    mysqli_stmt_bind_param($stmt, 'i', $id);
    mysqli_stmt_execute($stmt);
    $res = mysqli_stmt_get_result($stmt);
    $row = mysqli_fetch_assoc($res);
    mysqli_stmt_close($stmt);
    return $row ?: null;
}

function settingsDisplayName($row) {
    $parts = array_filter([
        trim((string)($row['firstname'] ?? '')),
        trim((string)($row['middlename'] ?? '')) !== '' ? strtoupper(substr(trim($row['middlename']), 0, 1)) . '.' : '',
        trim((string)($row['lastname'] ?? '')),
    ]);
    $full = trim(implode(' ', $parts));
    return $full !== '' ? $full : $row['username'];
}

$admin = settingsFetchUser($conn, $adminId);
if (!$admin) { header('Location: ../auth/login.php'); exit; }

// ---- AJAX handlers ----
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['ajax'])) {
    header('Content-Type: application/json');
    $action = $_POST['ajax'];

    if ($action === 'update_info') {
        $firstname  = trim($_POST['firstname'] ?? '');
        $middlename = trim($_POST['middlename'] ?? '');
        $lastname   = trim($_POST['lastname'] ?? '');
        $address    = trim($_POST['address'] ?? '');
        $department = trim($_POST['department'] ?? '');
        $username   = trim($_POST['username'] ?? '');
        $email      = trim($_POST['email'] ?? '');

        $errors = [];
        if ($firstname === '' || $lastname === '') $errors[] = 'First and last name are required.';
        if ($username === '' || mb_strlen($username) > 55) $errors[] = 'Username is required (max 55 characters).';
        if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) $errors[] = 'A valid email is required.';
        if ($department !== '' && !in_array($department, $GLOBALS['COURSES'], true)) $errors[] = 'Invalid department.';

        if (!$errors) {
            $dup = mysqli_prepare($conn, "SELECT id FROM users WHERE (username = ? OR email = ?) AND id <> ? LIMIT 1");
            mysqli_stmt_bind_param($dup, 'ssi', $username, $email, $adminId);
            mysqli_stmt_execute($dup);
            mysqli_stmt_store_result($dup);
            if (mysqli_stmt_num_rows($dup) > 0) $errors[] = 'Another account already uses that username or email.';
            mysqli_stmt_close($dup);
        }

        if ($errors) { echo json_encode(['ok' => false, 'errors' => $errors]); exit; }

        $stmt = mysqli_prepare($conn, "UPDATE users SET firstname=?, middlename=?, lastname=?, address=?, department=?, username=?, email=? WHERE id=?");
        mysqli_stmt_bind_param($stmt, 'sssssssi', $firstname, $middlename, $lastname, $address, $department, $username, $email, $adminId);
        $ok = mysqli_stmt_execute($stmt);
        mysqli_stmt_close($stmt);

        if (!$ok) { echo json_encode(['ok' => false, 'errors' => ['Could not update your information.']]); exit; }

        $_SESSION['admin_name'] = trim($firstname . ' ' . ($middlename !== '' ? strtoupper(substr($middlename, 0, 1)) . '. ' : '') . $lastname);
        $_SESSION['name'] = $_SESSION['admin_name'];

        echo json_encode([
            'ok' => true,
            'name' => $_SESSION['admin_name'],
            'username' => $username,
            'email' => $email,
            'department' => $department,
        ]);
        exit;
    }

    if ($action === 'update_password') {
        $current  = (string)($_POST['current_password'] ?? '');
        $new      = (string)($_POST['new_password'] ?? '');
        $confirm  = (string)($_POST['confirm_password'] ?? '');

        $errors = [];
        if ($current === '') $errors[] = 'Enter your current password.';
        if (strlen($new) < 6 || strlen($new) > 55) $errors[] = 'New password must be 6-55 characters.';
        if ($new !== $confirm) $errors[] = 'New password and confirmation do not match.';

        if (!$errors) {
            $stmt = mysqli_prepare($conn, "SELECT password FROM users WHERE id = ? LIMIT 1");
            mysqli_stmt_bind_param($stmt, 'i', $adminId);
            mysqli_stmt_execute($stmt);
            $res = mysqli_stmt_get_result($stmt);
            $row = mysqli_fetch_assoc($res);
            mysqli_stmt_close($stmt);

            $storedHash = $row['password'] ?? '';
            $matches = password_verify($current, $storedHash) || hash_equals((string)$storedHash, $current);
            if (!$matches) $errors[] = 'Current password is incorrect.';
        }

        if ($errors) { echo json_encode(['ok' => false, 'errors' => $errors]); exit; }

        $hashed = password_hash($new, PASSWORD_DEFAULT);
        $stmt = mysqli_prepare($conn, "UPDATE users SET password = ? WHERE id = ?");
        mysqli_stmt_bind_param($stmt, 'si', $hashed, $adminId);
        $ok = mysqli_stmt_execute($stmt);
        mysqli_stmt_close($stmt);

        echo json_encode($ok ? ['ok' => true] : ['ok' => false, 'errors' => ['Could not update your password.']]);
        exit;
    }

    if ($action === 'upload_photo') {
        if (empty($_FILES['photo']) || $_FILES['photo']['error'] !== UPLOAD_ERR_OK) {
            echo json_encode(['ok' => false, 'errors' => ['No photo received.']]);
            exit;
        }
        $file = $_FILES['photo'];
        $allowed = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];
        $mime = mime_content_type($file['tmp_name']);
        if (!isset($allowed[$mime])) {
            echo json_encode(['ok' => false, 'errors' => ['Only JPG, PNG, or WEBP images are allowed.']]);
            exit;
        }
        if ($file['size'] > 3 * 1024 * 1024) {
            echo json_encode(['ok' => false, 'errors' => ['Image must be under 3MB.']]);
            exit;
        }
        if (!is_dir($UPLOAD_DIR_FS)) mkdir($UPLOAD_DIR_FS, 0755, true);

        $filename = 'avatar_' . $adminId . '_' . time() . '.' . $allowed[$mime];
        $destFs = $UPLOAD_DIR_FS . '/' . $filename;
        if (!move_uploaded_file($file['tmp_name'], $destFs)) {
            echo json_encode(['ok' => false, 'errors' => ['Could not save the uploaded photo.']]);
            exit;
        }

        $webPath = $UPLOAD_DIR_WEB . '/' . $filename;
        $stmt = mysqli_prepare($conn, "UPDATE users SET photo = ? WHERE id = ?");
        mysqli_stmt_bind_param($stmt, 'si', $webPath, $adminId);
        $ok = mysqli_stmt_execute($stmt);
        mysqli_stmt_close($stmt);

        echo json_encode($ok ? ['ok' => true, 'photo' => $webPath] : ['ok' => false, 'errors' => ['Could not save the uploaded photo.']]);
        exit;
    }

    echo json_encode(['ok' => false, 'errors' => ['Unknown action.']]);
    exit;
}

$adminName = settingsDisplayName($admin);
$initial = strtoupper(substr($adminName, 0, 1));
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Settings — Edu-PH Admin</title>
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
  .avatar{width:36px;height:36px;border-radius:50%;background:var(--teal);display:flex;align-items:center;justify-content:center;font-family:'Space Grotesk',sans-serif;font-weight:700;font-size:14px;flex-shrink:0;overflow:hidden;}
  .avatar img{width:100%;height:100%;object-fit:cover;}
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

  .content{padding:32px;max-width:880px;}
  .content-head{margin-bottom:26px;}
  .content-head h1{font-family:'Space Grotesk',sans-serif;font-size:24px;font-weight:700;margin-bottom:6px;}
  .content-head p{color:var(--sub);font-size:14.5px;}

  /* Profile card */
  .profile-card{background:var(--paper);border:1px solid var(--line);border-radius:14px;padding:22px 24px;display:flex;align-items:center;gap:20px;margin-bottom:22px;flex-wrap:wrap;}
  .profile-avatar-wrap{position:relative;flex-shrink:0;}
  .profile-avatar{width:76px;height:76px;border-radius:50%;background:var(--teal-deep);color:#fff;display:flex;align-items:center;justify-content:center;font-family:'Space Grotesk',sans-serif;font-weight:700;font-size:26px;overflow:hidden;}
  .profile-avatar img{width:100%;height:100%;object-fit:cover;}
  .avatar-edit-btn{position:absolute;bottom:-2px;right:-2px;width:28px;height:28px;border-radius:50%;background:var(--teal);border:2px solid var(--paper);display:flex;align-items:center;justify-content:center;cursor:pointer;transition:background .15s ease;}
  .avatar-edit-btn:hover{background:var(--teal-dark);}
  .avatar-edit-btn svg{width:13px;height:13px;color:#fff;}
  .profile-info{flex:1;min-width:180px;}
  .profile-username{font-family:'Space Grotesk',sans-serif;font-weight:700;font-size:19px;}
  .profile-email{font-size:13.5px;color:var(--sub);margin-top:3px;}
  .profile-role{display:inline-block;margin-top:8px;font-size:11px;font-weight:700;text-transform:uppercase;letter-spacing:.03em;padding:3px 10px;border-radius:20px;background:var(--ok-tint);color:var(--ok);}

  /* Quick action tabs */
  .quick-actions{display:flex;gap:8px;margin-bottom:22px;border-bottom:1px solid var(--line);}
  .qa-tab{display:flex;align-items:center;gap:9px;background:transparent;border:none;border-bottom:2px solid transparent;color:var(--sub);font-family:'Inter',sans-serif;font-weight:600;font-size:14px;padding:12px 6px;cursor:pointer;margin-right:22px;transition:color .15s ease,border-color .15s ease;}
  .qa-tab svg{width:17px;height:17px;}
  .qa-tab:hover{color:var(--ink);}
  .qa-tab.active{color:var(--teal);border-bottom-color:var(--teal);}

  .settings-panel{display:none;}
  .settings-panel.active{display:block;}
  .panel-card{background:var(--paper);border:1px solid var(--line);border-radius:14px;padding:24px;}
  .panel-card h2{font-family:'Space Grotesk',sans-serif;font-size:16px;font-weight:700;margin-bottom:4px;}
  .panel-card p.hint{font-size:12.5px;color:var(--sub);margin-bottom:20px;}

  .field{margin-bottom:16px;}
  .field-row{display:flex;gap:12px;}
  .field-row .field{flex:1;}
  .field label{display:block;font-size:12.5px;font-weight:600;color:var(--sub);margin-bottom:6px;}
  .field input, .field select{width:100%;border:1px solid var(--line);border-radius:9px;padding:10px 12px;font-family:'Inter',sans-serif;font-size:13.5px;color:var(--ink);background:var(--bg);}
  .field input:focus, .field select:focus{outline:none;border-color:var(--teal);}
  .field .field-note{display:block;font-size:11.5px;color:var(--text-3);margin-top:5px;font-weight:500;}

  .form-error{background:#FDEDEF;border:1px solid #F6C7CE;color:#B3261E;padding:10px 12px;border-radius:9px;font-size:12.5px;margin-bottom:14px;display:none;}
  .form-success{background:var(--ok-tint);border:1px solid #BFE6D6;color:var(--ok);padding:10px 12px;border-radius:9px;font-size:12.5px;margin-bottom:14px;display:none;}

  .panel-actions{display:flex;justify-content:flex-end;gap:10px;margin-top:6px;}
  .btn-primary{display:flex;align-items:center;gap:8px;background:var(--teal);color:#fff;border:none;border-radius:10px;padding:11px 18px;font-family:'Inter',sans-serif;font-weight:600;font-size:14px;cursor:pointer;transition:background .15s ease;white-space:nowrap;}
  .btn-primary:hover{background:var(--teal-dark);}
  .btn-primary:disabled{opacity:.6;cursor:not-allowed;}
  .btn-ghost{border:1px solid var(--line);background:var(--paper);color:var(--ink);border-radius:10px;padding:10px 16px;font-weight:600;font-size:13.5px;cursor:pointer;}
  .btn-ghost:hover{background:var(--bg);}

  footer.page-footer{padding:20px 32px 32px;font-size:12.5px;color:var(--sub);display:flex;justify-content:space-between;max-width:880px;}

  @media (max-width: 860px){
    .sidebar{transform:translateX(-100%);width:var(--sidebar-w);}
    .sidebar.collapsed{transform:translateX(-100%);width:var(--sidebar-w);}
    .sidebar.mobile-open{transform:translateX(0);}
    .main, .main.collapsed{margin-left:0;}
    .topbar{padding:14px 18px;}
    .content{padding:20px;}
    .clock-box{display:none;}
    .field-row{flex-direction:column;}
    .profile-card{padding:20px;}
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
    <a href="settings.php" class="nav-item active">
      <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="3"></circle><path d="M19.4 15a1.65 1.65 0 0 0 .33 1.82l.06.06a2 2 0 1 1-2.83 2.83l-.06-.06a1.65 1.65 0 0 0-1.82-.33 1.65 1.65 0 0 0-1 1.51V21a2 2 0 0 1-4 0v-.09A1.65 1.65 0 0 0 9 19.4a1.65 1.65 0 0 0-1.82.33l-.06.06a2 2 0 1 1-2.83-2.83l.06-.06a1.65 1.65 0 0 0 .33-1.82 1.65 1.65 0 0 0-1.51-1H3a2 2 0 0 1 0-4h.09A1.65 1.65 0 0 0 4.6 9a1.65 1.65 0 0 0-.33-1.82l-.06-.06a2 2 0 1 1 2.83-2.83l.06.06a1.65 1.65 0 0 0 1.82.33H9a1.65 1.65 0 0 0 1-1.51V3a2 2 0 0 1 4 0v.09a1.65 1.65 0 0 0 1 1.51 1.65 1.65 0 0 0 1.82-.33l.06-.06a2 2 0 1 1 2.83 2.83l-.06.06a1.65 1.65 0 0 0-.33 1.82V9a1.65 1.65 0 0 0 1.51 1H21a2 2 0 0 1 0 4h-.09a1.65 1.65 0 0 0-1.51 1z"></path></svg>
      <span class="nav-label">Settings</span>
    </a>
  </nav>

  <div class="sidebar-foot">
    <div class="avatar" id="sidebarAvatar">
      <?php if (!empty($admin['photo'])): ?>
        <img src="<?php echo htmlspecialchars($admin['photo']); ?>" alt="">
      <?php else: ?>
        <?php echo htmlspecialchars($initial); ?>
      <?php endif; ?>
    </div>
    <div class="foot-text">
      <b id="sidebarName"><?php echo htmlspecialchars($adminName); ?></b>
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
        <div class="page-title">Settings</div>
        <div class="page-sub">Manage your admin account</div>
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
      <h1>Account Settings</h1>
      <p>Update your profile information, avatar, and password.</p>
    </div>

    <div class="profile-card">
      <div class="profile-avatar-wrap">
        <div class="profile-avatar" id="profileAvatar">
          <?php if (!empty($admin['photo'])): ?>
            <img src="<?php echo htmlspecialchars($admin['photo']); ?>" alt="">
          <?php else: ?>
            <?php echo htmlspecialchars($initial); ?>
          <?php endif; ?>
        </div>
        <div class="avatar-edit-btn" id="avatarEditBtn" title="Change photo">
          <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><path d="M12 20h9"></path><path d="M16.5 3.5a2.121 2.121 0 0 1 3 3L7 19l-4 1 1-4Z"></path></svg>
        </div>
        <input type="file" id="avatarFileInput" accept="image/png,image/jpeg,image/webp" style="display:none;">
      </div>
      <div class="profile-info">
        <div class="profile-username" id="profileUsername"><?php echo htmlspecialchars($admin['username']); ?></div>
        <div class="profile-email" id="profileEmail"><?php echo htmlspecialchars($admin['email']); ?></div>
        <span class="profile-role"><?php echo htmlspecialchars($admin['role'] ?: 'admin'); ?></span>
      </div>
    </div>

    <div class="quick-actions">
      <button type="button" class="qa-tab active" data-panel="info">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M20 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2"></path><circle cx="12" cy="7" r="4"></circle></svg>
        User Information
      </button>
      <button type="button" class="qa-tab" data-panel="security">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="11" width="18" height="11" rx="2"></rect><path d="M7 11V7a5 5 0 0 1 10 0v4"></path></svg>
        Security
      </button>
    </div>

    <div class="settings-panel active" id="panel-info">
      <div class="panel-card">
        <h2>User Information</h2>
        <p class="hint">This information is stored in the <code>users</code> table for your account.</p>
        <div class="form-error" id="infoFormError"></div>
        <div class="form-success" id="infoFormSuccess">Your information has been updated.</div>
        <form id="infoForm">
          <div class="field-row">
            <div class="field">
              <label for="i-firstname">First name</label>
              <input type="text" id="i-firstname" maxlength="100" value="<?php echo htmlspecialchars($admin['firstname'] ?? ''); ?>" required>
            </div>
            <div class="field">
              <label for="i-lastname">Last name</label>
              <input type="text" id="i-lastname" maxlength="100" value="<?php echo htmlspecialchars($admin['lastname'] ?? ''); ?>" required>
            </div>
          </div>
          <div class="field">
            <label for="i-middlename">Middle name (optional)</label>
            <input type="text" id="i-middlename" maxlength="100" value="<?php echo htmlspecialchars($admin['middlename'] ?? ''); ?>">
          </div>
          <div class="field">
            <label for="i-department">Department</label>
            <select id="i-department">
              <option value="">— Not specified —</option>
              <?php foreach ($COURSES as $c): ?>
                <option value="<?php echo $c; ?>" <?php echo ($admin['department'] ?? '') === $c ? 'selected' : ''; ?>><?php echo $c; ?></option>
              <?php endforeach; ?>
            </select>
          </div>
          <div class="field-row">
            <div class="field">
              <label for="i-username">Username</label>
              <input type="text" id="i-username" maxlength="55" value="<?php echo htmlspecialchars($admin['username']); ?>" required>
            </div>
            <div class="field">
              <label for="i-email">Email</label>
              <input type="email" id="i-email" maxlength="255" value="<?php echo htmlspecialchars($admin['email']); ?>" required>
            </div>
          </div>
          <div class="field">
            <label for="i-address">Address (optional)</label>
            <input type="text" id="i-address" maxlength="255" value="<?php echo htmlspecialchars($admin['address'] ?? ''); ?>">
          </div>
          <div class="panel-actions">
            <button type="submit" class="btn-primary" id="infoSubmitBtn">Save Changes</button>
          </div>
        </form>
      </div>
    </div>

    <div class="settings-panel" id="panel-security">
      <div class="panel-card">
        <h2>Security</h2>
        <p class="hint">Change your account password. You'll need your current password to confirm.</p>
        <div class="form-error" id="secFormError"></div>
        <div class="form-success" id="secFormSuccess">Your password has been updated.</div>
        <form id="securityForm">
          <div class="field">
            <label for="s-current">Current password</label>
            <input type="password" id="s-current" required>
          </div>
          <div class="field-row">
            <div class="field">
              <label for="s-new">New password</label>
              <input type="password" id="s-new" placeholder="6-55 characters" required>
            </div>
            <div class="field">
              <label for="s-confirm">Confirm new password</label>
              <input type="password" id="s-confirm" required>
            </div>
          </div>
          <div class="panel-actions">
            <button type="submit" class="btn-primary" id="secSubmitBtn">Update Password</button>
          </div>
        </form>
      </div>
    </div>

  </div>

  <footer class="page-footer">
    <span>&copy; 2026 Edu-PH</span>
    <span>Admin Portal v1.0</span>
  </footer>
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

  // ---- Tab switching ----
  const qaTabs = document.querySelectorAll('.qa-tab');
  qaTabs.forEach(tab => {
    tab.addEventListener('click', () => {
      qaTabs.forEach(t => t.classList.remove('active'));
      tab.classList.add('active');
      document.querySelectorAll('.settings-panel').forEach(p => p.classList.remove('active'));
      document.getElementById('panel-' + tab.dataset.panel).classList.add('active');
    });
  });

  // ---- User Information form ----
  const infoForm = document.getElementById('infoForm');
  const infoFormError = document.getElementById('infoFormError');
  const infoFormSuccess = document.getElementById('infoFormSuccess');
  const infoSubmitBtn = document.getElementById('infoSubmitBtn');

  infoForm.addEventListener('submit', async (e) => {
    e.preventDefault();
    infoFormError.style.display = 'none';
    infoFormSuccess.style.display = 'none';

    const firstname  = document.getElementById('i-firstname').value.trim();
    const middlename = document.getElementById('i-middlename').value.trim();
    const lastname   = document.getElementById('i-lastname').value.trim();
    const department = document.getElementById('i-department').value;
    const username    = document.getElementById('i-username').value.trim();
    const email       = document.getElementById('i-email').value.trim();
    const address     = document.getElementById('i-address').value.trim();

    if (!firstname || !lastname || !username || !email) {
      infoFormError.textContent = 'Please fill in the required fields.';
      infoFormError.style.display = 'block';
      return;
    }

    infoSubmitBtn.disabled = true;
    infoSubmitBtn.textContent = 'Saving...';

    try {
      const body = new URLSearchParams({ ajax: 'update_info', firstname, middlename, lastname, department, username, email, address });
      const res = await fetch('settings.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
        body: body.toString()
      });
      if (!res.ok) throw new Error('Request failed');
      const data = await res.json();

      if (!data.ok) {
        infoFormError.textContent = (data.errors && data.errors[0]) || 'Something went wrong.';
        infoFormError.style.display = 'block';
        return;
      }

      document.getElementById('profileUsername').textContent = data.username;
      document.getElementById('profileEmail').textContent = data.email;
      document.getElementById('sidebarName').textContent = data.name;
      infoFormSuccess.style.display = 'block';
    } catch (err) {
      infoFormError.textContent = 'Network error. Please try again.';
      infoFormError.style.display = 'block';
    } finally {
      infoSubmitBtn.disabled = false;
      infoSubmitBtn.textContent = 'Save Changes';
    }
  });

  // ---- Security form ----
  const securityForm = document.getElementById('securityForm');
  const secFormError = document.getElementById('secFormError');
  const secFormSuccess = document.getElementById('secFormSuccess');
  const secSubmitBtn = document.getElementById('secSubmitBtn');

  securityForm.addEventListener('submit', async (e) => {
    e.preventDefault();
    secFormError.style.display = 'none';
    secFormSuccess.style.display = 'none';

    const current_password = document.getElementById('s-current').value;
    const new_password = document.getElementById('s-new').value;
    const confirm_password = document.getElementById('s-confirm').value;

    if (new_password.length < 6) {
      secFormError.textContent = 'New password must be at least 6 characters.';
      secFormError.style.display = 'block';
      return;
    }
    if (new_password !== confirm_password) {
      secFormError.textContent = 'New password and confirmation do not match.';
      secFormError.style.display = 'block';
      return;
    }

    secSubmitBtn.disabled = true;
    secSubmitBtn.textContent = 'Updating...';

    try {
      const body = new URLSearchParams({ ajax: 'update_password', current_password, new_password, confirm_password });
      const res = await fetch('settings.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
        body: body.toString()
      });
      if (!res.ok) throw new Error('Request failed');
      const data = await res.json();

      if (!data.ok) {
        secFormError.textContent = (data.errors && data.errors[0]) || 'Something went wrong.';
        secFormError.style.display = 'block';
        return;
      }

      secFormSuccess.style.display = 'block';
      securityForm.reset();
    } catch (err) {
      secFormError.textContent = 'Network error. Please try again.';
      secFormError.style.display = 'block';
    } finally {
      secSubmitBtn.disabled = false;
      secSubmitBtn.textContent = 'Update Password';
    }
  });

  // ---- Avatar upload ----
  const avatarEditBtn = document.getElementById('avatarEditBtn');
  const avatarFileInput = document.getElementById('avatarFileInput');
  const profileAvatar = document.getElementById('profileAvatar');
  const sidebarAvatar = document.getElementById('sidebarAvatar');

  avatarEditBtn.addEventListener('click', () => avatarFileInput.click());

  avatarFileInput.addEventListener('change', async () => {
    const file = avatarFileInput.files[0];
    if (!file) return;

    const formData = new FormData();
    formData.append('ajax', 'upload_photo');
    formData.append('photo', file);

    avatarEditBtn.style.pointerEvents = 'none';

    try {
      const res = await fetch('settings.php', { method: 'POST', body: formData });
      if (!res.ok) throw new Error('Request failed');
      const data = await res.json();

      if (!data.ok) {
        alert((data.errors && data.errors[0]) || 'Could not upload photo.');
        return;
      }

      const imgHtml = '<img src="' + data.photo + '?t=' + Date.now() + '" alt="">';
      profileAvatar.innerHTML = imgHtml;
      sidebarAvatar.innerHTML = imgHtml;
    } catch (err) {
      alert('Network error. Please try again.');
    } finally {
      avatarEditBtn.style.pointerEvents = 'auto';
      avatarFileInput.value = '';
    }
  });
</script>
</body>
</html>