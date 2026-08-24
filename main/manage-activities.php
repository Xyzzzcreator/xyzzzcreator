<?php
session_start();
require_once __DIR__ . '/../db.php';
if (empty($_SESSION['instructor_id'])) {
    header('Location: ../auth/login.php');
    exit;
}

$instructorName = $_SESSION['instructor_name'] ?? 'Instructor';

/* ---------------------------------------------------------------------
   Ensure the activities table exists
--------------------------------------------------------------------- */
$dbError = null;
$check = mysqli_query($conn, "SHOW TABLES LIKE 'activities'");
if ($check && mysqli_num_rows($check) === 0) {
    $createSql = "CREATE TABLE activities (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        title VARCHAR(200) NOT NULL,
        description TEXT NULL,
        type ENUM('quiz','exam','assignment','announcement') NOT NULL DEFAULT 'announcement',
        department ENUM('ALL','BSIT','BEED','BSCRIM','BSA','BSBA') NOT NULL DEFAULT 'ALL',
        year_level ENUM('1st Year','2nd Year','3rd Year','4th Year') NULL,
        activity_date DATE NULL,
        posted_by VARCHAR(150) NULL,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
    )";
    if (!mysqli_query($conn, $createSql)) {
        $dbError = 'Could not create the "activities" table: ' . mysqli_error($conn);
    }
} elseif ($check && mysqli_num_rows($check) > 0 && !$dbError) {
    // Table already existed from an earlier version of this page — add the
    // year_level column if it's missing so quiz/assignment targeting works.
    $colCheck = mysqli_query($conn, "SHOW COLUMNS FROM activities LIKE 'year_level'");
    if ($colCheck && mysqli_num_rows($colCheck) === 0) {
        if (!mysqli_query($conn, "ALTER TABLE activities ADD COLUMN year_level ENUM('1st Year','2nd Year','3rd Year','4th Year') NULL AFTER department")) {
            $dbError = 'Could not add "year_level" column: ' . mysqli_error($conn);
        }
    }
}

$courses     = ['BSIT', 'BEED', 'BSCRIM', 'BSA', 'BSBA'];
$typeValues  = ['quiz', 'exam', 'assignment', 'announcement'];
$deptValues  = array_merge(['ALL'], $courses);
$yearLevels  = ['1st Year', '2nd Year', '3rd Year', '4th Year'];
$typesNeedingYearLevel = ['quiz', 'assignment'];

