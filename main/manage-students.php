<?php
session_start();
require_once __DIR__ . '/../db.php';
if (empty($_SESSION['instructor_id'])) {
    header('Location: ../auth/login.php');
    exit;
}

$instructorId   = (int)$_SESSION['instructor_id'];
$instructorName = $_SESSION['instructor_name'] ?? 'Instructor';

/**
 * Null-safe htmlspecialchars wrapper.
 * Prevents PHP 8.1+ deprecation warnings ("Passing null to parameter #1
 * ($string) of type string is deprecated") when a DB column comes back NULL.
 */
function h($value) {
    return htmlspecialchars((string)($value ?? ''), ENT_QUOTES, 'UTF-8');
}

/**
 * Escapes LIKE wildcard characters (% _ \) in user search input so that
 * a search term containing them is treated literally instead of as a
 * SQL wildcard.
 */
function escapeLike($value) {
    return str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $value);
}

function ordinalYear($n) {
    $n = (int)$n;
    if ($n <= 0) return '—';
    $map = [1 => '1st Year', 2 => '2nd Year', 3 => '3rd Year', 4 => '4th Year', 5 => '5th Year'];
    return $map[$n] ?? $n . 'th Year';
}

function statusMeta($status) {
    $status = strtolower(trim((string)$status));
    if ($status === 'active') {
        return ['label' => 'Active', 'color' => '#0F8B6C', 'tint' => '#E6F6F1'];
    }
    if ($status === 'drop' || $status === 'dropped') {
        return ['label' => 'Dropped', 'color' => '#B3261E', 'tint' => '#FBEAE9'];
    }
    return ['label' => ucfirst($status ?: 'Unknown'), 'color' => '#6C7597', 'tint' => '#EEF0F7'];
}

/**
 * instructor_students is the single source of truth for "which students
 * belong to which instructor". It is owned by the admin side
 * (manage-instructors.php / attendance.php bootstrap it too), so we just
 * make sure it exists here as well — this page must never hard-fail on a
 * fresh database just because it happened to load before the admin pages.
 */
