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
   Safe helpers (same pattern used across the admin pages)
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

function eduPhPrepare($conn, $sql, &$dbError)
{
    $stmt = mysqli_prepare($conn, $sql);
    if (!$stmt) {
        $dbError = 'Query failed: ' . mysqli_error($conn);
        return false;
    }
    return $stmt;
}

/* ---------------------------------------------------------------------
   Table 1: `activities` — the SAME table instructors post to (quizzes,
   exams, assignments, student-facing announcements). Admin can see and
   delete anything here, and can also post one directly.
--------------------------------------------------------------------- */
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

if (!$dbError) {
    $colCheck = mysqli_query($conn, "SHOW COLUMNS FROM activities LIKE 'year_level'");
    if ($colCheck && mysqli_num_rows($colCheck) === 0) {
        if (!mysqli_query($conn, "ALTER TABLE activities ADD COLUMN year_level ENUM('1st Year','2nd Year','3rd Year','4th Year') NULL AFTER department")) {
            $dbError = 'Could not add "year_level" column: ' . mysqli_error($conn);
        }
    }
}

/* ---------------------------------------------------------------------
   Table 2: `instructor_announcements` — admin -> instructor channel.
   target_type = 'all'  -> users_id is NULL, goes to every instructor.
   target_type = 'specific' -> users_id points at one dedicated instructor.
--------------------------------------------------------------------- */
eduPhEnsureTable($conn, 'instructor_announcements', "CREATE TABLE instructor_announcements (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    title VARCHAR(200) NOT NULL,
    message TEXT NULL,
    target_type ENUM('all','specific') NOT NULL DEFAULT 'all',
    users_id INT UNSIGNED NULL,
    posted_by VARCHAR(150) NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_ia_users (users_id)
)", $dbError);

$courses     = ['BSIT', 'BEED', 'BSCRIM', 'BSA', 'BSBA'];
$typeValues  = ['quiz', 'exam', 'assignment', 'announcement'];
$deptValues  = array_merge(['ALL'], $courses);
$yearLevels  = ['1st Year', '2nd Year', '3rd Year', '4th Year'];
$typesNeedingYearLevel = ['quiz', 'assignment'];

/* ---------------------------------------------------------------------
   Instructors list — powers the "dedicated instructor" picker
--------------------------------------------------------------------- */
$instructorsList = [];
if (!$dbError) {
    $r = mysqli_query($conn, "SELECT id, username, email FROM users WHERE role = 'instructor' ORDER BY username ASC");
    if ($r) {
        while ($row = mysqli_fetch_assoc($r)) { $instructorsList[] = $row; }
    } else {
        $dbError = 'Could not load instructors: ' . mysqli_error($conn);
    }
}
$instructorsListJson = json_encode(array_map(function ($i) {
    return ['id' => (int)$i['id'], 'username' => $i['username']];
}, $instructorsList), JSON_UNESCAPED_UNICODE);

