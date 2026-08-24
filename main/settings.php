<?php
/* =========================================================================
   profile.php — Instructor Profile (Edu-PH)
   Place this file in the SAME folder as dashboard.php (e.g. /main/).
   Requires: db.php one level up  (../db.php)  — same convention as dashboard.php
   Expects a `users` table with: id, email, password, photo, firstname,
   middlename, lastname, address, department.
   Run schema-update.sql (photo) and schema-update-instructor-info.sql
   (firstname/middlename/lastname/address/department) before using this page.
   ========================================================================= */

session_start();
error_reporting(E_ALL & ~E_DEPRECATED & ~E_NOTICE & ~E_WARNING);
require_once __DIR__ . '/../db.php';

if (empty($_SESSION['instructor_id'])) {
    header('Location: ../auth/login.php');
    exit;
}

$instructorId = (int) $_SESSION['instructor_id'];
$instructor = [
    'firstname'  => '',
    'middlename' => '',
    'lastname'   => '',
    'address'    => '',
    'department' => '',
    'email'      => '',
    'photo'      => null,
];
$dbError = null;
$missingColumns = [];

// columns we want to use IF they exist — lets the page keep working even
// if some of these haven't been migrated in yet
$optionalColumns = ['firstname', 'middlename', 'lastname', 'address', 'department', 'photo'];
$existingColumns = [];

try {
    $tableCheck = mysqli_query($conn, "SHOW TABLES LIKE 'users'");
    if (!$tableCheck || mysqli_num_rows($tableCheck) === 0) {
        $dbError = 'The "users" table was not found in the database.';
    } else {
        $colRes = mysqli_query($conn, "SHOW COLUMNS FROM users");
        if ($colRes) {
            while ($col = mysqli_fetch_assoc($colRes)) {
                $existingColumns[] = $col['Field'];
            }
        }

        $selectFields = ['email'];
        foreach ($optionalColumns as $col) {
            if (in_array($col, $existingColumns, true)) {
                $selectFields[] = $col;
            } else {
                $missingColumns[] = $col;
            }
        }

        $sql = "SELECT " . implode(', ', $selectFields) . " FROM users WHERE id = ? LIMIT 1";
        $stmt = mysqli_prepare($conn, $sql);
        if ($stmt === false) {
            $dbError = 'Could not prepare profile query: ' . mysqli_error($conn);
        } else {
            mysqli_stmt_bind_param($stmt, 'i', $instructorId);
            mysqli_stmt_execute($stmt);
            $res = mysqli_stmt_get_result($stmt);
            if ($row = mysqli_fetch_assoc($res)) {
                foreach ($selectFields as $field) {
                    $instructor[$field] = $row[$field] ?? '';
                }
                if (!in_array('photo', $selectFields, true)) {
                    $instructor['photo'] = null;
                }
            }
        }
    }
} catch (\Throwable $e) {
    $dbError = 'Could not load profile: ' . $e->getMessage();
}

$hasPhotoColumn = !in_array('photo', $missingColumns, true) && !$dbError;

if ($missingColumns && !$dbError) {
    $dbError = 'Some profile fields are not yet in the database (' . implode(', ', $missingColumns) . '). Run schema-update-instructor-info.sql, then reload this page.';
}

// display name: prefer firstname/lastname from the DB, fall back to login session
$displayName = trim($instructor['firstname'] . ' ' . $instructor['lastname']);
if ($displayName === '') {
    $displayName = $_SESSION['instructor_name'] ?? 'Instructor';
}