function ensureInstructorStudentsTable($conn) {
    mysqli_query($conn, "CREATE TABLE IF NOT EXISTS instructor_students (
        id INT AUTO_INCREMENT PRIMARY KEY,
        users_id INT NOT NULL,
        student_id INT NOT NULL,
        assigned_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        INDEX idx_is_instructor (users_id),
        INDEX idx_is_student (student_id),
        UNIQUE KEY uq_instructor_student (users_id, student_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
}
ensureInstructorStudentsTable($conn);

/**
 * Only returns students the admin has assigned to this instructor via the
 * instructor_students table. This matches attendance-record.php and the
 * admin's attendance.php exactly — one assignment table, used everywhere.
 * Students not yet assigned by admin never show up here.
 */
function fetchStudents($conn, $instructorId, $q = '') {
    $rows = [];
    $checkTable = mysqli_query($conn, "SHOW TABLES LIKE 'students'");
    if (!$checkTable || mysqli_num_rows($checkTable) === 0) {
        return ['rows' => $rows, 'error' => 'The "students" table has not been created yet.'];
    }
    $checkJoin = mysqli_query($conn, "SHOW TABLES LIKE 'instructor_students'");
    if (!$checkJoin || mysqli_num_rows($checkJoin) === 0) {
        return ['rows' => $rows, 'error' => 'The "instructor_students" table has not been created yet.'];
    }

    $sql = "SELECT s.id, s.first_name, s.middle_name, s.last_name, s.suffix, s.age, s.course, s.yearlevel, s.status, s.created_at
            FROM students s
            INNER JOIN instructor_students isx ON isx.student_id = s.id
            WHERE isx.users_id = ?";
    $params = [$instructorId];
    $types = 'i';

    $q = trim($q);
    if ($q !== '') {
        $sql .= " AND (s.first_name LIKE ? ESCAPE '\\\\' OR s.middle_name LIKE ? ESCAPE '\\\\' OR s.last_name LIKE ? ESCAPE '\\\\' OR s.course LIKE ? ESCAPE '\\\\'
                  OR CONCAT(s.first_name, ' ', s.last_name) LIKE ? ESCAPE '\\\\' OR CONCAT(s.last_name, ' ', s.first_name) LIKE ? ESCAPE '\\\\')";
        $like = '%' . escapeLike($q) . '%';
        $params = array_merge($params, [$like, $like, $like, $like, $like, $like]);
        $types .= str_repeat('s', 6);
    }

    $sql .= " ORDER BY s.last_name ASC, s.first_name ASC, s.middle_name ASC";

    $stmt = mysqli_prepare($conn, $sql);
    if (!$stmt) {
        return ['rows' => $rows, 'error' => 'Could not read student records: ' . mysqli_error($conn)];
    }
    mysqli_stmt_bind_param($stmt, $types, ...$params);
    if (!mysqli_stmt_execute($stmt)) {
        return ['rows' => $rows, 'error' => 'Could not read student records: ' . mysqli_stmt_error($stmt)];
    }
    $result = mysqli_stmt_get_result($stmt);
    if ($result) {
        while ($row = mysqli_fetch_assoc($result)) {
            $rows[] = $row;
        }
    }
    mysqli_stmt_close($stmt);

    return ['rows' => $rows, 'error' => null];
}

function renderRows($rows) {
    if (empty($rows)) {
        echo '<tr class="empty-row"><td colspan="10">No students found.</td></tr>';
        return;
    }
    $i = 1;
    foreach ($rows as $r) {
        $st = statusMeta($r['status'] ?? '');
        $suffix = trim((string)($r['suffix'] ?? ''));
        $registered = !empty($r['created_at']) ? date('M j, Y', strtotime($r['created_at'])) : '—';
        echo '<tr>';
        echo '<td class="col-num">' . $i . '</td>';
        echo '<td class="col-name">' . h($r['last_name']) . '</td>';
        echo '<td class="col-name">' . h($r['first_name']) . '</td>';
        echo '<td class="col-name">' . h($r['middle_name']) . '</td>';
        echo '<td>' . ($suffix !== '' && $suffix !== '0' ? h($suffix) : '<span class="muted">—</span>') . '</td>';
        echo '<td>' . h($r['age']) . '</td>';
        echo '<td>' . h(ordinalYear($r['yearlevel'] ?? 0)) . '</td>';
        echo '<td><span class="course-pill">' . h($r['course']) . '</span></td>';
        echo '<td><span class="status-badge" style="background:' . $st['tint'] . ';color:' . $st['color'] . ';">' . h($st['label']) . '</span></td>';
        echo '<td class="muted">' . h($registered) . '</td>';
        echo '</tr>';
        $i++;
    }
}

if (isset($_GET['ajax'])) {
    header('Content-Type: text/html; charset=utf-8');
    $q = isset($_GET['q']) ? $_GET['q'] : '';
    $data = fetchStudents($conn, $instructorId, $q);
    if ($data['error']) {
        echo '<tr class="empty-row"><td colspan="10">' . h($data['error']) . '</td></tr>';
        echo '<!--COUNT:0-->';
        exit;
    }
    renderRows($data['rows']);
    echo '<!--COUNT:' . count($data['rows']) . '-->';
    exit;
}

$data = fetchStudents($conn, $instructorId, '');
$students = $data['rows'];
$dbError = $data['error'];
$totalCount = count($students);
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Manage Students — Edu-PH</title>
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
  .nav-label{
    opacity:1;transition:opacity .18s ease;
  }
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
  .hamburger .bars{
    width:18px;height:13px;position:relative;
  }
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
  .content-head{margin-bottom:26px;}
  .content-head h1{font-family:'Space Grotesk',sans-serif;font-size:24px;font-weight:700;margin-bottom:6px;}
  .content-head p{color:var(--sub);font-size:14.5px;}

  .db-error{
    display:flex;gap:10px;align-items:flex-start;
    background:#FDEDEF;border:1px solid #F6C7CE;color:#B3261E;
    padding:13px 16px;border-radius:10px;font-size:13.5px;line-height:1.55;
    margin-bottom:24px;
  }
  .db-error svg{width:17px;height:17px;flex-shrink:0;margin-top:1px;}

  .assign-notice{
    display:flex;gap:10px;align-items:flex-start;
    background:#EFF8F6;border:1px solid #CDE9E4;color:var(--teal-dark);
    padding:13px 16px;border-radius:10px;font-size:13.5px;line-height:1.55;
    margin-bottom:24px;
  }
  .assign-notice svg{width:17px;height:17px;flex-shrink:0;margin-top:1px;color:var(--teal);}

  /* toolbar: search + attendance/grades buttons */
  .toolbar{
    display:flex;
    align-items:center;
    justify-content:space-between;
    gap:16px;
    margin-bottom:20px;
    flex-wrap:wrap;
  }
  .search-wrap{
    position:relative;
    flex:1;
    min-width:240px;
    max-width:460px;
  }
  .search-wrap svg{
    position:absolute;left:14px;top:50%;transform:translateY(-50%);
    width:17px;height:17px;color:var(--sub);
    pointer-events:none;
  }
  .search-input{
    width:100%;
    padding:11px 14px 11px 40px;
    border:1px solid var(--line);
    border-radius:11px;
    background:var(--paper);
    font-family:'Inter',sans-serif;
    font-size:14px;
    color:var(--ink);
    outline:none;
    transition:border-color .15s ease, box-shadow .15s ease;
  }
  .search-input::placeholder{color:#A9B8B6;}
  .search-input:focus{
    border-color:var(--teal);
    box-shadow:0 0 0 3px rgba(15,118,110,.12);
  }
  .search-clear{
    position:absolute;right:10px;top:50%;transform:translateY(-50%);
    width:22px;height:22px;border-radius:50%;
    border:none;background:var(--bg);color:var(--sub);
    display:none;align-items:center;justify-content:center;
    cursor:pointer;font-size:14px;line-height:1;
  }
  .search-clear.show{display:flex;}
  .search-clear:hover{background:var(--line);}

  .action-group{
    display:flex;
    align-items:center;
    gap:10px;
    flex-wrap:wrap;
  }

  .attendance-btn{
    display:flex;align-items:center;gap:9px;
    background:var(--teal);
    color:#fff;
    border:none;
    padding:11px 20px;
    border-radius:11px;
    font-family:'Inter',sans-serif;
    font-size:14px;font-weight:600;
    text-decoration:none;
    cursor:pointer;
    white-space:nowrap;
    transition:background .15s ease, transform .1s ease;
  }
  .attendance-btn svg{width:17px;height:17px;flex-shrink:0;}
  .attendance-btn:hover{background:var(--teal-dark);}
  .attendance-btn:active{transform:scale(.98);}

  .grades-btn{
    background:var(--teal-dark);
  }
  .grades-btn:hover{
    background:var(--teal-deep);
  }

  .results-line{
    font-size:13px;color:var(--sub);margin-bottom:14px;
  }
  .results-line b{color:var(--ink);}

  .table-card{
    background:var(--paper);
    border:1px solid var(--line);
    border-radius:14px;
    overflow:hidden;
  }
  .table-scroll{
    overflow-x:auto;
  }
  table.students-table{
    width:100%;
    border-collapse:collapse;
    min-width:920px;
  }
  .students-table thead th{
    text-align:left;
    font-size:11.5px;
    font-weight:700;
    text-transform:uppercase;
    letter-spacing:.04em;
    color:var(--sub);
    background:var(--bg);
    padding:13px 16px;
    border-bottom:1px solid var(--line);
    white-space:nowrap;
  }
  .students-table tbody td{
    padding:13px 16px;
    font-size:13.5px;
    border-bottom:1px solid var(--line);
    color:var(--ink);
    white-space:nowrap;
  }
  .students-table tbody tr:last-child td{border-bottom:none;}
  .students-table tbody tr:hover{background:#F7FBFA;}
  .col-num{color:var(--sub);font-variant-numeric:tabular-nums;width:44px;}
  .col-name{font-weight:600;}
  .muted{color:var(--sub);}

  .course-pill{
    display:inline-block;
    background:#E6F6F4;
    color:var(--teal);
    font-size:12px;font-weight:600;
    padding:4px 10px;
    border-radius:100px;
  }
  .status-badge{
    display:inline-block;
    font-size:12px;font-weight:600;
    padding:4px 11px;
    border-radius:100px;
  }
  .empty-row td{
    text-align:center;
    color:var(--sub);
    padding:34px 16px !important;
    font-size:14px;
    white-space:normal !important;
  }
  .table-loading{
    opacity:.5;
    pointer-events:none;
  }

  footer.page-footer{
    padding:20px 32px 32px;
    font-size:12.5px;color:var(--sub);
    display:flex;justify-content:space-between;
  }

  /* mobile */
  @media (max-width: 860px){
    .sidebar{transform:translateX(-100%);width:var(--sidebar-w);}
    .sidebar.collapsed{transform:translateX(-100%);width:var(--sidebar-w);}
    .sidebar.mobile-open{transform:translateX(0);}
    .main, .main.collapsed{margin-left:0;}
    .topbar{padding:14px 18px;}
    .content{padding:20px;}
    .clock-box{display:none;}
    .toolbar{flex-direction:column;align-items:stretch;}
    .search-wrap{max-width:none;}
    .attendance-btn{justify-content:center;}
    .action-group{flex-direction:column;align-items:stretch;}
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
    <a href="manage-students.php" class="nav-item active">
      <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"></path><circle cx="9" cy="7" r="4"></circle><path d="M23 21v-2a4 4 0 0 0-3-3.87"></path><path d="M16 3.13a4 4 0 0 1 0 7.75"></path></svg>
      <span class="nav-label">Manage Students</span>
    </a>
    <a href="manage-activities.php" class="nav-item">
      <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"></path><path d="M14 2v6h6"></path><path d="M9 13h6"></path><path d="M9 17h6"></path><path d="M9 9h1"></path></svg>
      <span class="nav-label">Manage Activities</span>
    </a>
    <a href="settings.php" class="nav-item">
      <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="3"></circle><path d="M19.4 15a1.65 1.65 0 0 0 .33 1.82l.06.06a2 2 0 1 1-2.83 2.83l-.06-.06a1.65 1.65 0 0 0-1.82-.33 1.65 1.65 0 0 0-1 1.51V21a2 2 0 0 1-4 0v-.09A1.65 1.65 0 0 0 9 19.4a1.65 1.65 0 0 0-1.82.33l-.06.06a2 2 0 1 1-2.83-2.83l.06-.06a1.65 1.65 0 0 0 .33-1.82 1.65 1.65 0 0 0-1.51-1H3a2 2 0 0 1 0-4h.09A1.65 1.65 0 0 0 4.6 9a1.65 1.65 0 0 0-.33-1.82l-.06-.06a2 2 0 1 1 2.83-2.83l.06.06a1.65 1.65 0 0 0 1.82.33H9a1.65 1.65 0 0 0 1-1.51V3a2 2 0 0 1 4 0v.09a1.65 1.65 0 0 0 1 1.51 1.65 1.65 0 0 0 1.82-.33l.06-.06a2 2 0 1 1 2.83 2.83l-.06.06a1.65 1.65 0 0 0-.33 1.82V9a1.65 1.65 0 0 0 1.51 1H21a2 2 0 0 1 0 4h-.09a1.65 1.65 0 0 0-1.51 1z"></path></svg>
      <span class="nav-label">Settings</span>
    </a>
  </nav>

  <div class="sidebar-foot">
    <div class="avatar"><?php echo h(strtoupper(substr($instructorName, 0, 1))); ?></div>
    <div class="foot-text">
      <b><?php echo h($instructorName); ?></b>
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
        <div class="page-title">Manage Students</div>
        <div class="page-sub">Welcome back, <?php echo h($instructorName); ?></div>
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
      <h1>Manage Students</h1>
      <p>Search, review, and track the students the admin has assigned to you.</p>
    </div>

    <?php if ($dbError): ?>
      <div class="db-error">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"></circle><line x1="12" y1="8" x2="12" y2="12"></line><line x1="12" y1="16" x2="12.01" y2="16"></line></svg>
        <span><?php echo h($dbError); ?></span>
      </div>
    <?php elseif ($totalCount === 0): ?>
      <div class="assign-notice">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"></circle><line x1="12" y1="16" x2="12" y2="12"></line><line x1="12" y1="8" x2="12.01" y2="8"></line></svg>
        <span>No students are assigned to your account yet. Please contact the admin to have students assigned to you.</span>
      </div>
    <?php endif; ?>

    <div class="toolbar">
      <div class="search-wrap">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="11" cy="11" r="8"></circle><line x1="21" y1="21" x2="16.65" y2="16.65"></line></svg>
        <input type="text" id="searchInput" class="search-input" placeholder="Search by first, middle, or last name, or course...">
        <button type="button" id="searchClear" class="search-clear" aria-label="Clear search">&times;</button>
      </div>

      <div class="action-group">
        <a href="attendance-record.php" class="attendance-btn">
          <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="4" width="18" height="18" rx="2"></rect><line x1="16" y1="2" x2="16" y2="6"></line><line x1="8" y1="2" x2="8" y2="6"></line><line x1="3" y1="10" x2="21" y2="10"></line><path d="m9 16 2 2 4-4"></path></svg>
          Attendance Record
        </a>

        <a href="grades.php" class="attendance-btn grades-btn">
          <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"></path><path d="M14 2v6h6"></path><path d="M9 13h1"></path><path d="M14 13h1"></path><path d="M9 17h1"></path><path d="M14 17h1"></path></svg>
          Grades Record
        </a>
      </div>

    </div>

    <div class="results-line" id="resultsLine">
      Showing <b><?php echo number_format($totalCount); ?></b> student<?php echo $totalCount === 1 ? '' : 's'; ?> assigned to you, sorted alphabetically by last name
    </div>

    <div class="table-card">
      <div class="table-scroll">
        <table class="students-table">
          <thead>
            <tr>
              <th>#</th>
              <th>Last Name</th>
              <th>First Name</th>
              <th>Middle Name</th>
              <th>Suffix</th>
              <th>Age</th>
              <th>Year Level</th>
              <th>Course</th>
              <th>Status</th>
              <th>Registered</th>
            </tr>
          </thead>
          <tbody id="studentsBody">
            <?php renderRows($students); ?>
          </tbody>
        </table>
      </div>
    </div>
  </div>

  <footer class="page-footer">
    <span>&copy; 2026 Edu-PH</span>
    <span>Instructor Portal v1.0</span>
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

  hamburgerBtn.addEventListener('click', () => {
    sidebarOpen = !sidebarOpen;
    applySidebarState();
  });

  window.addEventListener('resize', applySidebarState);
  applySidebarState();

  const clockDate = document.getElementById('clockDate');
  const clockTime = document.getElementById('clockTime');

  function renderClock(){
    const now = new Date();

    const dateStr = now.toLocaleDateString('en-PH', {
      timeZone: 'Asia/Manila',
      weekday: 'long', year: 'numeric', month: 'long', day: 'numeric'
    });

    const timeStr = now.toLocaleTimeString('en-PH', {
      timeZone: 'Asia/Manila',
      hour: '2-digit', minute: '2-digit', second: '2-digit', hour12: true
    });

    clockDate.textContent = dateStr + ' · PH Time';

    const parts = timeStr.split(':');
    const hm = parts.slice(0, 2).join(':');
    const secWithPeriod = parts[2];
    clockTime.innerHTML = hm + ':<span class="tick">' + secWithPeriod + '</span>';
  }

  renderClock();
  setInterval(renderClock, 1000);

  const searchInput = document.getElementById('searchInput');
  const searchClear = document.getElementById('searchClear');
  const studentsBody = document.getElementById('studentsBody');
  const resultsLine = document.getElementById('resultsLine');
  const tableCard = document.querySelector('.table-card');

  let debounceTimer = null;
  let activeRequest = null;

  function runSearch(query){
    tableCard.classList.add('table-loading');

    if (activeRequest) {
      activeRequest.abort();
    }
    const controller = new AbortController();
    activeRequest = controller;

    fetch('manage-students.php?ajax=1&q=' + encodeURIComponent(query), {
      signal: controller.signal
    })
      .then(res => res.text())
      .then(html => {
        const match = html.match(/<!--COUNT:(\d+)-->/);
        const count = match ? parseInt(match[1], 10) : 0;
        const cleanHtml = html.replace(/<!--COUNT:\d+-->/, '');

        studentsBody.innerHTML = cleanHtml;
        tableCard.classList.remove('table-loading');

        if (query.trim() === '') {
          resultsLine.innerHTML = 'Showing <b>' + count.toLocaleString() + '</b> student' + (count === 1 ? '' : 's') + ' assigned to you, sorted alphabetically by last name';
        } else {
          resultsLine.innerHTML = 'Found <b>' + count.toLocaleString() + '</b> result' + (count === 1 ? '' : 's') + ' for "' + query.replace(/</g, '&lt;') + '"';
        }
      })
      .catch(err => {
        if (err.name !== 'AbortError') {
          tableCard.classList.remove('table-loading');
        }
      });
  }

  searchInput.addEventListener('input', () => {
    const value = searchInput.value;
    searchClear.classList.toggle('show', value.length > 0);

    clearTimeout(debounceTimer);
    debounceTimer = setTimeout(() => {
      runSearch(value);
    }, 280);
  });

  searchClear.addEventListener('click', () => {
    searchInput.value = '';
    searchClear.classList.remove('show');
    runSearch('');
    searchInput.focus();
  });
</script>
</body>
</html>