/* ---------------------------------------------------------------------
   AJAX endpoint (this same file)
--------------------------------------------------------------------- */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && !$dbError) {
    header('Content-Type: application/json');
    $raw  = file_get_contents('php://input');
    $body = json_decode($raw, true);
    if (!is_array($body)) {
        $body = $_POST;
    }
    $action = $body['action'] ?? '';

    /* ------------------------- activities ------------------------- */
    if ($action === 'create_activity') {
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

        $postedBy = $adminName . ' (Admin)';
        $ajaxErr = null;
        $stmt = eduPhPrepare(
            $conn,
            "INSERT INTO activities (title, description, type, department, year_level, activity_date, posted_by)
             VALUES (?, ?, ?, ?, ?, ?, ?)",
            $ajaxErr
        );
        if (!$stmt) {
            echo json_encode(['ok' => false, 'errors' => [$ajaxErr]]);
            exit;
        }
        mysqli_stmt_bind_param($stmt, 'sssssss', $title, $desc, $type, $dept, $yearForDb, $dateForDb, $postedBy);
        $success = mysqli_stmt_execute($stmt);
        $newId   = mysqli_insert_id($conn);
        mysqli_stmt_close($stmt);

        if (!$success) {
            echo json_encode(['ok' => false, 'errors' => ['Could not save activity: ' . mysqli_error($conn)]]);
            exit;
        }
        echo json_encode(['ok' => true, 'id' => $newId, 'posted_by' => $postedBy]);
        exit;
    }

    if ($action === 'delete_activity') {
        $id = (int)($body['id'] ?? 0);
        if ($id <= 0) {
            echo json_encode(['ok' => false, 'errors' => ['Invalid id.']]);
            exit;
        }
        $stmt = mysqli_prepare($conn, "DELETE FROM activities WHERE id = ?");
        if (!$stmt) {
            echo json_encode(['ok' => false, 'errors' => ['Database error: ' . mysqli_error($conn)]]);
            exit;
        }
        mysqli_stmt_bind_param($stmt, 'i', $id);
        $success = mysqli_stmt_execute($stmt);
        mysqli_stmt_close($stmt);
        echo json_encode(['ok' => (bool)$success]);
        exit;
    }

    /* --------------------- instructor announcements --------------------- */
    if ($action === 'create_announcement') {
        $title   = trim((string)($body['title'] ?? ''));
        $message = trim((string)($body['message'] ?? ''));
        $targetType = (($body['target_type'] ?? 'all') === 'specific') ? 'specific' : 'all';
        $targetInstructorId = (int)($body['instructor_id'] ?? 0);

        $errors = [];
        if ($title === '' || mb_strlen($title) > 200) {
            $errors[] = 'Title is required (max 200 characters).';
        }

        $targetUsername = null;
        if ($targetType === 'specific') {
            if ($targetInstructorId <= 0) {
                $errors[] = 'Please choose an instructor.';
            } else {
                $ajaxErr = null;
                $chk = eduPhPrepare($conn, "SELECT id, username FROM users WHERE id = ? AND role = 'instructor' LIMIT 1", $ajaxErr);
                if (!$chk) {
                    echo json_encode(['ok' => false, 'errors' => [$ajaxErr]]);
                    exit;
                }
                mysqli_stmt_bind_param($chk, 'i', $targetInstructorId);
                mysqli_stmt_execute($chk);
                $foundRow = mysqli_stmt_get_result($chk)->fetch_assoc();
                mysqli_stmt_close($chk);

                if (!$foundRow) {
                    $errors[] = 'Selected instructor was not found.';
                } else {
                    $targetUsername = $foundRow['username'];
                }
            }
        }

        if ($errors) {
            echo json_encode(['ok' => false, 'errors' => $errors]);
            exit;
        }

        $usersIdForDb = ($targetType === 'specific') ? $targetInstructorId : null;
        $ajaxErr = null;
        $ins = eduPhPrepare(
            $conn,
            "INSERT INTO instructor_announcements (title, message, target_type, users_id, posted_by) VALUES (?, ?, ?, ?, ?)",
            $ajaxErr
        );
        if (!$ins) {
            echo json_encode(['ok' => false, 'errors' => [$ajaxErr]]);
            exit;
        }
        mysqli_stmt_bind_param($ins, 'sssis', $title, $message, $targetType, $usersIdForDb, $adminName);
        $success = mysqli_stmt_execute($ins);
        $newId   = mysqli_insert_id($conn);
        mysqli_stmt_close($ins);

        if (!$success) {
            echo json_encode(['ok' => false, 'errors' => ['Could not save announcement: ' . mysqli_error($conn)]]);
            exit;
        }

        echo json_encode([
            'ok' => true,
            'id' => $newId,
            'target_username' => $targetUsername,
        ]);
        exit;
    }

    if ($action === 'delete_announcement') {
        $id = (int)($body['id'] ?? 0);
        if ($id <= 0) {
            echo json_encode(['ok' => false, 'errors' => ['Invalid id.']]);
            exit;
        }
        $stmt = mysqli_prepare($conn, "DELETE FROM instructor_announcements WHERE id = ?");
        if (!$stmt) {
            echo json_encode(['ok' => false, 'errors' => ['Database error: ' . mysqli_error($conn)]]);
            exit;
        }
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
   Fetch data for the initial page render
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
$distinctPosters = count(array_unique(array_filter(array_column($activities, 'posted_by'))));

$announcements = [];
$broadcastCount = 0;
$dedicatedCount = 0;
if (!$dbError) {
    $result = mysqli_query(
        $conn,
        "SELECT ia.id, ia.title, ia.message, ia.target_type, ia.users_id, ia.posted_by, ia.created_at,
                u.username AS target_username
         FROM instructor_announcements ia
         LEFT JOIN users u ON u.id = ia.users_id
         ORDER BY ia.created_at DESC"
    );
    if ($result) {
        while ($row = mysqli_fetch_assoc($result)) {
            $announcements[] = $row;
            if ($row['target_type'] === 'all') { $broadcastCount++; } else { $dedicatedCount++; }
        }
    } else {
        $dbError = 'Could not read instructor announcements: ' . mysqli_error($conn);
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

function eduPhTimeAgo($createdAt)
{
    $ts = strtotime($createdAt);
    if (!$ts) return '';
    return date('M j, Y g:i A', $ts);
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Manage Activities — Edu-PH Admin</title>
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
  .topbar-right{display:flex;align-items:center;gap:14px;}
  .bell-btn{position:relative;width:40px;height:40px;border-radius:9px;border:1px solid var(--line);background:var(--paper);display:flex;align-items:center;justify-content:center;cursor:pointer;}
  .bell-btn svg{width:18px;height:18px;color:var(--ink);}
  .bell-badge{position:absolute;top:-5px;right:-5px;min-width:17px;height:17px;padding:0 4px;border-radius:9px;background:#B3261E;color:#fff;font-size:10.5px;font-weight:700;display:flex;align-items:center;justify-content:center;border:2px solid var(--paper);}
  .clock-box{display:flex;align-items:center;gap:12px;background:var(--bg);border:1px solid var(--line);border-radius:11px;padding:9px 16px;}
  .clock-dot{width:7px;height:7px;border-radius:50%;background:#16A34A;animation:pulse 1.6s ease-in-out infinite;flex-shrink:0;}
  @keyframes pulse{0%,100%{box-shadow:0 0 0 0 rgba(22,163,74,.5);}50%{box-shadow:0 0 0 5px rgba(22,163,74,0);}}
  .clock-text{line-height:1.3;}
  .clock-date{font-size:11.5px;color:var(--sub);font-weight:500;}
  .clock-time{font-family:'Space Grotesk',sans-serif;font-weight:700;font-size:15px;font-variant-numeric:tabular-nums;letter-spacing:.02em;}
  .clock-time .tick{display:inline-block;animation:tickfade .4s ease;}
  @keyframes tickfade{0%{opacity:.35;transform:translateY(-2px);}100%{opacity:1;transform:translateY(0);}}
  .content{padding:32px;}
  .content-head{margin-bottom:22px;}
  .content-head h1{font-family:'Space Grotesk',sans-serif;font-size:24px;font-weight:700;margin-bottom:6px;}
  .content-head p{color:var(--sub);font-size:14.5px;}
  .db-error{display:flex;gap:10px;align-items:flex-start;background:#FDEDEF;border:1px solid #F6C7CE;color:#B3261E;padding:13px 16px;border-radius:10px;font-size:13.5px;line-height:1.55;margin-bottom:24px;}
  .db-error svg{width:17px;height:17px;flex-shrink:0;margin-top:1px;}

  .tab-row{display:flex;gap:8px;margin-bottom:24px;border-bottom:1px solid var(--line);}
  .tab-btn{border:none;background:transparent;padding:12px 4px;margin-right:22px;font-family:'Inter',sans-serif;font-weight:600;font-size:14.5px;color:var(--sub);cursor:pointer;position:relative;}
  .tab-btn::after{content:'';position:absolute;left:0;right:0;bottom:-1px;height:2px;background:transparent;border-radius:2px;transition:background .15s ease;}
  .tab-btn.active{color:var(--teal-deep);}
  .tab-btn.active::after{background:var(--teal);}
  .tab-panel{display:none;}
  .tab-panel.active{display:block;}

  .stat-grid{display:grid;grid-template-columns:repeat(3, 1fr);gap:18px;margin-bottom:28px;}
  .stat-card{background:var(--paper);border:1px solid var(--line);border-radius:14px;padding:20px 22px;display:flex;flex-direction:column;gap:12px;}
  .stat-icon{width:36px;height:36px;border-radius:10px;display:flex;align-items:center;justify-content:center;}
  .stat-icon svg{width:18px;height:18px;}
  .stat-label{font-size:12px;font-weight:600;text-transform:uppercase;letter-spacing:.04em;color:var(--sub);}
  .stat-value{font-family:'Space Grotesk',sans-serif;font-size:27px;font-weight:700;}
  .stat-foot{font-size:12px;color:var(--sub);}
  @media (max-width: 780px){.stat-grid{grid-template-columns:1fr;}}

  .section-head{display:flex;align-items:flex-start;justify-content:space-between;gap:16px;margin-bottom:16px;flex-wrap:wrap;}
  .section-head-text p{color:var(--sub);font-size:13.5px;margin-top:2px;}
  .btn-primary{display:flex;align-items:center;gap:8px;background:var(--teal);color:#fff;border:none;border-radius:10px;padding:12px 18px;font-family:'Inter',sans-serif;font-weight:600;font-size:14px;cursor:pointer;transition:background .15s ease;white-space:nowrap;}
  .btn-primary:hover{background:var(--teal-dark);}
  .btn-primary svg{width:16px;height:16px;}

  .filter-row{display:flex;gap:8px;flex-wrap:wrap;margin-bottom:20px;}
  .filter-chip{border:1px solid var(--line);background:var(--paper);color:var(--sub);font-size:13px;font-weight:600;padding:8px 14px;border-radius:20px;cursor:pointer;transition:all .15s ease;white-space:nowrap;}
  .filter-chip:hover{background:var(--bg);}
  .filter-chip.active{background:var(--teal-deep);border-color:var(--teal-deep);color:#fff;}

  .activity-list{display:flex;flex-direction:column;gap:12px;}
  .activity-card{background:var(--paper);border:1px solid var(--line);border-radius:14px;padding:18px 20px;display:flex;gap:16px;align-items:flex-start;}
  .activity-card.urgent{border-color:#F3B7BE;background:#FFFBFB;}
  .a-icon{width:40px;height:40px;border-radius:10px;flex-shrink:0;display:flex;align-items:center;justify-content:center;}
  .a-icon svg{width:19px;height:19px;}
  .a-body{flex:1;min-width:0;}
  .a-top{display:flex;align-items:center;gap:10px;flex-wrap:wrap;margin-bottom:5px;}
  .a-title{font-family:'Space Grotesk',sans-serif;font-weight:700;font-size:15.5px;}
  .badge{font-size:11px;font-weight:700;text-transform:uppercase;letter-spacing:.03em;padding:3px 9px;border-radius:20px;white-space:nowrap;display:inline-block;}
  .year-badge{background:var(--bg);color:var(--teal-dark);border:1px solid var(--line);}
  .target-badge-all{background:#E4EEED;color:#0B5B54;}
  .target-badge-specific{background:#F1EBFC;color:#6D28D9;}
  .a-desc{font-size:13.5px;color:var(--sub);line-height:1.5;margin-bottom:8px;white-space:pre-wrap;}
  .a-meta{display:flex;align-items:center;gap:14px;flex-wrap:wrap;font-size:12.5px;color:var(--sub);}
  .a-meta span{display:flex;align-items:center;gap:5px;}
  .a-meta svg{width:13px;height:13px;}
  .days-tag{font-weight:700;}
  .days-tag.soon{color:#B3261E;}
  .del-btn{border:none;background:transparent;color:var(--sub);cursor:pointer;padding:6px;border-radius:8px;flex-shrink:0;transition:background .15s ease, color .15s ease;}
  .del-btn:hover{background:#FDEDEF;color:#B3261E;}
  .del-btn svg{width:16px;height:16px;}
  .empty-state{text-align:center;padding:60px 20px;color:var(--sub);background:var(--paper);border:1px dashed var(--line);border-radius:14px;}
  .empty-state svg{width:34px;height:34px;margin-bottom:10px;color:var(--line);}

  .modal-overlay{position:fixed;inset:0;background:rgba(4,47,43,.45);display:none;align-items:center;justify-content:center;z-index:200;padding:20px;}
  .modal-overlay.open{display:flex;}
  .modal{background:var(--paper);border-radius:16px;width:100%;max-width:480px;padding:26px;max-height:90vh;overflow-y:auto;}
  .modal h3{font-family:'Space Grotesk',sans-serif;font-size:18px;margin-bottom:4px;}
  .modal p.sub{color:var(--sub);font-size:13px;margin-bottom:20px;}
  .field{margin-bottom:16px;}
  .field label{display:block;font-size:12.5px;font-weight:600;color:var(--sub);margin-bottom:6px;}
  .field input, .field select, .field textarea{width:100%;border:1px solid var(--line);border-radius:9px;padding:10px 12px;font-family:'Inter',sans-serif;font-size:13.5px;color:var(--ink);background:var(--bg);}
  .field textarea{resize:vertical;min-height:70px;}
  .field-row{display:grid;grid-template-columns:1fr 1fr;gap:12px;}
  .form-error{background:#FDEDEF;border:1px solid #F6C7CE;color:#B3261E;padding:10px 12px;border-radius:9px;font-size:12.5px;margin-bottom:14px;display:none;}
  .modal-actions{display:flex;justify-content:flex-end;gap:10px;margin-top:6px;}
  .btn-ghost{border:1px solid var(--line);background:var(--paper);color:var(--ink);border-radius:10px;padding:11px 16px;font-weight:600;font-size:13.5px;cursor:pointer;}
  .btn-ghost:hover{background:var(--bg);}

  .target-toggle{display:flex;gap:8px;margin-bottom:14px;}
  .target-opt{flex:1;border:1px solid var(--line);background:var(--paper);border-radius:10px;padding:11px 12px;text-align:center;font-size:13px;font-weight:600;color:var(--sub);cursor:pointer;transition:all .15s ease;}
  .target-opt.selected{background:var(--teal-deep);border-color:var(--teal-deep);color:#fff;}

  footer.page-footer{padding:20px 32px 32px;font-size:12.5px;color:var(--sub);display:flex;justify-content:space-between;}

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
    <a href="manage-activities.php" class="nav-item active">
      <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"></path><path d="M14 2v6h6"></path><path d="M9 13h6"></path><path d="M9 17h6"></path></svg>
      <span class="nav-label">Manage Activities</span>
    </a>
    <a href="grades.php" class="nav-item">
      <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M22 10v6M2 10l10-5 10 5-10 5-10-5Z"></path><path d="M6 12v5c0 1.5 2.7 3 6 3s6-1.5 6-3v-5"></path></svg>
      <span class="nav-label">Grades</span>
    </a>
    <a href="attendance.php" class="nav-item">
      <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="4" width="18" height="18" rx="2"></rect><line x1="16" y1="2" x2="16" y2="6"></line><line x1="8" y1="2" x2="8" y2="6"></line><line x1="3" y1="10" x2="21" y2="10"></line></svg>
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
        <div class="page-title">Manage Activities</div>
        <div class="page-sub">Oversee what instructors post, and message instructors directly</div>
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
      <h1>Manage Activities</h1>
      <p>Review and manage what instructors post to students, or send an announcement to every instructor — or one dedicated instructor.</p>
    </div>

    <?php if ($dbError): ?>
      <div class="db-error">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"></circle><line x1="12" y1="8" x2="12" y2="12"></line><line x1="12" y1="16" x2="12.01" y2="16"></line></svg>
        <span><?php echo htmlspecialchars($dbError); ?></span>
      </div>
    <?php endif; ?>

    <div class="tab-row">
      <button class="tab-btn active" data-tab="activities" type="button">Student Activities</button>
      <button class="tab-btn" data-tab="announcements" type="button">Instructor Announcements</button>
    </div>

    <!-- =================== TAB 1: STUDENT ACTIVITIES =================== -->
    <div class="tab-panel active" id="tabActivities">

      <div class="stat-grid">
        <div class="stat-card">
          <div class="stat-icon" style="background:#E6F6F4;color:#0f766e;">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"></path><path d="M14 2v6h6"></path></svg>
          </div>
          <div class="stat-label">Total Activities</div>
          <div class="stat-value" id="statTotalActivities"><?php echo number_format(count($activities)); ?></div>
          <div class="stat-foot">Across all instructors</div>
        </div>
        <div class="stat-card">
          <div class="stat-icon" style="background:#FBEAE9;color:#B3261E;">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M6 8a6 6 0 0 1 12 0c0 7 3 9 3 9H3s3-2 3-9"></path><path d="M10.3 21a1.94 1.94 0 0 0 3.4 0"></path></svg>
          </div>
          <div class="stat-label">Upcoming (7 days)</div>
          <div class="stat-value"><?php echo number_format($upcomingCount); ?></div>
          <div class="stat-foot">Due dates coming up soon</div>
        </div>
        <div class="stat-card">
          <div class="stat-icon" style="background:#F1EBFC;color:#6D28D9;">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M20 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2"></path><circle cx="12" cy="7" r="4"></circle></svg>
          </div>
          <div class="stat-label">Instructors Posting</div>
          <div class="stat-value"><?php echo number_format($distinctPosters); ?></div>
          <div class="stat-foot">Distinct posters on record</div>
        </div>
      </div>

      <div class="section-head">
        <div class="section-head-text">
          <h2 style="font-family:'Space Grotesk',sans-serif;font-size:17px;font-weight:700;">All posted activities</h2>
          <p>Quizzes, exams, assignments, and student-facing announcements from every instructor.</p>
        </div>
        <button class="btn-primary" id="openActivityModalBtn" type="button">
          <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><line x1="12" y1="5" x2="12" y2="19"></line><line x1="5" y1="12" x2="19" y2="12"></line></svg>
          New Activity
        </button>
      </div>

      <div class="filter-row" id="filterRow">
        <button class="filter-chip active" data-dept="__ALL__" type="button">All</button>
        <?php foreach ($courseMeta as $key => $meta): ?>
          <button class="filter-chip" data-dept="<?php echo htmlspecialchars($key); ?>" type="button"><?php echo htmlspecialchars($key === 'ALL' ? 'General (All)' : $key); ?></button>
        <?php endforeach; ?>
      </div>

      <div class="activity-list" id="activityList">
        <?php if (!$dbError && empty($activities)): ?>
          <div class="empty-state" id="emptyActivityState">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M3 11l18-5v12L3 14v-3z"></path><path d="M11.6 16.8a3 3 0 1 1-5.8-1.6"></path></svg>
            <div>No activities posted yet.</div>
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
          <button class="del-btn activity-del-btn" type="button" title="Delete">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="3 6 5 6 21 6"></polyline><path d="M19 6l-1 14a2 2 0 0 1-2 2H8a2 2 0 0 1-2-2L5 6"></path><path d="M10 11v6"></path><path d="M14 11v6"></path><path d="M9 6V4a1 1 0 0 1 1-1h4a1 1 0 0 1 1 1v2"></path></svg>
          </button>
        </div>
        <?php endforeach; ?>
      </div>
    </div>

    <!-- =================== TAB 2: INSTRUCTOR ANNOUNCEMENTS =================== -->
    <div class="tab-panel" id="tabAnnouncements">

      <div class="stat-grid">
        <div class="stat-card">
          <div class="stat-icon" style="background:#E6F6F4;color:#0f766e;">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M20 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2"></path><circle cx="12" cy="7" r="4"></circle></svg>
          </div>
          <div class="stat-label">Instructors</div>
          <div class="stat-value"><?php echo number_format(count($instructorsList)); ?></div>
          <div class="stat-foot">Can be messaged individually</div>
        </div>
        <div class="stat-card">
          <div class="stat-icon" style="background:#E4EEED;color:#0B5B54;">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M3 11l18-5v12L3 14v-3z"></path><path d="M11.6 16.8a3 3 0 1 1-5.8-1.6"></path></svg>
          </div>
          <div class="stat-label">Broadcast to All</div>
          <div class="stat-value" id="statBroadcastCount"><?php echo number_format($broadcastCount); ?></div>
          <div class="stat-foot">Sent to every instructor</div>
        </div>
        <div class="stat-card">
          <div class="stat-icon" style="background:#F1EBFC;color:#6D28D9;">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="8" r="4"></circle><path d="M4 20c0-4 3.6-6 8-6s8 2 8 6"></path></svg>
          </div>
          <div class="stat-label">Dedicated</div>
          <div class="stat-value" id="statDedicatedCount"><?php echo number_format($dedicatedCount); ?></div>
          <div class="stat-foot">Sent to one specific instructor</div>
        </div>
      </div>

      <div class="section-head">
        <div class="section-head-text">
          <h2 style="font-family:'Space Grotesk',sans-serif;font-size:17px;font-weight:700;">Announcements to instructors</h2>
          <p>Message every instructor at once, or pick one dedicated instructor.</p>
        </div>
        <button class="btn-primary" id="openAnnouncementModalBtn" type="button">
          <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><line x1="12" y1="5" x2="12" y2="19"></line><line x1="5" y1="12" x2="19" y2="12"></line></svg>
          New Announcement
        </button>
      </div>

      <div class="activity-list" id="announcementList">
        <?php if (!$dbError && empty($announcements)): ?>
          <div class="empty-state" id="emptyAnnouncementState">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M3 11l18-5v12L3 14v-3z"></path><path d="M11.6 16.8a3 3 0 1 1-5.8-1.6"></path></svg>
            <div>No announcements sent yet. Click "New Announcement" to message instructors.</div>
          </div>
        <?php endif; ?>

        <?php foreach ($announcements as $an): ?>
        <div class="activity-card" data-id="<?php echo (int)$an['id']; ?>">
          <div class="a-icon" style="background:<?php echo $an['target_type'] === 'all' ? '#E4EEED' : '#F1EBFC'; ?>;color:<?php echo $an['target_type'] === 'all' ? '#0B5B54' : '#6D28D9'; ?>;">
            <?php if ($an['target_type'] === 'all'): ?>
              <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M3 11l18-5v12L3 14v-3z"></path><path d="M11.6 16.8a3 3 0 1 1-5.8-1.6"></path></svg>
            <?php else: ?>
              <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="8" r="4"></circle><path d="M4 20c0-4 3.6-6 8-6s8 2 8 6"></path></svg>
            <?php endif; ?>
          </div>
          <div class="a-body">
            <div class="a-top">
              <span class="a-title"><?php echo htmlspecialchars($an['title']); ?></span>
              <?php if ($an['target_type'] === 'all'): ?>
                <span class="badge target-badge-all">All Instructors</span>
              <?php else: ?>
                <span class="badge target-badge-specific"><?php echo htmlspecialchars($an['target_username'] ?? 'Instructor'); ?></span>
              <?php endif; ?>
            </div>
            <?php if (!empty($an['message'])): ?>
              <div class="a-desc"><?php echo nl2br(htmlspecialchars($an['message'])); ?></div>
            <?php endif; ?>
            <div class="a-meta">
              <span>
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="4" width="18" height="18" rx="2"></rect><line x1="16" y1="2" x2="16" y2="6"></line><line x1="8" y1="2" x2="8" y2="6"></line><line x1="3" y1="10" x2="21" y2="10"></line></svg>
                <?php echo eduPhTimeAgo($an['created_at']); ?>
              </span>
              <span>Sent by <?php echo htmlspecialchars($an['posted_by'] ?: 'Admin'); ?></span>
            </div>
          </div>
          <button class="del-btn announcement-del-btn" type="button" title="Delete">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="3 6 5 6 21 6"></polyline><path d="M19 6l-1 14a2 2 0 0 1-2 2H8a2 2 0 0 1-2-2L5 6"></path><path d="M10 11v6"></path><path d="M14 11v6"></path><path d="M9 6V4a1 1 0 0 1 1-1h4a1 1 0 0 1 1 1v2"></path></svg>
          </button>
        </div>
        <?php endforeach; ?>
      </div>
    </div>
  </div>

  <footer class="page-footer">
    <span>&copy; 2026 Edu-PH</span>
    <span>Admin Portal v1.0</span>
  </footer>
</div>

<!-- New Activity Modal -->
<div class="modal-overlay" id="activityModalOverlay">
  <div class="modal">
    <h3>New Activity</h3>
    <p class="sub">Posted on the students' side, same as an instructor's post.</p>
    <div class="form-error" id="activityFormError"></div>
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
        <button type="button" class="btn-ghost" id="cancelActivityModalBtn">Cancel</button>
        <button type="submit" class="btn-primary" id="activitySubmitBtn">Post Activity</button>
      </div>
    </form>
  </div>
</div>

<!-- New Announcement Modal -->
<div class="modal-overlay" id="announcementModalOverlay">
  <div class="modal">
    <h3>New Announcement</h3>
    <p class="sub">Send a message to every instructor, or pick one dedicated instructor.</p>
    <div class="form-error" id="announcementFormError"></div>
    <form id="announcementForm">
      <div class="field">
        <label for="an-title">Title</label>
        <input type="text" id="an-title" maxlength="200" placeholder="e.g. Grade submission deadline moved" required>
      </div>
      <div class="field">
        <label>Send to</label>
        <div class="target-toggle">
          <div class="target-opt selected" id="targetAllOpt" data-target="all">All Instructors</div>
          <div class="target-opt" id="targetSpecificOpt" data-target="specific">Dedicated Instructor</div>
        </div>
      </div>
      <div class="field" id="instructorPickField" style="display:none;">
        <label for="an-instructor">Instructor</label>
        <select id="an-instructor">
          <option value="">Select an instructor…</option>
          <?php foreach ($instructorsList as $ins): ?>
            <option value="<?php echo (int)$ins['id']; ?>"><?php echo htmlspecialchars($ins['username']); ?></option>
          <?php endforeach; ?>
        </select>
      </div>
      <div class="field">
        <label for="an-message">Message (optional)</label>
        <textarea id="an-message" placeholder="Details the instructor(s) should know..."></textarea>
      </div>
      <div class="modal-actions">
        <button type="button" class="btn-ghost" id="cancelAnnouncementModalBtn">Cancel</button>
        <button type="submit" class="btn-primary" id="announcementSubmitBtn">Send Announcement</button>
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

  function escapeHtml(str){
    const div = document.createElement('div');
    div.textContent = str == null ? '' : str;
    return div.innerHTML;
  }

  /* ---------------- tabs ---------------- */
  const tabBtns = document.querySelectorAll('.tab-btn');
  const tabPanels = document.querySelectorAll('.tab-panel');
  tabBtns.forEach(btn => {
    btn.addEventListener('click', () => {
      tabBtns.forEach(b => b.classList.remove('active'));
      tabPanels.forEach(p => p.classList.remove('active'));
      btn.classList.add('active');
      document.getElementById('tab' + btn.dataset.tab.charAt(0).toUpperCase() + btn.dataset.tab.slice(1)).classList.add('active');
    });
  });

  /* ================= STUDENT ACTIVITIES TAB ================= */
  const filterRow = document.getElementById('filterRow');
  const activityList = document.getElementById('activityList');
  filterRow.addEventListener('click', (e) => {
    const btn = e.target.closest('.filter-chip');
    if (!btn) return;
    filterRow.querySelectorAll('.filter-chip').forEach(c => c.classList.remove('active'));
    btn.classList.add('active');
    const dept = btn.dataset.dept;
    activityList.querySelectorAll('.activity-card').forEach(card => {
      const cardDept = card.dataset.dept;
      const show = dept === '__ALL__' || cardDept === dept;
      card.style.display = show ? 'flex' : 'none';
    });
  });

  const activityModalOverlay = document.getElementById('activityModalOverlay');
  const openActivityModalBtn = document.getElementById('openActivityModalBtn');
  const cancelActivityModalBtn = document.getElementById('cancelActivityModalBtn');
  const activityForm = document.getElementById('activityForm');
  const activityFormError = document.getElementById('activityFormError');
  const activitySubmitBtn = document.getElementById('activitySubmitBtn');
  const typeSelect = document.getElementById('f-type');
  const yearLevelField = document.getElementById('yearLevelField');
  const yearSelect = document.getElementById('f-year');
  const TYPES_NEEDING_YEAR = ['quiz', 'assignment'];

  function syncYearLevelField(){
    const needsYear = TYPES_NEEDING_YEAR.includes(typeSelect.value);
    yearLevelField.style.display = needsYear ? 'block' : 'none';
    if (!needsYear) yearSelect.value = '';
  }
  typeSelect.addEventListener('change', syncYearLevelField);

  function openActivityModal(){
    activityModalOverlay.classList.add('open');
    activityFormError.style.display = 'none';
    activityForm.reset();
    syncYearLevelField();
  }
  function closeActivityModal(){ activityModalOverlay.classList.remove('open'); }
  openActivityModalBtn.addEventListener('click', openActivityModal);
  cancelActivityModalBtn.addEventListener('click', closeActivityModal);
  activityModalOverlay.addEventListener('click', (e) => { if (e.target === activityModalOverlay) closeActivityModal(); });

  const typeMetaJs = <?php echo json_encode($typeMeta); ?>;
  const courseMetaJs = <?php echo json_encode($courseMeta); ?>;
  const typeIcons = {
    quiz: '<path d="M9 11l3 3L22 4"></path><path d="M21 12v7a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h11"></path>',
    exam: '<path d="M12 9v4"></path><path d="M12 17h.01"></path><path d="M10.29 3.86 1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0Z"></path>',
    assignment: '<path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"></path><path d="M14 2v6h6"></path><path d="M9 13h6"></path><path d="M9 17h6"></path>',
    announcement: '<path d="M3 11l18-5v12L3 14v-3z"></path><path d="M11.6 16.8a3 3 0 1 1-5.8-1.6"></path>'
  };

  function daysLeftLabel(dateStr){
    if (!dateStr) return null;
    const today = new Date();
    today.setHours(0,0,0,0);
    const due = new Date(dateStr + 'T00:00:00');
    return Math.round((due - today) / 86400000);
  }

  function buildActivityCard(id, title, type, department, dateStr, desc, yearLevel, postedBy){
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
          <span>Posted by ${escapeHtml(postedBy)}</span>
        </div>
      </div>
      <button class="del-btn activity-del-btn" type="button" title="Delete">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="3 6 5 6 21 6"></polyline><path d="M19 6l-1 14a2 2 0 0 1-2 2H8a2 2 0 0 1-2-2L5 6"></path><path d="M10 11v6"></path><path d="M14 11v6"></path><path d="M9 6V4a1 1 0 0 1 1-1h4a1 1 0 0 1 1 1v2"></path></svg>
      </button>
    `;
    return card;
  }

  activityForm.addEventListener('submit', async (e) => {
    e.preventDefault();
    activityFormError.style.display = 'none';

    const title = document.getElementById('f-title').value.trim();
    const type = document.getElementById('f-type').value;
    const department = document.getElementById('f-department').value;
    const date = document.getElementById('f-date').value;
    const desc = document.getElementById('f-desc').value.trim();
    const yearLevel = TYPES_NEEDING_YEAR.includes(type) ? yearSelect.value : '';

    if (!title) {
      activityFormError.textContent = 'Title is required.';
      activityFormError.style.display = 'block';
      return;
    }
    if (TYPES_NEEDING_YEAR.includes(type) && !yearLevel) {
      activityFormError.textContent = 'Please select a year level for this ' + type + '.';
      activityFormError.style.display = 'block';
      return;
    }

    activitySubmitBtn.disabled = true;
    activitySubmitBtn.textContent = 'Posting...';

    try {
      const res = await fetch(window.location.href, {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ action: 'create_activity', title, type, department, year_level: yearLevel, activity_date: date, description: desc })
      });
      const data = await res.json();
      if (!data.ok) {
        activityFormError.textContent = (data.errors && data.errors[0]) || 'Something went wrong.';
        activityFormError.style.display = 'block';
        return;
      }

      const emptyState = document.getElementById('emptyActivityState');
      if (emptyState) emptyState.remove();

      const card = buildActivityCard(data.id, title, type, department, date, desc, yearLevel, data.posted_by);
      activityList.prepend(card);

      const activeChip = filterRow.querySelector('.filter-chip.active');
      if (activeChip && activeChip.dataset.dept !== '__ALL__' && activeChip.dataset.dept !== department) {
        card.style.display = 'none';
      }

      const totalEl = document.getElementById('statTotalActivities');
      totalEl.textContent = (parseInt(totalEl.textContent.replace(/,/g,''), 10) || 0) + 1;

      closeActivityModal();
    } catch (err) {
      activityFormError.textContent = 'Network error. Please try again.';
      activityFormError.style.display = 'block';
    } finally {
      activitySubmitBtn.disabled = false;
      activitySubmitBtn.textContent = 'Post Activity';
    }
  });

  activityList.addEventListener('click', async (e) => {
    const btn = e.target.closest('.activity-del-btn');
    if (!btn) return;
    const card = btn.closest('.activity-card');
    const id = card.dataset.id;
    if (!confirm('Delete this activity?')) return;
    btn.disabled = true;
    try {
      const res = await fetch(window.location.href, {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ action: 'delete_activity', id })
      });
      const data = await res.json();
      if (data.ok) {
        card.remove();
        const totalEl = document.getElementById('statTotalActivities');
        totalEl.textContent = Math.max(0, (parseInt(totalEl.textContent.replace(/,/g,''), 10) || 1) - 1);
        if (!activityList.querySelector('.activity-card')) {
          activityList.innerHTML = `
            <div class="empty-state" id="emptyActivityState">
              <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M3 11l18-5v12L3 14v-3z"></path><path d="M11.6 16.8a3 3 0 1 1-5.8-1.6"></path></svg>
              <div>No activities posted yet.</div>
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

  /* ================= INSTRUCTOR ANNOUNCEMENTS TAB ================= */
  const announcementModalOverlay = document.getElementById('announcementModalOverlay');
  const openAnnouncementModalBtn = document.getElementById('openAnnouncementModalBtn');
  const cancelAnnouncementModalBtn = document.getElementById('cancelAnnouncementModalBtn');
  const announcementForm = document.getElementById('announcementForm');
  const announcementFormError = document.getElementById('announcementFormError');
  const announcementSubmitBtn = document.getElementById('announcementSubmitBtn');
  const announcementList = document.getElementById('announcementList');
  const targetAllOpt = document.getElementById('targetAllOpt');
  const targetSpecificOpt = document.getElementById('targetSpecificOpt');
  const instructorPickField = document.getElementById('instructorPickField');
  const instructorSelect = document.getElementById('an-instructor');
  let currentTarget = 'all';

  function setTarget(target){
    currentTarget = target;
    targetAllOpt.classList.toggle('selected', target === 'all');
    targetSpecificOpt.classList.toggle('selected', target === 'specific');
    instructorPickField.style.display = target === 'specific' ? 'block' : 'none';
  }
  targetAllOpt.addEventListener('click', () => setTarget('all'));
  targetSpecificOpt.addEventListener('click', () => setTarget('specific'));

  function openAnnouncementModal(){
    announcementModalOverlay.classList.add('open');
    announcementFormError.style.display = 'none';
    announcementForm.reset();
    setTarget('all');
  }
  function closeAnnouncementModal(){ announcementModalOverlay.classList.remove('open'); }
  openAnnouncementModalBtn.addEventListener('click', openAnnouncementModal);
  cancelAnnouncementModalBtn.addEventListener('click', closeAnnouncementModal);
  announcementModalOverlay.addEventListener('click', (e) => { if (e.target === announcementModalOverlay) closeAnnouncementModal(); });

  function buildAnnouncementCard(id, title, message, targetType, targetUsername, postedBy){
    const isAll = targetType === 'all';
    const iconPath = isAll
      ? '<path d="M3 11l18-5v12L3 14v-3z"></path><path d="M11.6 16.8a3 3 0 1 1-5.8-1.6"></path>'
      : '<circle cx="12" cy="8" r="4"></circle><path d="M4 20c0-4 3.6-6 8-6s8 2 8 6"></path>';
    const iconBg = isAll ? '#E4EEED' : '#F1EBFC';
    const iconColor = isAll ? '#0B5B54' : '#6D28D9';
    const targetBadge = isAll
      ? '<span class="badge target-badge-all">All Instructors</span>'
      : '<span class="badge target-badge-specific">' + escapeHtml(targetUsername || 'Instructor') + '</span>';
    const now = new Date();
    const nowLabel = now.toLocaleString('en-US', { month: 'short', day: 'numeric', year: 'numeric', hour: 'numeric', minute: '2-digit' });

    const card = document.createElement('div');
    card.className = 'activity-card';
    card.dataset.id = id;
    card.innerHTML = `
      <div class="a-icon" style="background:${iconBg};color:${iconColor};">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">${iconPath}</svg>
      </div>
      <div class="a-body">
        <div class="a-top">
          <span class="a-title">${escapeHtml(title)}</span>
          ${targetBadge}
        </div>
        ${message ? '<div class="a-desc">' + escapeHtml(message).replace(/\n/g, '<br>') + '</div>' : ''}
        <div class="a-meta">
          <span>
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="4" width="18" height="18" rx="2"></rect><line x1="16" y1="2" x2="16" y2="6"></line><line x1="8" y1="2" x2="8" y2="6"></line><line x1="3" y1="10" x2="21" y2="10"></line></svg>
            ${nowLabel}
          </span>
          <span>Sent by ${escapeHtml(postedBy)}</span>
        </div>
      </div>
      <button class="del-btn announcement-del-btn" type="button" title="Delete">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="3 6 5 6 21 6"></polyline><path d="M19 6l-1 14a2 2 0 0 1-2 2H8a2 2 0 0 1-2-2L5 6"></path><path d="M10 11v6"></path><path d="M14 11v6"></path><path d="M9 6V4a1 1 0 0 1 1-1h4a1 1 0 0 1 1 1v2"></path></svg>
      </button>
    `;
    return card;
  }

  announcementForm.addEventListener('submit', async (e) => {
    e.preventDefault();
    announcementFormError.style.display = 'none';

    const title = document.getElementById('an-title').value.trim();
    const message = document.getElementById('an-message').value.trim();
    const instructorId = instructorSelect.value;

    if (!title) {
      announcementFormError.textContent = 'Title is required.';
      announcementFormError.style.display = 'block';
      return;
    }
    if (currentTarget === 'specific' && !instructorId) {
      announcementFormError.textContent = 'Please choose an instructor.';
      announcementFormError.style.display = 'block';
      return;
    }

    announcementSubmitBtn.disabled = true;
    announcementSubmitBtn.textContent = 'Sending...';

    try {
      const res = await fetch(window.location.href, {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({
          action: 'create_announcement',
          title, message,
          target_type: currentTarget,
          instructor_id: currentTarget === 'specific' ? instructorId : null
        })
      });
      const data = await res.json();
      if (!data.ok) {
        announcementFormError.textContent = (data.errors && data.errors[0]) || 'Something went wrong.';
        announcementFormError.style.display = 'block';
        return;
      }

      const emptyState = document.getElementById('emptyAnnouncementState');
      if (emptyState) emptyState.remove();

      const postedByLabel = <?php echo json_encode($adminName); ?>;
      const card = buildAnnouncementCard(data.id, title, message, currentTarget, data.target_username, postedByLabel);
      announcementList.prepend(card);

      const statId = currentTarget === 'all' ? 'statBroadcastCount' : 'statDedicatedCount';
      const statEl = document.getElementById(statId);
      statEl.textContent = (parseInt(statEl.textContent.replace(/,/g,''), 10) || 0) + 1;

      closeAnnouncementModal();
    } catch (err) {
      announcementFormError.textContent = 'Network error. Please try again.';
      announcementFormError.style.display = 'block';
    } finally {
      announcementSubmitBtn.disabled = false;
      announcementSubmitBtn.textContent = 'Send Announcement';
    }
  });

  announcementList.addEventListener('click', async (e) => {
    const btn = e.target.closest('.announcement-del-btn');
    if (!btn) return;
    const card = btn.closest('.activity-card');
    const id = card.dataset.id;
    if (!confirm('Delete this announcement?')) return;
    btn.disabled = true;
    try {
      const res = await fetch(window.location.href, {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ action: 'delete_announcement', id })
      });
      const data = await res.json();
      if (data.ok) {
        card.remove();
        if (!announcementList.querySelector('.activity-card')) {
          announcementList.innerHTML = `
            <div class="empty-state" id="emptyAnnouncementState">
              <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M3 11l18-5v12L3 14v-3z"></path><path d="M11.6 16.8a3 3 0 1 1-5.8-1.6"></path></svg>
              <div>No announcements sent yet. Click "New Announcement" to message instructors.</div>
            </div>`;
        }
      } else {
        alert('Could not delete this announcement.');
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