$photoUrl = $instructor['photo'] ? htmlspecialchars($instructor['photo']) : null;
$initial  = strtoupper(substr($displayName, 0, 1)) ?: 'I';
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>My Profile — Edu-PH</title>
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
    --danger:#B3261E;
    --danger-bg:#FDEDEF;
    --danger-line:#F6C7CE;
    --ok:#16A34A;
    --sidebar-w:248px;
    --sidebar-w-collapsed:78px;
  }
  *{box-sizing:border-box;margin:0;padding:0;}
  body{font-family:'Inter',sans-serif;color:var(--ink);background:var(--bg);overflow-x:hidden;}

  /* ---------- sidebar (identical to dashboard.php) ---------- */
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
  .sidebar-foot{padding:18px 20px;border-top:1px solid rgba(255,255,255,.1);display:flex;align-items:center;gap:12px;text-decoration:none;}
  .avatar{width:36px;height:36px;border-radius:50%;background:var(--teal);display:flex;align-items:center;justify-content:center;font-family:'Space Grotesk',sans-serif;font-weight:700;font-size:14px;flex-shrink:0;overflow:hidden;}
  .avatar img{width:100%;height:100%;object-fit:cover;display:block;}
  .foot-text{opacity:1;transition:opacity .18s ease;overflow:hidden;white-space:nowrap;}
  .sidebar.collapsed .foot-text{opacity:0;width:0;}
  .foot-text b{display:block;font-size:13.5px;color:#fff;}
  .foot-text a{font-size:12px;color:rgba(255,255,255,.55);text-decoration:none;background:none;border:none;cursor:pointer;font-family:inherit;padding:0;}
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

  .content{padding:32px;max-width:560px;margin:0 auto;}

  .db-error{display:flex;gap:10px;align-items:flex-start;background:var(--danger-bg);border:1px solid var(--danger-line);color:var(--danger);padding:13px 16px;border-radius:10px;font-size:13.5px;line-height:1.55;margin-bottom:24px;}
  .db-error svg{width:17px;height:17px;flex-shrink:0;margin-top:1px;}

  /* ---------- profile header card ---------- */
  .profile-card{background:var(--paper);border:1px solid var(--line);border-radius:16px;padding:36px 24px 28px;text-align:center;margin-bottom:22px;box-shadow:0 1px 2px rgba(4,47,43,.04);}
  .photo-wrap{position:relative;width:120px;height:120px;margin:0 auto 18px;}
  .photo-circle{width:120px;height:120px;border-radius:50%;overflow:hidden;background:var(--teal);display:flex;align-items:center;justify-content:center;font-family:'Space Grotesk',sans-serif;font-weight:700;font-size:42px;color:#fff;border:3px solid var(--paper);box-shadow:0 0 0 1px var(--line);}
  .photo-circle img{width:100%;height:100%;object-fit:cover;display:block;}
  .photo-edit-btn{position:absolute;bottom:2px;right:2px;width:36px;height:36px;border-radius:50%;background:var(--teal);border:3px solid var(--paper);display:flex;align-items:center;justify-content:center;cursor:pointer;transition:background .15s ease;}
  .photo-edit-btn:hover{background:var(--teal-dark);}
  .photo-edit-btn svg{width:16px;height:16px;color:#fff;}
  .photo-edit-btn input{display:none;}
  .photo-uploading .photo-circle{opacity:.5;}
  .spinner{position:absolute;top:50%;left:50%;width:26px;height:26px;margin:-13px 0 0 -13px;border:3px solid rgba(15,118,110,.2);border-top-color:var(--teal);border-radius:50%;animation:spin .7s linear infinite;display:none;}
  .photo-uploading .spinner{display:block;}
  @keyframes spin{to{transform:rotate(360deg);}}

  .profile-name{font-family:'Space Grotesk',sans-serif;font-size:18px;font-weight:700;color:var(--ink);}
  .profile-email{font-size:13.5px;color:var(--sub);margin-top:3px;}
  .profile-dept{display:inline-flex;align-items:center;gap:6px;margin-top:12px;background:#E6F6F4;color:var(--teal);font-size:12px;font-weight:600;padding:6px 12px;border-radius:99px;}

  /* ---------- action list, one per row ---------- */
  .action-list{display:flex;flex-direction:column;gap:12px;}
  .action-btn{display:flex;align-items:center;gap:14px;width:100%;background:var(--paper);border:1px solid var(--line);border-radius:14px;padding:16px 18px;cursor:pointer;text-align:left;font-family:'Inter',sans-serif;transition:border-color .15s ease, box-shadow .15s ease, transform .1s ease;}
  .action-btn:hover{border-color:var(--accent);box-shadow:0 6px 18px -12px rgba(15,118,110,.35);}
  .action-btn:active{transform:scale(.995);}
  .action-icon{width:40px;height:40px;border-radius:10px;display:flex;align-items:center;justify-content:center;flex-shrink:0;background:#E6F6F4;color:var(--teal);}
  .action-icon svg{width:19px;height:19px;}
  .action-btn.danger .action-icon{background:var(--danger-bg);color:var(--danger);}
  .action-text{flex:1;}
  .action-title{font-size:14.5px;font-weight:600;color:var(--ink);}
  .action-sub{font-size:12px;color:var(--sub);margin-top:1px;}
  .action-btn.danger .action-title{color:var(--danger);}
  .chevron{color:var(--sub);flex-shrink:0;}
  .chevron svg{width:17px;height:17px;}

  /* ---------- modals ---------- */
  .modal-overlay{position:fixed;inset:0;background:rgba(4,47,43,.45);backdrop-filter:blur(3px);display:flex;align-items:center;justify-content:center;z-index:200;opacity:0;pointer-events:none;transition:opacity .2s ease;padding:20px;}
  .modal-overlay.open{opacity:1;pointer-events:auto;}
  .modal{background:var(--paper);border-radius:16px;width:100%;max-width:400px;padding:26px 24px;transform:translateY(10px);transition:transform .2s ease;max-height:90vh;overflow-y:auto;}
  .modal-overlay.open .modal{transform:translateY(0);}
  .modal-head{display:flex;align-items:center;justify-content:space-between;margin-bottom:18px;}
  .modal-head h3{font-family:'Space Grotesk',sans-serif;font-size:17px;font-weight:700;}
  .modal-close{width:30px;height:30px;border-radius:8px;border:none;background:var(--bg);cursor:pointer;display:flex;align-items:center;justify-content:center;color:var(--sub);}
  .modal-close svg{width:15px;height:15px;}
  .field{margin-bottom:14px;}
  .field label{display:block;font-size:12.5px;font-weight:600;color:var(--sub);margin-bottom:6px;}
  .field input, .field select{width:100%;height:44px;border-radius:10px;border:1.5px solid var(--line);background:var(--bg);padding:0 14px;font-size:14px;font-family:'Inter',sans-serif;color:var(--ink);outline:none;transition:border-color .15s ease;}
  .field input:focus, .field select:focus{border-color:var(--teal);background:var(--paper);}
  .field-err{font-size:12px;color:var(--danger);margin-top:5px;display:none;}
  .field.err input, .field.err select{border-color:var(--danger);}
  .field.err .field-err{display:block;}
  .modal-actions{display:flex;gap:10px;margin-top:20px;}
  .btn{flex:1;height:46px;border-radius:11px;border:none;font-size:14px;font-weight:600;font-family:'Inter',sans-serif;cursor:pointer;transition:opacity .15s ease, background .15s ease;display:flex;align-items:center;justify-content:center;gap:8px;}
  .btn-primary{background:var(--teal);color:#fff;}
  .btn-primary:hover{background:var(--teal-dark);}
  .btn-primary:disabled{opacity:.6;cursor:default;}
  .btn-ghost{background:var(--bg);color:var(--ink);}
  .btn-ghost:hover{background:var(--line);}
  .btn-danger{background:var(--danger);color:#fff;}
  .btn-danger:hover{opacity:.9;}
  .btn .spin{width:15px;height:15px;border:2px solid rgba(255,255,255,.4);border-top-color:#fff;border-radius:50%;animation:spin .7s linear infinite;display:none;}
  .btn.loading .spin{display:inline-block;}
  .btn.loading .btn-label{opacity:.7;}

  /* ---------- toast ---------- */
  .toast{position:fixed;bottom:28px;left:50%;transform:translateX(-50%) translateY(20px);background:var(--teal-deep);color:#fff;padding:13px 22px;border-radius:99px;font-size:13.5px;font-weight:500;box-shadow:0 12px 30px -10px rgba(4,47,43,.5);opacity:0;pointer-events:none;transition:opacity .25s ease, transform .25s ease;z-index:300;display:flex;align-items:center;gap:8px;}
  .toast.show{opacity:1;transform:translateX(-50%) translateY(0);}
  .toast.err{background:var(--danger);}
  .toast.ok{background:var(--ok);}

  @media (max-width: 860px){
    .sidebar{transform:translateX(-100%);width:var(--sidebar-w);}
    .sidebar.collapsed{transform:translateX(-100%);width:var(--sidebar-w);}
    .sidebar.mobile-open{transform:translateX(0);}
    .main, .main.collapsed{margin-left:0;}
    .topbar{padding:14px 18px;}
    .content{padding:20px;}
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
    <a href="dashboard.php" class="nav-item">
      <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="3" width="7" height="9" rx="1.5"></rect><rect x="14" y="3" width="7" height="5" rx="1.5"></rect><rect x="14" y="12" width="7" height="9" rx="1.5"></rect><rect x="3" y="16" width="7" height="5" rx="1.5"></rect></svg>
      <span class="nav-label">Dashboard</span>
    </a>
    <a href="manage-students.php" class="nav-item">
      <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"></path><circle cx="9" cy="7" r="4"></circle><path d="M23 21v-2a4 4 0 0 0-3-3.87"></path><path d="M16 3.13a4 4 0 0 1 0 7.75"></path></svg>
      <span class="nav-label">Manage Students</span>
    </a>
    <a href="manage-activities.php" class="nav-item">
      <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"></path><path d="M14 2v6h6"></path><path d="M9 13h6"></path><path d="M9 17h6"></path><path d="M9 9h1"></path></svg>
      <span class="nav-label">Manage Activities</span>
    </a>
    <a href="settings.php" class="nav-item active">
      <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="3"></circle><path d="M19.4 15a1.65 1.65 0 0 0 .33 1.82l.06.06a2 2 0 1 1-2.83 2.83l-.06-.06a1.65 1.65 0 0 0-1.82-.33 1.65 1.65 0 0 0-1 1.51V21a2 2 0 0 1-4 0v-.09A1.65 1.65 0 0 0 9 19.4a1.65 1.65 0 0 0-1.82.33l-.06.06a2 2 0 1 1-2.83-2.83l.06-.06a1.65 1.65 0 0 0 .33-1.82 1.65 1.65 0 0 0-1.51-1H3a2 2 0 0 1 0-4h.09A1.65 1.65 0 0 0 4.6 9a1.65 1.65 0 0 0-.33-1.82l-.06-.06a2 2 0 1 1 2.83-2.83l.06.06a1.65 1.65 0 0 0 1.82.33H9a1.65 1.65 0 0 0 1-1.51V3a2 2 0 0 1 4 0v.09a1.65 1.65 0 0 0 1 1.51 1.65 1.65 0 0 0 1.82-.33l.06-.06a2 2 0 1 1 2.83 2.83l-.06.06a1.65 1.65 0 0 0-.33 1.82V9a1.65 1.65 0 0 0 1.51 1H21a2 2 0 0 1 0 4h-.09a1.65 1.65 0 0 0-1.51 1z"></path></svg>
      <span class="nav-label">Settings</span>
    </a>
  </nav>

  <div class="sidebar-foot">
    <div class="avatar" id="sidebarAvatar">
      <?php if ($photoUrl): ?>
        <img src="<?php echo $photoUrl; ?>" alt="">
      <?php else: ?>
        <?php echo $initial; ?>
      <?php endif; ?>
    </div>
    <div class="foot-text">
      <b><?php echo htmlspecialchars($displayName); ?></b>
      <a href="logout.php" id="sidebarLogoutLink">Sign out</a>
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
        <div class="page-title">My Profile</div>
        <div class="page-sub">Manage your account details</div>
      </div>
    </div>
  </div>

  <div class="content">
    <?php if ($dbError): ?>
      <div class="db-error">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"></circle><line x1="12" y1="8" x2="12" y2="12"></line><line x1="12" y1="16" x2="12.01" y2="16"></line></svg>
        <span><?php echo htmlspecialchars($dbError); ?></span>
      </div>
    <?php endif; ?>

    <div class="profile-card">
      <div class="photo-wrap" id="photoWrap">
        <div class="photo-circle" id="photoCircle">
          <?php if ($photoUrl): ?>
            <img src="<?php echo $photoUrl; ?>" alt="Profile photo" id="photoImg">
          <?php else: ?>
            <span id="photoInitial"><?php echo $initial; ?></span>
          <?php endif; ?>
        </div>
        <div class="spinner"></div>
        <?php if ($hasPhotoColumn): ?>
        <label class="photo-edit-btn" title="Change photo">
          <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M23 19a2 2 0 0 1-2 2H3a2 2 0 0 1-2-2V8a2 2 0 0 1 2-2h4l2-3h6l2 3h4a2 2 0 0 1 2 2z"></path><circle cx="12" cy="13" r="4"></circle></svg>
          <input type="file" id="photoInput" accept="image/png,image/jpeg,image/webp">
        </label>
        <?php endif; ?>
      </div>
      <div class="profile-name" id="profileNameDisplay"><?php echo htmlspecialchars($displayName); ?></div>
      <div class="profile-email" id="profileEmailDisplay"><?php echo htmlspecialchars($instructor['email']); ?></div>
      <?php if ($instructor['department']): $deptLabels = ['BSIT' => 'BS Information Technology', 'BEED' => 'BS Elementary Education', 'BSCRIM' => 'BS Criminology', 'BSA' => 'BS Accountancy', 'BSBA' => 'BS Business Administration']; ?>
        <div class="profile-dept" id="profileDeptDisplay"><?php echo htmlspecialchars($deptLabels[$instructor['department']] ?? $instructor['department']); ?></div>
      <?php endif; ?>
    </div>

    <div class="action-list">
      <button class="action-btn" id="btnInfo" type="button">
        <div class="action-icon">
          <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="8" r="4"></circle><path d="M4 21c0-4 3.6-7 8-7s8 3 8 7"></path></svg>
        </div>
        <div class="action-text">
          <div class="action-title">Instructor Information</div>
          <div class="action-sub">Name, address, department, and email</div>
        </div>
        <div class="chevron"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="9 18 15 12 9 6"></polyline></svg></div>
      </button>

      <button class="action-btn" id="btnPassword" type="button">
        <div class="action-icon">
          <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="11" width="18" height="11" rx="2"></rect><path d="M7 11V7a5 5 0 0 1 10 0v4"></path></svg>
        </div>
        <div class="action-text">
          <div class="action-title">Change Password</div>
          <div class="action-sub">Update your account password</div>
        </div>
        <div class="chevron"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="9 18 15 12 9 6"></polyline></svg></div>
      </button>

      <button class="action-btn danger" id="btnLogout" type="button">
        <div class="action-icon">
          <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4"></path><polyline points="16 17 21 12 16 7"></polyline><line x1="21" y1="12" x2="9" y2="12"></line></svg>
        </div>
        <div class="action-text">
          <div class="action-title">Logout</div>
          <div class="action-sub">Sign out of your account</div>
        </div>
        <div class="chevron"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="9 18 15 12 9 6"></polyline></svg></div>
      </button>
    </div>
  </div>

  <footer style="padding:20px 32px 32px;font-size:12.5px;color:var(--sub);display:flex;justify-content:space-between;max-width:560px;margin:0 auto;">
    <span>&copy; 2026 Edu-PH</span>
    <span>Instructor Portal v1.0</span>
  </footer>
</div>

<!-- ============ Instructor Information Modal ============ -->
<div class="modal-overlay" id="infoModal">
  <div class="modal">
    <div class="modal-head">
      <h3>Instructor Information</h3>
      <button class="modal-close" data-close="infoModal">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><line x1="18" y1="6" x2="6" y2="18"></line><line x1="6" y1="6" x2="18" y2="18"></line></svg>
      </button>
    </div>
    <form id="infoForm">
      <div class="field" id="infoFirstnameField">
        <label>First Name</label>
        <input type="text" id="infoFirstname" value="<?php echo htmlspecialchars($instructor['firstname']); ?>" required>
        <div class="field-err">Please enter your first name.</div>
      </div>
      <div class="field" id="infoMiddlenameField">
        <label>Middle Name <span style="color:var(--sub);font-weight:400;">(optional)</span></label>
        <input type="text" id="infoMiddlename" value="<?php echo htmlspecialchars($instructor['middlename']); ?>">
      </div>
      <div class="field" id="infoLastnameField">
        <label>Last Name</label>
        <input type="text" id="infoLastname" value="<?php echo htmlspecialchars($instructor['lastname']); ?>" required>
        <div class="field-err">Please enter your last name.</div>
      </div>
      <div class="field" id="infoAddressField">
        <label>Address</label>
        <input type="text" id="infoAddress" value="<?php echo htmlspecialchars($instructor['address']); ?>" required>
        <div class="field-err">Please enter your address.</div>
      </div>
      <div class="field" id="infoDepartmentField">
        <label>Instructor Department</label>
        <select id="infoDepartment" required>
          <option value="">Select department</option>
          <?php
            $departments = ['BSIT' => 'BS Information Technology', 'BEED' => 'BS Elementary Education', 'BSCRIM' => 'BS Criminology', 'BSA' => 'BS Accountancy', 'BSBA' => 'BS Business Administration'];
            foreach ($departments as $code => $label):
          ?>
            <option value="<?php echo $code; ?>" <?php echo ($instructor['department'] === $code) ? 'selected' : ''; ?>><?php echo htmlspecialchars($label); ?></option>
          <?php endforeach; ?>
        </select>
        <div class="field-err">Please select a department.</div>
      </div>
      <div class="field" id="infoEmailField">
        <label>Email Address</label>
        <input type="email" id="infoEmail" value="<?php echo htmlspecialchars($instructor['email']); ?>" required>
        <div class="field-err">Please enter a valid email.</div>
      </div>
      <div class="modal-actions">
        <button type="button" class="btn btn-ghost" data-close="infoModal">Cancel</button>
        <button type="submit" class="btn btn-primary" id="infoSubmitBtn">
          <span class="spin"></span><span class="btn-label">Save Changes</span>
        </button>
      </div>
    </form>
  </div>
</div>

<!-- ============ Change Password Modal ============ -->
<div class="modal-overlay" id="passwordModal">
  <div class="modal">
    <div class="modal-head">
      <h3>Change Password</h3>
      <button class="modal-close" data-close="passwordModal">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><line x1="18" y1="6" x2="6" y2="18"></line><line x1="6" y1="6" x2="18" y2="18"></line></svg>
      </button>
    </div>
    <form id="passwordForm">
      <div class="field" id="currentPassField">
        <label>Current Password</label>
        <input type="password" id="currentPassword" required>
        <div class="field-err">Current password is incorrect.</div>
      </div>
      <div class="field" id="newPassField">
        <label>New Password</label>
        <input type="password" id="newPassword" required minlength="6">
        <div class="field-err">Password must be at least 6 characters.</div>
      </div>
      <div class="field" id="confirmPassField">
        <label>Confirm New Password</label>
        <input type="password" id="confirmPassword" required minlength="6">
        <div class="field-err">Passwords do not match.</div>
      </div>
      <div class="modal-actions">
        <button type="button" class="btn btn-ghost" data-close="passwordModal">Cancel</button>
        <button type="submit" class="btn btn-primary" id="passwordSubmitBtn">
          <span class="spin"></span><span class="btn-label">Update Password</span>
        </button>
      </div>
    </form>
  </div>
</div>

<!-- ============ Logout Confirm Modal ============ -->
<div class="modal-overlay" id="logoutModal">
  <div class="modal">
    <div class="modal-head">
      <h3>Sign out?</h3>
      <button class="modal-close" data-close="logoutModal">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><line x1="18" y1="6" x2="6" y2="18"></line><line x1="6" y1="6" x2="18" y2="18"></line></svg>
      </button>
    </div>
    <p style="font-size:14px;color:var(--sub);line-height:1.6;margin-bottom:6px;">You'll need to sign in again to access your dashboard.</p>
    <div class="modal-actions">
      <button type="button" class="btn btn-ghost" data-close="logoutModal">Cancel</button>
      <button type="button" class="btn btn-danger" id="confirmLogoutBtn">Logout</button>
    </div>
  </div>
</div>

<div class="toast" id="toast"></div>

<script>
  /* ---------------- sidebar toggle (same behavior as dashboard.php) ---------------- */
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

  /* ---------------- toast ---------------- */
  const toastEl = document.getElementById('toast');
  let toastTimer;
  function showToast(msg, type){
    clearTimeout(toastTimer);
    toastEl.textContent = msg;
    toastEl.className = 'toast show' + (type ? ' ' + type : '');
    toastTimer = setTimeout(() => { toastEl.classList.remove('show'); }, 3200);
  }

  /* ---------------- modal helpers ---------------- */
  function openModal(id){ document.getElementById(id).classList.add('open'); }
  function closeModal(id){ document.getElementById(id).classList.remove('open'); }
  document.querySelectorAll('[data-close]').forEach(el => {
    el.addEventListener('click', () => closeModal(el.getAttribute('data-close')));
  });
  document.querySelectorAll('.modal-overlay').forEach(ov => {
    ov.addEventListener('click', e => { if (e.target === ov) closeModal(ov.id); });
  });
  document.addEventListener('keydown', e => {
    if (e.key === 'Escape') {
      document.querySelectorAll('.modal-overlay.open').forEach(ov => closeModal(ov.id));
    }
  });

  function clearFieldErrors(formEl){
    formEl.querySelectorAll('.field').forEach(f => f.classList.remove('err'));
  }
  function setBtnLoading(btn, loading){
    btn.classList.toggle('loading', loading);
    btn.disabled = loading;
  }

  /* ---------------- photo upload ---------------- */
  const photoInput = document.getElementById('photoInput');
  const photoWrap = document.getElementById('photoWrap');
  const photoCircle = document.getElementById('photoCircle');
  const sidebarAvatar = document.getElementById('sidebarAvatar');

  if (photoInput) {
    photoInput.addEventListener('change', () => {
      const file = photoInput.files[0];
      if (!file) return;

      const allowed = ['image/png', 'image/jpeg', 'image/webp'];
      if (!allowed.includes(file.type)) { showToast('Only JPG, PNG, or WEBP images are allowed.', 'err'); photoInput.value = ''; return; }
      if (file.size > 3 * 1024 * 1024) { showToast('Image must be under 3MB.', 'err'); photoInput.value = ''; return; }

      const reader = new FileReader();
      reader.onload = e => {
        photoCircle.innerHTML = '<img src="' + e.target.result + '" alt="">';
      };
      reader.readAsDataURL(file);

      photoWrap.classList.add('photo-uploading');
      const fd = new FormData();
      fd.append('photo', file);

      fetch('upload-photo.php', { method: 'POST', body: fd, headers: { 'X-Requested-With': 'XMLHttpRequest' } })
        .then(r => r.json())
        .then(data => {
          photoWrap.classList.remove('photo-uploading');
          if (data.success) {
            photoCircle.innerHTML = '<img src="' + data.photo_url + '" alt="">';
            if (sidebarAvatar) sidebarAvatar.innerHTML = '<img src="' + data.photo_url + '" alt="">';
            showToast('Profile photo updated.', 'ok');
          } else {
            showToast(data.message || 'Upload failed.', 'err');
          }
        })
        .catch(() => {
          photoWrap.classList.remove('photo-uploading');
          showToast('Network error. Please try again.', 'err');
        });
    });
  }

  /* ---------------- instructor information ---------------- */
  const btnInfo = document.getElementById('btnInfo');
  const infoForm = document.getElementById('infoForm');
  btnInfo.addEventListener('click', () => { clearFieldErrors(infoForm); openModal('infoModal'); });

  infoForm.addEventListener('submit', e => {
    e.preventDefault();
    clearFieldErrors(infoForm);
    const firstname  = document.getElementById('infoFirstname').value.trim();
    const middlename = document.getElementById('infoMiddlename').value.trim();
    const lastname   = document.getElementById('infoLastname').value.trim();
    const address    = document.getElementById('infoAddress').value.trim();
    const department = document.getElementById('infoDepartment').value;
    const email       = document.getElementById('infoEmail').value.trim();
    const btn = document.getElementById('infoSubmitBtn');

    if (!firstname) { document.getElementById('infoFirstnameField').classList.add('err'); return; }
    if (!lastname) { document.getElementById('infoLastnameField').classList.add('err'); return; }
    if (!address) { document.getElementById('infoAddressField').classList.add('err'); return; }
    if (!department) { document.getElementById('infoDepartmentField').classList.add('err'); return; }
    if (!/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(email)) { document.getElementById('infoEmailField').classList.add('err'); return; }

    setBtnLoading(btn, true);
    fetch('update-info.php', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
      body: JSON.stringify({ firstname, middlename, lastname, address, department, email })
    })
      .then(r => r.json())
      .then(data => {
        setBtnLoading(btn, false);
        if (data.success) {
          document.getElementById('profileEmailDisplay').textContent = email;
          const fullName = [firstname, lastname].filter(Boolean).join(' ');
          if (fullName) {
            document.getElementById('profileNameDisplay').textContent = fullName;
            document.querySelector('.foot-text b').textContent = fullName;
          }
          closeModal('infoModal');
          showToast('Information updated.', 'ok');
        } else if (data.field) {
          document.getElementById(data.field + 'Field').classList.add('err');
        } else {
          showToast(data.message || 'Update failed.', 'err');
        }
      })
      .catch(() => { setBtnLoading(btn, false); showToast('Network error. Please try again.', 'err'); });
  });

  /* ---------------- change password ---------------- */
  const btnPassword = document.getElementById('btnPassword');
  const passwordForm = document.getElementById('passwordForm');
  btnPassword.addEventListener('click', () => { passwordForm.reset(); clearFieldErrors(passwordForm); openModal('passwordModal'); });

  passwordForm.addEventListener('submit', e => {
    e.preventDefault();
    clearFieldErrors(passwordForm);
    const current = document.getElementById('currentPassword').value;
    const next = document.getElementById('newPassword').value;
    const confirm = document.getElementById('confirmPassword').value;
    const btn = document.getElementById('passwordSubmitBtn');

    if (next.length < 6) { document.getElementById('newPassField').classList.add('err'); return; }
    if (next !== confirm) { document.getElementById('confirmPassField').classList.add('err'); return; }

    setBtnLoading(btn, true);
    fetch('change-password.php', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
      body: JSON.stringify({ current_password: current, new_password: next })
    })
      .then(r => r.json())
      .then(data => {
        setBtnLoading(btn, false);
        if (data.success) {
          closeModal('passwordModal');
          showToast('Password updated successfully.', 'ok');
        } else if (data.field) {
          document.getElementById(data.field + 'Field').classList.add('err');
        } else {
          showToast(data.message || 'Could not update password.', 'err');
        }
      })
      .catch(() => { setBtnLoading(btn, false); showToast('Network error. Please try again.', 'err'); });
  });

  /* ---------------- logout ---------------- */
  document.getElementById('btnLogout').addEventListener('click', () => openModal('logoutModal'));
  const sidebarLogoutLink = document.getElementById('sidebarLogoutLink');
  if (sidebarLogoutLink) {
    sidebarLogoutLink.addEventListener('click', e => { e.preventDefault(); openModal('logoutModal'); });
  }
  document.getElementById('confirmLogoutBtn').addEventListener('click', () => { window.location.href = 'logout.php'; });
</script>
</body>
</html>