/* ---------------------------------------------------------------------
   AJAX endpoint (this same file). Expects JSON body: {"action": "..."}
--------------------------------------------------------------------- */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && !$dbError) {
    header('Content-Type: application/json');
    $raw  = file_get_contents('php://input');
    $body = json_decode($raw, true);
    if (!is_array($body)) {
        $body = $_POST;
    }
    $action = $body['action'] ?? '';

    if ($action === 'create') {
        $title = trim((string)($body['title'] ?? ''));
        $desc  = trim((string)($body['description'] ?? ''));
        $type  = (string)($body['type'] ?? 'announcement');
        $dept  = (string)($body['department'] ?? 'ALL');
        $date  = trim((string)($body['activity_date'] ?? ''));
        $year  = trim((string)($body['year_level'] ?? ''));

        $errors = [];
        if ($title === '' || mb_strlen($title) > 200) {
            $errors[] = 'Title is required (max 200 characters).';
        }
        if (!in_array($type, $typeValues, true)) {
            $errors[] = 'Invalid activity type.';
        }
        if (!in_array($dept, $deptValues, true)) {
            $errors[] = 'Invalid department.';
        }

        $yearForDb = null;
        $needsYear = in_array($type, $typesNeedingYearLevel, true);
        if ($needsYear) {
            if ($year === '') {
                $errors[] = 'Year level is required for a quiz or assignment.';
            } elseif (!in_array($year, $yearLevels, true)) {
                $errors[] = 'Invalid year level.';
            } else {
                $yearForDb = $year;
            }
        } elseif ($year !== '' && in_array($year, $yearLevels, true)) {
            // Year level is optional for exam/announcement but still allowed if provided.
            $yearForDb = $year;
        }

        $dateForDb = null;
        if ($date !== '') {
            $d = DateTime::createFromFormat('Y-m-d', $date);
            if (!$d || $d->format('Y-m-d') !== $date) {
                $errors[] = 'Invalid date format.';
            } else {
                $dateForDb = $date;
            }
        }

        if ($errors) {
            echo json_encode(['ok' => false, 'errors' => $errors]);
            exit;
        }

        $stmt = mysqli_prepare(
            $conn,
            "INSERT INTO activities (title, description, type, department, year_level, activity_date, posted_by)
             VALUES (?, ?, ?, ?, ?, ?, ?)"
        );
        if (!$stmt) {
            echo json_encode(['ok' => false, 'errors' => ['Database error: ' . mysqli_error($conn)]]);
            exit;
        }
        mysqli_stmt_bind_param($stmt, 'sssssss', $title, $desc, $type, $dept, $yearForDb, $dateForDb, $instructorName);
        $success = mysqli_stmt_execute($stmt);
        $newId   = mysqli_insert_id($conn);
        mysqli_stmt_close($stmt);

        if (!$success) {
            echo json_encode(['ok' => false, 'errors' => ['Could not save activity.']]);
            exit;
        }
        echo json_encode(['ok' => true, 'id' => $newId]);
        exit;
    }

    if ($action === 'delete') {
        $id = (int)($body['id'] ?? 0);
        if ($id <= 0) {
            echo json_encode(['ok' => false, 'errors' => ['Invalid id.']]);
            exit;
        }
        $stmt = mysqli_prepare($conn, "DELETE FROM activities WHERE id = ?");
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
   Fetch activities for the initial page render
--------------------------------------------------------------------- */
$activities = [];
$upcomingCount = 0;
if (!$dbError) {
    $result = mysqli_query(
        $conn,
        "SELECT id, title, description, type, department, year_level, activity_date, posted_by, created_at
         FROM activities
         ORDER BY (activity_date IS NULL), activity_date ASC, created_at DESC"
    );
    if ($result) {
        $today = new DateTime('today');
        while ($row = mysqli_fetch_assoc($result)) {
            $daysLeft = null;
            if (!empty($row['activity_date'])) {
                $due = DateTime::createFromFormat('Y-m-d', $row['activity_date']);
                if ($due) {
                    $daysLeft = (int)$today->diff($due)->format('%r%a');
                    if ($daysLeft >= 0 && $daysLeft <= 7) {
                        $upcomingCount++;
                    }
                }
            }
            $row['days_left'] = $daysLeft;
            $activities[] = $row;
        }
    } else {
        $dbError = 'Could not read activities: ' . mysqli_error($conn);
    }
}

$courseMeta = [
    'ALL'    => ['label' => 'All Departments',          'color' => '#0B5B54', 'tint' => '#E4EEED'],
    'BSIT'   => ['label' => 'BS Information Technology', 'color' => '#0f766e', 'tint' => '#E6F6F4'],
    'BEED'   => ['label' => 'BS Elementary Education',   'color' => '#0F8B6C', 'tint' => '#E6F6F1'],
    'BSCRIM' => ['label' => 'BS Criminology',             'color' => '#B3261E', 'tint' => '#FBEAE9'],
    'BSA'    => ['label' => 'BS Accountancy',             'color' => '#B45309', 'tint' => '#FBF1E3'],
    'BSBA'   => ['label' => 'BS Business Administration', 'color' => '#6D28D9', 'tint' => '#F1EBFC'],
];

$typeMeta = [
    'quiz'         => ['label' => 'Quiz',         'color' => '#0f766e', 'tint' => '#E6F6F4', 'icon' => 'quiz'],
    'exam'         => ['label' => 'Exam',         'color' => '#B3261E', 'tint' => '#FBEAE9', 'icon' => 'exam'],
    'assignment'   => ['label' => 'Assignment',   'color' => '#B45309', 'tint' => '#FBF1E3', 'icon' => 'assignment'],
    'announcement' => ['label' => 'Announcement', 'color' => '#6D28D9', 'tint' => '#F1EBFC', 'icon' => 'announcement'],
];

function typeIconSvg($icon)
{
    switch ($icon) {
        case 'quiz':
            return '<path d="M9 11l3 3L22 4"></path><path d="M21 12v7a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h11"></path>';
        case 'exam':
            return '<path d="M12 9v4"></path><path d="M12 17h.01"></path><path d="M10.29 3.86 1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0Z"></path>';
        case 'assignment':
            return '<path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"></path><path d="M14 2v6h6"></path><path d="M9 13h6"></path><path d="M9 17h6"></path>';
        case 'announcement':
        default:
            return '<path d="M3 11l18-5v12L3 14v-3z"></path><path d="M11.6 16.8a3 3 0 1 1-5.8-1.6"></path>';
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Manage Activities — Edu-PH</title>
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
  body{
    font-family:'Inter',sans-serif;
    color:var(--ink);
    background:var(--bg);
    overflow-x:hidden;
  }
  .sidebar{
    position:fixed;
    top:0;left:0;bottom:0;
    width:var(--sidebar-w);
    background:var(--teal-deep);
    color:#fff;
    display:flex;
    flex-direction:column;
    z-index:100;
    transition:width .32s cubic-bezier(.4,0,.2,1);
    overflow:hidden;
  }
  .sidebar.collapsed{width:var(--sidebar-w-collapsed);}
  .sidebar-head{
    display:flex;align-items:center;gap:12px;
    padding:22px 20px;
    border-bottom:1px solid rgba(255,255,255,.1);
    min-height:76px;
  }
  .mark{
    width:34px;height:34px;border-radius:8px;background:var(--teal);
    display:flex;align-items:center;justify-content:center;flex-shrink:0;
  }
  .mark svg{width:18px;height:18px;}
  .mark-wordmark{
    font-family:'Space Grotesk',sans-serif;font-weight:700;font-size:17px;
    letter-spacing:-0.01em;white-space:nowrap;
    opacity:1;transition:opacity .2s ease;
  }
  .sidebar.collapsed .mark-wordmark{opacity:0;width:0;}
  .mark-wordmark span{color:var(--accent);}
  .sidebar-nav{flex:1;padding:18px 12px;overflow:hidden;}
  .nav-item{
    display:flex;align-items:center;gap:14px;
    padding:12px 14px;
    border-radius:10px;
    color:rgba(255,255,255,.72);
    text-decoration:none;
    font-size:14.5px;font-weight:500;
    margin-bottom:4px;
    white-space:nowrap;
    transition:background .15s ease, color .15s ease;
  }
  .nav-item svg{width:19px;height:19px;flex-shrink:0;}
  .nav-item:hover{background:rgba(255,255,255,.08);color:#fff;}
  .nav-item.active{background:var(--teal);color:#fff;}
  .nav-label{opacity:1;transition:opacity .18s ease;}
  .sidebar.collapsed .nav-label{opacity:0;width:0;overflow:hidden;}
  .sidebar-foot{
    padding:18px 20px;
    border-top:1px solid rgba(255,255,255,.1);
    display:flex;align-items:center;gap:12px;
  }
  .avatar{
    width:36px;height:36px;border-radius:50%;
    background:var(--teal);
    display:flex;align-items:center;justify-content:center;
    font-family:'Space Grotesk',sans-serif;font-weight:700;font-size:14px;
    flex-shrink:0;
  }
  .foot-text{opacity:1;transition:opacity .18s ease;overflow:hidden;white-space:nowrap;}
  .sidebar.collapsed .foot-text{opacity:0;width:0;}
  .foot-text b{display:block;font-size:13.5px;}
  .foot-text a{font-size:12px;color:rgba(255,255,255,.55);text-decoration:none;}
  .foot-text a:hover{color:#fff;}
  .main{
    margin-left:var(--sidebar-w);
    transition:margin-left .32s cubic-bezier(.4,0,.2,1);
    min-height:100vh;
  }
  .main.collapsed{margin-left:var(--sidebar-w-collapsed);}
  .topbar{
    position:sticky;top:0;z-index:50;
    background:var(--paper);
    border-bottom:1px solid var(--line);
    display:flex;align-items:center;justify-content:space-between;
    padding:16px 32px;
  }
  .topbar-left{display:flex;align-items:center;gap:18px;}
  .hamburger{
    width:40px;height:40px;border-radius:9px;
    border:1px solid var(--line);
    background:var(--paper);
    display:flex;align-items:center;justify-content:center;
    cursor:pointer;
    flex-shrink:0;
    transition:background .15s ease;
  }
  .hamburger:hover{background:var(--bg);}
  .hamburger .bars{width:18px;height:13px;position:relative;}
  .hamburger .bars span{
    position:absolute;left:0;width:100%;height:2px;
    background:var(--ink);border-radius:2px;
    transition:transform .28s ease, opacity .2s ease, top .28s ease;
  }
  .hamburger .bars span:nth-child(1){top:0;}
  .hamburger .bars span:nth-child(2){top:5.5px;}
  .hamburger .bars span:nth-child(3){top:11px;}
  .hamburger.is-open .bars span:nth-child(1){top:5.5px;transform:rotate(45deg);}
  .hamburger.is-open .bars span:nth-child(2){opacity:0;}
  .hamburger.is-open .bars span:nth-child(3){top:5.5px;transform:rotate(-45deg);}
  .page-title{font-family:'Space Grotesk',sans-serif;font-weight:700;font-size:18px;}
  .page-sub{font-size:12.5px;color:var(--sub);}
  .topbar-right{display:flex;align-items:center;gap:14px;}
  .bell-btn{
    position:relative;
    width:40px;height:40px;border-radius:9px;
    border:1px solid var(--line);
    background:var(--paper);
    display:flex;align-items:center;justify-content:center;
    cursor:pointer;
  }
  .bell-btn svg{width:18px;height:18px;color:var(--ink);}
  .bell-badge{
    position:absolute;top:-5px;right:-5px;
    min-width:17px;height:17px;padding:0 4px;
    border-radius:9px;background:#B3261E;color:#fff;
    font-size:10.5px;font-weight:700;
    display:flex;align-items:center;justify-content:center;
    border:2px solid var(--paper);
  }
  .clock-box{
    display:flex;align-items:center;gap:12px;
    background:var(--bg);
    border:1px solid var(--line);
    border-radius:11px;
    padding:9px 16px;
  }
  .clock-dot{
    width:7px;height:7px;border-radius:50%;background:#16A34A;
    animation:pulse 1.6s ease-in-out infinite;
    flex-shrink:0;
  }
  @keyframes pulse{
    0%,100%{box-shadow:0 0 0 0 rgba(22,163,74,.5);}
    50%{box-shadow:0 0 0 5px rgba(22,163,74,0);}
  }
  .clock-text{line-height:1.3;}
  .clock-date{font-size:11.5px;color:var(--sub);font-weight:500;}
  .clock-time{
    font-family:'Space Grotesk',sans-serif;font-weight:700;font-size:15px;
    font-variant-numeric:tabular-nums;
    letter-spacing:.02em;
  }
  .clock-time .tick{display:inline-block;animation:tickfade .4s ease;}
  @keyframes tickfade{
    0%{opacity:.35;transform:translateY(-2px);}
    100%{opacity:1;transform:translateY(0);}
  }
  .content{padding:32px;}
  .content-head{
    display:flex;align-items:flex-start;justify-content:space-between;gap:20px;
    margin-bottom:26px;flex-wrap:wrap;
  }
  .content-head h1{font-family:'Space Grotesk',sans-serif;font-size:24px;font-weight:700;margin-bottom:6px;}
  .content-head p{color:var(--sub);font-size:14.5px;}
  .btn-primary{
    display:flex;align-items:center;gap:8px;
    background:var(--teal);color:#fff;
    border:none;border-radius:10px;
    padding:12px 18px;
    font-family:'Inter',sans-serif;font-weight:600;font-size:14px;
    cursor:pointer;
    transition:background .15s ease;
    white-space:nowrap;
  }
  .btn-primary:hover{background:var(--teal-dark);}
  .btn-primary svg{width:16px;height:16px;}
  .db-error{
    display:flex;gap:10px;align-items:flex-start;
    background:#FDEDEF;border:1px solid #F6C7CE;color:#B3261E;
    padding:13px 16px;border-radius:10px;font-size:13.5px;line-height:1.55;
    margin-bottom:24px;
  }
  .db-error svg{width:17px;height:17px;flex-shrink:0;margin-top:1px;}
  .filter-row{
    display:flex;gap:8px;flex-wrap:wrap;
    margin-bottom:22px;
  }
  .filter-chip{
    border:1px solid var(--line);background:var(--paper);
    color:var(--sub);font-size:13px;font-weight:600;
    padding:8px 14px;border-radius:20px;cursor:pointer;
    transition:all .15s ease;white-space:nowrap;
  }
  .filter-chip:hover{background:var(--bg);}
  .filter-chip.active{background:var(--teal-deep);border-color:var(--teal-deep);color:#fff;}
  .activity-list{display:flex;flex-direction:column;gap:12px;}
  .activity-card{
    background:var(--paper);
    border:1px solid var(--line);
    border-radius:14px;
    padding:18px 20px;
    display:flex;
    gap:16px;
    align-items:flex-start;
  }
  .activity-card.urgent{border-color:#F3B7BE;background:#FFFBFB;}
  .a-icon{
    width:40px;height:40px;border-radius:10px;flex-shrink:0;
    display:flex;align-items:center;justify-content:center;
  }
  .a-icon svg{width:19px;height:19px;}
  .a-body{flex:1;min-width:0;}
  .a-top{display:flex;align-items:center;gap:10px;flex-wrap:wrap;margin-bottom:5px;}
  .a-title{font-family:'Space Grotesk',sans-serif;font-weight:700;font-size:15.5px;}
  .badge{
    font-size:11px;font-weight:700;text-transform:uppercase;letter-spacing:.03em;
    padding:3px 9px;border-radius:20px;white-space:nowrap;
  }
  .year-badge{
    background:var(--bg);color:var(--teal-dark);
    border:1px solid var(--line);
  }
  .a-desc{font-size:13.5px;color:var(--sub);line-height:1.5;margin-bottom:8px;}
  .a-meta{display:flex;align-items:center;gap:14px;flex-wrap:wrap;font-size:12.5px;color:var(--sub);}
  .a-meta span{display:flex;align-items:center;gap:5px;}
  .a-meta svg{width:13px;height:13px;}
  .days-tag{font-weight:700;}
  .days-tag.soon{color:#B3261E;}
  .del-btn{
    border:none;background:transparent;color:var(--sub);cursor:pointer;
    padding:6px;border-radius:8px;flex-shrink:0;
    transition:background .15s ease, color .15s ease;
  }
  .del-btn:hover{background:#FDEDEF;color:#B3261E;}
  .del-btn svg{width:16px;height:16px;}
  .empty-state{
    text-align:center;padding:60px 20px;color:var(--sub);
    background:var(--paper);border:1px dashed var(--line);border-radius:14px;
  }
  .empty-state svg{width:34px;height:34px;margin-bottom:10px;color:var(--line);}

  /* modal */
  .modal-overlay{
    position:fixed;inset:0;background:rgba(4,47,43,.45);
    display:none;align-items:center;justify-content:center;
    z-index:200;padding:20px;
  }
  .modal-overlay.open{display:flex;}
  .modal{
    background:var(--paper);border-radius:16px;
    width:100%;max-width:480px;
    padding:26px;
    max-height:90vh;overflow-y:auto;
  }
  .modal h3{font-family:'Space Grotesk',sans-serif;font-size:18px;margin-bottom:4px;}
  .modal p.sub{color:var(--sub);font-size:13px;margin-bottom:20px;}
  .field{margin-bottom:16px;}
  .field label{display:block;font-size:12.5px;font-weight:600;color:var(--sub);margin-bottom:6px;}
  .field input, .field select, .field textarea{
    width:100%;border:1px solid var(--line);border-radius:9px;
    padding:10px 12px;font-family:'Inter',sans-serif;font-size:13.5px;color:var(--ink);
    background:var(--bg);
  }
  .field textarea{resize:vertical;min-height:70px;}
  .field-row{display:grid;grid-template-columns:1fr 1fr;gap:12px;}
  .form-error{
    background:#FDEDEF;border:1px solid #F6C7CE;color:#B3261E;
    padding:10px 12px;border-radius:9px;font-size:12.5px;margin-bottom:14px;display:none;
  }
  .modal-actions{display:flex;justify-content:flex-end;gap:10px;margin-top:6px;}
  .btn-ghost{
    border:1px solid var(--line);background:var(--paper);color:var(--ink);
    border-radius:10px;padding:11px 16px;font-weight:600;font-size:13.5px;cursor:pointer;
  }
  .btn-ghost:hover{background:var(--bg);}

  footer.page-footer{
    padding:20px 32px 32px;
    font-size:12.5px;color:var(--sub);
    display:flex;justify-content:space-between;
  }

  @media (max-width: 860px){
    .sidebar{transform:translateX(-100%);width:var(--sidebar-w);}
    .sidebar.collapsed{transform:translateX(-100%);width:var(--sidebar-w);}
    .sidebar.mobile-open{transform:translateX(0);}
    .main, .main.collapsed{margin-left:0;}
    .topbar{padding:14px 18px;}
    .content{padding:20px;}
    .clock-box{display:none;}
    .field-row{grid-template-columns:1fr;}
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
    <a href="manage-activities.php" class="nav-item active">
      <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"></path><path d="M14 2v6h6"></path><path d="M9 13h6"></path><path d="M9 17h6"></path><path d="M9 9h1"></path></svg>
      <span class="nav-label">Manage Activities</span>
    </a>
    <a href="settings.php" class="nav-item">
      <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="3"></circle><path d="M19.4 15a1.65 1.65 0 0 0 .33 1.82l.06.06a2 2 0 1 1-2.83 2.83l-.06-.06a1.65 1.65 0 0 0-1.82-.33 1.65 1.65 0 0 0-1 1.51V21a2 2 0 0 1-4 0v-.09A1.65 1.65 0 0 0 9 19.4a1.65 1.65 0 0 0-1.82.33l-.06.06a2 2 0 1 1-2.83-2.83l.06-.06a1.65 1.65 0 0 0 .33-1.82 1.65 1.65 0 0 0-1.51-1H3a2 2 0 0 1 0-4h.09A1.65 1.65 0 0 0 4.6 9a1.65 1.65 0 0 0-.33-1.82l-.06-.06a2 2 0 1 1 2.83-2.83l.06.06a1.65 1.65 0 0 0 1.82.33H9a1.65 1.65 0 0 0 1-1.51V3a2 2 0 0 1 4 0v.09a1.65 1.65 0 0 0 1 1.51 1.65 1.65 0 0 0 1.82-.33l.06-.06a2 2 0 1 1 2.83 2.83l-.06.06a1.65 1.65 0 0 0-.33 1.82V9a1.65 1.65 0 0 0 1.51 1H21a2 2 0 0 1 0 4h-.09a1.65 1.65 0 0 0-1.51 1z"></path></svg>
      <span class="nav-label">Settings</span>
    </a>
  </nav>

  <div class="sidebar-foot">
    <div class="avatar"><?php echo strtoupper(substr($instructorName, 0, 1)); ?></div>
    <div class="foot-text">
      <b><?php echo htmlspecialchars($instructorName); ?></b>
      <a href="logout.php">Sign out</a>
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
        <div class="page-title">Manage Activities</div>
        <div class="page-sub">Notify departments about quizzes, exams &amp; announcements</div>
      </div>
    </div>

    <div class="topbar-right">
      <button class="bell-btn" id="bellBtn" title="Upcoming within 7 days" type="button">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M6 8a6 6 0 0 1 12 0c0 7 3 9 3 9H3s3-2 3-9"></path><path d="M10.3 21a1.94 1.94 0 0 0 3.4 0"></path></svg>
        <?php if ($upcomingCount > 0): ?>
          <span class="bell-badge" id="bellBadge"><?php echo $upcomingCount; ?></span>
        <?php endif; ?>
      </button>
      <div class="clock-box">
        <span class="clock-dot"></span>
        <div class="clock-text">
          <div class="clock-date" id="clockDate">—</div>
          <div class="clock-time" id="clockTime">--:--:--</div>
        </div>
      </div>
    </div>
  </div>

  <div class="content">
    <div class="content-head">
      <div>
        <h1>Activities</h1>
        <p>Post a quiz, exam, assignment, or announcement and notify a specific department — or everyone.</p>
      </div>
      <button class="btn-primary" id="openModalBtn" type="button">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><line x1="12" y1="5" x2="12" y2="19"></line><line x1="5" y1="12" x2="19" y2="12"></line></svg>
        New Activity
      </button>
    </div>

    <?php if ($dbError): ?>
      <div class="db-error">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"></circle><line x1="12" y1="8" x2="12" y2="12"></line><line x1="12" y1="16" x2="12.01" y2="16"></line></svg>
        <span><?php echo htmlspecialchars($dbError); ?></span>
      </div>
    <?php endif; ?>

    <div class="filter-row" id="filterRow">
      <button class="filter-chip active" data-dept="__ALL__" type="button">All</button>
      <?php foreach ($courseMeta as $key => $meta): ?>
        <button class="filter-chip" data-dept="<?php echo htmlspecialchars($key); ?>" type="button"><?php echo htmlspecialchars($key === 'ALL' ? 'General (All)' : $key); ?></button>
      <?php endforeach; ?>
    </div>

    <div class="activity-list" id="activityList">
      <?php if (!$dbError && empty($activities)): ?>
        <div class="empty-state" id="emptyState">
          <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M3 11l18-5v12L3 14v-3z"></path><path d="M11.6 16.8a3 3 0 1 1-5.8-1.6"></path></svg>
          <div>No activities posted yet. Click "New Activity" to notify a department.</div>
        </div>
      <?php endif; ?>

      <?php foreach ($activities as $act):
          $tMeta = $typeMeta[$act['type']] ?? $typeMeta['announcement'];
          $dMeta = $courseMeta[$act['department']] ?? $courseMeta['ALL'];
          $isUrgent = $act['days_left'] !== null && $act['days_left'] >= 0 && $act['days_left'] <= 2;
          $dateLabel = '—';
          if (!empty($act['activity_date'])) {
              $dObj = DateTime::createFromFormat('Y-m-d', $act['activity_date']);
              $dateLabel = $dObj ? $dObj->format('M j, Y') : $act['activity_date'];
          }
      ?>
      <div class="activity-card<?php echo $isUrgent ? ' urgent' : ''; ?>" data-dept="<?php echo htmlspecialchars($act['department']); ?>" data-id="<?php echo (int)$act['id']; ?>">
        <div class="a-icon" style="background:<?php echo $tMeta['tint']; ?>;color:<?php echo $tMeta['color']; ?>;">
          <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><?php echo typeIconSvg($tMeta['icon']); ?></svg>
        </div>
        <div class="a-body">
          <div class="a-top">
            <span class="a-title"><?php echo htmlspecialchars($act['title']); ?></span>
            <span class="badge" style="background:<?php echo $tMeta['tint']; ?>;color:<?php echo $tMeta['color']; ?>;"><?php echo $tMeta['label']; ?></span>
            <span class="badge" style="background:<?php echo $dMeta['tint']; ?>;color:<?php echo $dMeta['color']; ?>;"><?php echo htmlspecialchars($dMeta['label']); ?></span>
            <?php if (!empty($act['year_level'])): ?>
              <span class="badge year-badge"><?php echo htmlspecialchars($act['year_level']); ?></span>
            <?php endif; ?>
          </div>
          <?php if (!empty($act['description'])): ?>
            <div class="a-desc"><?php echo nl2br(htmlspecialchars($act['description'])); ?></div>
          <?php endif; ?>
          <div class="a-meta">
            <span>
              <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="4" width="18" height="18" rx="2"></rect><line x1="16" y1="2" x2="16" y2="6"></line><line x1="8" y1="2" x2="8" y2="6"></line><line x1="3" y1="10" x2="21" y2="10"></line></svg>
              <?php echo $dateLabel; ?>
            </span>
            <?php if ($act['days_left'] !== null): ?>
              <span class="days-tag<?php echo $isUrgent ? ' soon' : ''; ?>">
                <?php
                  if ($act['days_left'] < 0) echo 'Past due';
                  elseif ($act['days_left'] === 0) echo 'Due today';
                  elseif ($act['days_left'] === 1) echo 'Due tomorrow';
                  else echo 'In ' . $act['days_left'] . ' days';
                ?>
              </span>
            <?php endif; ?>
            <span>Posted by <?php echo htmlspecialchars($act['posted_by'] ?: 'Instructor'); ?></span>
          </div>
        </div>
        <button class="del-btn" type="button" title="Delete">
          <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="3 6 5 6 21 6"></polyline><path d="M19 6l-1 14a2 2 0 0 1-2 2H8a2 2 0 0 1-2-2L5 6"></path><path d="M10 11v6"></path><path d="M14 11v6"></path><path d="M9 6V4a1 1 0 0 1 1-1h4a1 1 0 0 1 1 1v2"></path></svg>
        </button>
      </div>
      <?php endforeach; ?>
    </div>
  </div>

  <footer class="page-footer">
    <span>&copy; 2026 Edu-PH</span>
    <span>Instructor Portal v1.0</span>
  </footer>
</div>

<!-- New Activity Modal -->
<div class="modal-overlay" id="modalOverlay">
  <div class="modal">
    <h3>New Activity</h3>
    <p class="sub">This will notify the selected department (or everyone) on their portal.</p>
    <div class="form-error" id="formError"></div>
    <form id="activityForm">
      <div class="field">
        <label for="f-title">Title</label>
        <input type="text" id="f-title" maxlength="200" placeholder="e.g. Midterm Quiz 2 - Chapter 4" required>
      </div>
      <div class="field-row">
        <div class="field">
          <label for="f-type">Type</label>
          <select id="f-type">
            <option value="quiz">Quiz</option>
            <option value="exam">Exam</option>
            <option value="assignment">Assignment</option>
            <option value="announcement">Announcement</option>
          </select>
        </div>
        <div class="field">
          <label for="f-department">Department</label>
          <select id="f-department">
            <option value="ALL">All Departments</option>
            <?php foreach ($courses as $c): ?>
              <option value="<?php echo htmlspecialchars($c); ?>"><?php echo htmlspecialchars($c); ?></option>
            <?php endforeach; ?>
          </select>
        </div>
      </div>
      <div class="field" id="yearLevelField" style="display:none;">
        <label for="f-year">Year Level</label>
        <select id="f-year">
          <option value="">Select year level…</option>
          <option value="1st Year">1st Year</option>
          <option value="2nd Year">2nd Year</option>
          <option value="3rd Year">3rd Year</option>
          <option value="4th Year">4th Year</option>
        </select>
      </div>
      <div class="field">
        <label for="f-date">Date (optional)</label>
        <input type="date" id="f-date">
      </div>
      <div class="field">
        <label for="f-desc">Description (optional)</label>
        <textarea id="f-desc" placeholder="Details students should know..."></textarea>
      </div>
      <div class="modal-actions">
        <button type="button" class="btn-ghost" id="cancelModalBtn">Cancel</button>
        <button type="submit" class="btn-primary" id="submitBtn">Post Activity</button>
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
  hamburgerBtn.addEventListener('click', () => {
    sidebarOpen = !sidebarOpen;
    applySidebarState();
  });
  window.addEventListener('resize', applySidebarState);
  applySidebarState();

  /* ---------------- live clock ---------------- */
  const clockDate = document.getElementById('clockDate');
  const clockTime = document.getElementById('clockTime');
  function renderClock(){
    const now = new Date();
    const dateStr = now.toLocaleDateString('en-PH', {
      timeZone: 'Asia/Manila', weekday: 'long', year: 'numeric', month: 'long', day: 'numeric'
    });
    const timeStr = now.toLocaleTimeString('en-PH', {
      timeZone: 'Asia/Manila', hour: '2-digit', minute: '2-digit', second: '2-digit', hour12: true
    });
    clockDate.textContent = dateStr + ' · PH Time';
    const parts = timeStr.split(':');
    const hm = parts.slice(0, 2).join(':');
    const secWithPeriod = parts[2];
    clockTime.innerHTML = hm + ':<span class="tick">' + secWithPeriod + '</span>';
  }
  renderClock();
  setInterval(renderClock, 1000);

  /* ---------------- department filter ---------------- */
  const filterRow = document.getElementById('filterRow');
  const activityList = document.getElementById('activityList');
  filterRow.addEventListener('click', (e) => {
    const btn = e.target.closest('.filter-chip');
    if (!btn) return;
    filterRow.querySelectorAll('.filter-chip').forEach(c => c.classList.remove('active'));
    btn.classList.add('active');
    const dept = btn.dataset.dept;
    const cards = activityList.querySelectorAll('.activity-card');
    let visibleCount = 0;
    cards.forEach(card => {
      const cardDept = card.dataset.dept;
      const show = dept === '__ALL__' || cardDept === dept || (dept !== '__ALL__' && cardDept === 'ALL' && dept !== 'ALL');
      card.style.display = show ? 'flex' : 'none';
      if (show) visibleCount++;
    });
  });

  /* ---------------- modal ---------------- */
  const modalOverlay = document.getElementById('modalOverlay');
  const openModalBtn = document.getElementById('openModalBtn');
  const cancelModalBtn = document.getElementById('cancelModalBtn');
  const activityForm = document.getElementById('activityForm');
  const formError = document.getElementById('formError');
  const submitBtn = document.getElementById('submitBtn');

  function openModal(){
    modalOverlay.classList.add('open');
    formError.style.display = 'none';
    activityForm.reset();
    syncYearLevelField();
  }
  function closeModal(){
    modalOverlay.classList.remove('open');
  }
  const typeSelect = document.getElementById('f-type');
  const yearLevelField = document.getElementById('yearLevelField');
  const yearSelect = document.getElementById('f-year');
  const TYPES_NEEDING_YEAR = ['quiz', 'assignment'];

  function syncYearLevelField(){
    const needsYear = TYPES_NEEDING_YEAR.includes(typeSelect.value);
    yearLevelField.style.display = needsYear ? 'block' : 'none';
    if (!needsYear) {
      yearSelect.value = '';
    }
  }
  typeSelect.addEventListener('change', syncYearLevelField);

  openModalBtn.addEventListener('click', openModal);
  cancelModalBtn.addEventListener('click', closeModal);
  modalOverlay.addEventListener('click', (e) => {
    if (e.target === modalOverlay) closeModal();
  });

  const typeMetaJs = <?php echo json_encode($typeMeta); ?>;
  const courseMetaJs = <?php echo json_encode($courseMeta); ?>;
  const instructorNameJs = <?php echo json_encode($instructorName); ?>;
  const typeIcons = {
    quiz: '<path d="M9 11l3 3L22 4"></path><path d="M21 12v7a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h11"></path>',
    exam: '<path d="M12 9v4"></path><path d="M12 17h.01"></path><path d="M10.29 3.86 1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0Z"></path>',
    assignment: '<path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"></path><path d="M14 2v6h6"></path><path d="M9 13h6"></path><path d="M9 17h6"></path>',
    announcement: '<path d="M3 11l18-5v12L3 14v-3z"></path><path d="M11.6 16.8a3 3 0 1 1-5.8-1.6"></path>'
  };

  function escapeHtml(str){
    const div = document.createElement('div');
    div.textContent = str == null ? '' : str;
    return div.innerHTML;
  }

  function daysLeftLabel(dateStr){
    if (!dateStr) return null;
    const today = new Date();
    today.setHours(0,0,0,0);
    const due = new Date(dateStr + 'T00:00:00');
    const diff = Math.round((due - today) / 86400000);
    return diff;
  }

  function buildCard(id, title, type, department, dateStr, desc, yearLevel){
    const tMeta = typeMetaJs[type];
    const dMeta = courseMetaJs[department];
    const diff = daysLeftLabel(dateStr);
    const isUrgent = diff !== null && diff >= 0 && diff <= 2;
    let dateLabel = '—';
    if (dateStr) {
      const d = new Date(dateStr + 'T00:00:00');
      dateLabel = d.toLocaleDateString('en-US', { month: 'short', day: 'numeric', year: 'numeric' });
    }
    let daysHtml = '';
    if (diff !== null) {
      let text;
      if (diff < 0) text = 'Past due';
      else if (diff === 0) text = 'Due today';
      else if (diff === 1) text = 'Due tomorrow';
      else text = 'In ' + diff + ' days';
      daysHtml = '<span class="days-tag' + (isUrgent ? ' soon' : '') + '">' + text + '</span>';
    }

    const card = document.createElement('div');
    card.className = 'activity-card' + (isUrgent ? ' urgent' : '');
    card.dataset.dept = department;
    card.dataset.id = id;
    card.innerHTML = `
      <div class="a-icon" style="background:${tMeta.tint};color:${tMeta.color};">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">${typeIcons[type]}</svg>
      </div>
      <div class="a-body">
        <div class="a-top">
          <span class="a-title">${escapeHtml(title)}</span>
          <span class="badge" style="background:${tMeta.tint};color:${tMeta.color};">${tMeta.label}</span>
          <span class="badge" style="background:${dMeta.tint};color:${dMeta.color};">${escapeHtml(dMeta.label)}</span>
          ${yearLevel ? '<span class="badge year-badge">' + escapeHtml(yearLevel) + '</span>' : ''}
        </div>
        ${desc ? '<div class="a-desc">' + escapeHtml(desc).replace(/\n/g, '<br>') + '</div>' : ''}
        <div class="a-meta">
          <span>
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="4" width="18" height="18" rx="2"></rect><line x1="16" y1="2" x2="16" y2="6"></line><line x1="8" y1="2" x2="8" y2="6"></line><line x1="3" y1="10" x2="21" y2="10"></line></svg>
            ${dateLabel}
          </span>
          ${daysHtml}
          <span>Posted by ${escapeHtml(instructorNameJs)}</span>
        </div>
      </div>
      <button class="del-btn" type="button" title="Delete">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="3 6 5 6 21 6"></polyline><path d="M19 6l-1 14a2 2 0 0 1-2 2H8a2 2 0 0 1-2-2L5 6"></path><path d="M10 11v6"></path><path d="M14 11v6"></path><path d="M9 6V4a1 1 0 0 1 1-1h4a1 1 0 0 1 1 1v2"></path></svg>
      </button>
    `;
    return card;
  }

  activityForm.addEventListener('submit', async (e) => {
    e.preventDefault();
    formError.style.display = 'none';

    const title = document.getElementById('f-title').value.trim();
    const type = document.getElementById('f-type').value;
    const department = document.getElementById('f-department').value;
    const date = document.getElementById('f-date').value;
    const desc = document.getElementById('f-desc').value.trim();
    const yearLevel = TYPES_NEEDING_YEAR.includes(type) ? yearSelect.value : '';

    if (!title) {
      formError.textContent = 'Title is required.';
      formError.style.display = 'block';
      return;
    }

    if (TYPES_NEEDING_YEAR.includes(type) && !yearLevel) {
      formError.textContent = 'Please select a year level for this ' + type + '.';
      formError.style.display = 'block';
      return;
    }

    submitBtn.disabled = true;
    submitBtn.textContent = 'Posting...';

    try {
      const res = await fetch(window.location.href, {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({
          action: 'create',
          title, type, department,
          year_level: yearLevel,
          activity_date: date,
          description: desc
        })
      });
      const data = await res.json();

      if (!data.ok) {
        formError.textContent = (data.errors && data.errors[0]) || 'Something went wrong.';
        formError.style.display = 'block';
        return;
      }

      const emptyState = document.getElementById('emptyState');
      if (emptyState) emptyState.remove();

      const card = buildCard(data.id, title, type, department, date, desc, yearLevel);
      activityList.prepend(card);

      const activeChip = filterRow.querySelector('.filter-chip.active');
      if (activeChip && activeChip.dataset.dept !== '__ALL__' && activeChip.dataset.dept !== department) {
        card.style.display = 'none';
      }

      updateBell();
      closeModal();
    } catch (err) {
      formError.textContent = 'Network error. Please try again.';
      formError.style.display = 'block';
    } finally {
      submitBtn.disabled = false;
      submitBtn.textContent = 'Post Activity';
    }
  });

  /* ---------------- delete ---------------- */
  activityList.addEventListener('click', async (e) => {
    const btn = e.target.closest('.del-btn');
    if (!btn) return;
    const card = btn.closest('.activity-card');
    const id = card.dataset.id;
    if (!confirm('Delete this activity notification?')) return;

    btn.disabled = true;
    try {
      const res = await fetch(window.location.href, {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ action: 'delete', id })
      });
      const data = await res.json();
      if (data.ok) {
        card.remove();
        updateBell();
        if (!activityList.querySelector('.activity-card')) {
          activityList.innerHTML = `
            <div class="empty-state" id="emptyState">
              <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M3 11l18-5v12L3 14v-3z"></path><path d="M11.6 16.8a3 3 0 1 1-5.8-1.6"></path></svg>
              <div>No activities posted yet. Click "New Activity" to notify a department.</div>
            </div>`;
        }
      } else {
        alert('Could not delete this activity.');
        btn.disabled = false;
      }
    } catch (err) {
      alert('Network error. Please try again.');
      btn.disabled = false;
    }
  });

  /* ---------------- bell badge (upcoming within 7 days) ---------------- */
  function updateBell(){
    const bellBadge = document.getElementById('bellBadge');
    const cards = activityList.querySelectorAll('.activity-card');
    let count = 0;
    cards.forEach(card => {
      const tag = card.querySelector('.days-tag');
      if (tag && (tag.classList.contains('soon') || /In \d+ days|Due today|Due tomorrow/.test(tag.textContent))) {
        const text = tag.textContent;
        if (text === 'Due today' || text === 'Due tomorrow') { count++; return; }
        const m = text.match(/In (\d+) days/);
        if (m && parseInt(m[1], 10) <= 7) count++;
      }
    });
    if (!bellBadge) {
      if (count > 0) {
        const bellBtn = document.getElementById('bellBtn');
        const span = document.createElement('span');
        span.className = 'bell-badge';
        span.id = 'bellBadge';
        span.textContent = count;
        bellBtn.appendChild(span);
      }
      return;
    }
    if (count > 0) {
      bellBadge.textContent = count;
    } else {
      bellBadge.remove();
    }
  }
</script>
</body>
</html>