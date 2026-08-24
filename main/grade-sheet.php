<?php
session_start();
require_once __DIR__ . '/../db.php';
if (empty($_SESSION['instructor_id'])) {
    header('Location: ../auth/login.php');
    exit;
}

$instructorName = $_SESSION['instructor_name'] ?? 'Instructor';

/**
 * Null-safe htmlspecialchars wrapper — prevents PHP 8.1+ deprecation
 * warnings when a DB column or GET param comes back NULL.
 */
function h($value) {
    return htmlspecialchars((string)($value ?? ''), ENT_QUOTES, 'UTF-8');
}

$departments = [
    'BSIT'   => 'Bachelor of Science in Information Technology',
    'BEED'   => 'Bachelor of Elementary Education',
    'BSCRIM' => 'Bachelor of Science in Criminology',
    'BSA'    => 'Bachelor of Science in Accountancy',
    'BSBA'   => 'Bachelor of Science in Business Administration',
];

$course = isset($_GET['course']) ? strtoupper(trim($_GET['course'])) : '';
if (!isset($departments[$course])) {
    header('Location: grades.php');
    exit;
}
$subject = isset($_GET['subject']) ? trim($_GET['subject']) : '';

// Make sure the grades table exists — self-healing, same pattern as manage-students.php.
// NOTE: `average`, `prelim`, `midterm`, `prefinal`, `finals` all store the
// college grade-point MARK directly (e.g. 1.00, 1.75, 3.00, 5.00) — not a
// raw percentage. `prefinal` is new — the sheet now has 4 grading periods.
$gradesTableReady = mysqli_query($conn, "CREATE TABLE IF NOT EXISTS grades (
    id INT AUTO_INCREMENT PRIMARY KEY,
    student_id INT NOT NULL,
    course VARCHAR(20) NOT NULL,
    subject VARCHAR(100) NOT NULL,
    prelim DECIMAL(3,2) DEFAULT NULL,
    midterm DECIMAL(3,2) DEFAULT NULL,
    prefinal DECIMAL(3,2) DEFAULT NULL,
    finals DECIMAL(3,2) DEFAULT NULL,
    average DECIMAL(3,2) DEFAULT NULL,
    remarks VARCHAR(20) DEFAULT NULL,
    recorded_at DATETIME DEFAULT NULL,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uniq_student_subject (student_id, subject),
    INDEX idx_course_subject (course, subject)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

// Self-heal older installs that were created before `prefinal` existed.
if ($gradesTableReady) {
    $hasPrefinal = mysqli_query($conn, "SHOW COLUMNS FROM grades LIKE 'prefinal'");
    if ($hasPrefinal && mysqli_num_rows($hasPrefinal) === 0) {
        mysqli_query($conn, "ALTER TABLE grades ADD COLUMN prefinal DECIMAL(3,2) DEFAULT NULL AFTER midterm");
    }
}

$gradesTableError = $gradesTableReady ? null : ('Could not verify the "grades" table: ' . mysqli_error($conn));

function fetchDeptStudents($conn, $course) {
    $rows = [];
    $checkTable = mysqli_query($conn, "SHOW TABLES LIKE 'students'");
    if (!$checkTable || mysqli_num_rows($checkTable) === 0) {
        return ['rows' => $rows, 'error' => 'The "students" table has not been created yet.'];
    }
    $sql = "SELECT id, first_name, middle_name, last_name, suffix
            FROM students WHERE UPPER(course) = ?
            ORDER BY last_name ASC, first_name ASC, middle_name ASC";
    $stmt = mysqli_prepare($conn, $sql);
    if (!$stmt) {
        return ['rows' => $rows, 'error' => 'Could not read student records: ' . mysqli_error($conn)];
    }
    mysqli_stmt_bind_param($stmt, 's', $course);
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

function fetchGrades($conn, $course, $subject) {
    $out = [];
    if ($subject === '') return $out;
    $stmt = mysqli_prepare($conn, "SELECT student_id, prelim, midterm, prefinal, finals, average, remarks, recorded_at
                                    FROM grades WHERE course = ? AND subject = ?");
    if (!$stmt) {
        return $out;
    }
    mysqli_stmt_bind_param($stmt, 'ss', $course, $subject);
    if (mysqli_stmt_execute($stmt)) {
        $result = mysqli_stmt_get_result($stmt);
        if ($result) {
            while ($row = mysqli_fetch_assoc($result)) {
                $out[(int)$row['student_id']] = $row;
            }
        }
    }
    mysqli_stmt_close($stmt);
    return $out;
}

function studentDisplayName($r) {
    // Lastname, Firstname Middlename — same convention as manage-students.php
    $suffix = trim((string)($r['suffix'] ?? ''));
    $suffix = ($suffix !== '' && $suffix !== '0') ? ' ' . $suffix : '';
    $middle = trim((string)($r['middle_name'] ?? ''));
    $middlePart = $middle !== '' ? ' ' . $middle : '';
    return ($r['last_name'] ?? '') . ', ' . ($r['first_name'] ?? '') . $middlePart . $suffix;
}

/**
 * Safely formats a recorded_at value. Guards against '' as well as MySQL's
 * zero-date default ('0000-00-00 00:00:00'), both of which make strtotime()
 * return false — and date(false) throws a TypeError on PHP 8+.
 */
function formatRecordedAt($value) {
    if (empty($value)) return '—';
    $ts = strtotime($value);
    if ($ts === false) return '—';
    return date('M j, Y g:i A', $ts);
}

/**
 * Formats a college mark for display, e.g. 1.5 -> "1.50".
 */
function formatMark($value) {
    if ($value === null || $value === '') return '—';
    return number_format((float)$value, 2);
}

$studentsData = fetchDeptStudents($conn, $course);
$students = $studentsData['rows'];
$dbError = $studentsData['error'] ?: $gradesTableError;
$gradesByStudent = ($gradesTableError === null) ? fetchGrades($conn, $course, $subject) : [];
$deptFullName = $departments[$course];
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title><?php echo h($course); ?> Gradesheet — Edu-PH</title>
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
  .content-head{margin-bottom:22px;display:flex;align-items:flex-start;justify-content:space-between;gap:16px;flex-wrap:wrap;}
  .content-head h1{font-family:'Space Grotesk',sans-serif;font-size:24px;font-weight:700;margin-bottom:6px;}
  .content-head p{color:var(--sub);font-size:14.5px;}
  .back-link{
    display:inline-flex;align-items:center;gap:6px;
    font-size:13px;font-weight:600;color:var(--teal);text-decoration:none;margin-bottom:10px;
  }
  .back-link svg{width:15px;height:15px;}
  .back-link:hover{text-decoration:underline;}
  .db-error{display:flex;gap:10px;align-items:flex-start;background:#FDEDEF;border:1px solid #F6C7CE;color:#B3261E;padding:13px 16px;border-radius:10px;font-size:13.5px;line-height:1.55;margin-bottom:24px;}
  .db-error svg{width:17px;height:17px;flex-shrink:0;margin-top:1px;}

  /* subject picker (shown when no subject is selected yet) */
  .subject-card{
    max-width:460px;
    background:var(--paper);
    border:1px solid var(--line);
    border-radius:14px;
    padding:28px;
    margin:0 auto;
  }
  .subject-card h2{font-family:'Space Grotesk',sans-serif;font-size:17px;margin-bottom:6px;}
  .subject-card p{font-size:13.5px;color:var(--sub);margin-bottom:18px;line-height:1.5;}
  .subject-card label{display:block;font-size:12.5px;font-weight:600;color:var(--sub);margin-bottom:6px;}
  .subject-input{
    width:100%;padding:11px 14px;border:1px solid var(--line);border-radius:11px;
    background:var(--bg);font-family:'Inter',sans-serif;font-size:14px;color:var(--ink);outline:none;
    margin-bottom:16px;transition:border-color .15s ease, box-shadow .15s ease;
  }
  .subject-input:focus{border-color:var(--teal);box-shadow:0 0 0 3px rgba(15,118,110,.12);}
  .subject-suggestions{display:flex;flex-wrap:wrap;gap:8px;margin-bottom:20px;}
  .subject-chip{
    font-size:12px;font-weight:600;color:var(--teal);background:#E6F6F4;
    padding:6px 12px;border-radius:100px;cursor:pointer;border:none;
  }
  .subject-chip:hover{background:#d3ede9;}
  .subject-submit{
    width:100%;background:var(--teal);color:#fff;border:none;padding:12px;border-radius:11px;
    font-family:'Inter',sans-serif;font-size:14px;font-weight:600;cursor:pointer;transition:background .15s ease;
  }
  .subject-submit:hover{background:var(--teal-dark);}

  /* toolbar above the sheet */
  .sheet-toolbar{
    display:flex;align-items:center;justify-content:space-between;gap:16px;
    margin-bottom:16px;flex-wrap:wrap;
  }
  .sheet-meta{display:flex;align-items:center;gap:10px;flex-wrap:wrap;}
  .subject-pill{
    display:inline-flex;align-items:center;gap:7px;
    background:#E6F6F4;color:var(--teal);font-weight:700;font-size:13px;
    padding:7px 14px;border-radius:100px;
  }
  .change-subject{font-size:12.5px;color:var(--sub);text-decoration:underline;cursor:pointer;}
  .sheet-actions{display:flex;gap:10px;}
  .btn{
    display:flex;align-items:center;gap:8px;border:none;border-radius:10px;
    font-family:'Inter',sans-serif;font-size:13.5px;font-weight:600;
    padding:10px 16px;cursor:pointer;white-space:nowrap;transition:background .15s ease, transform .1s ease;
  }
  .btn svg{width:16px;height:16px;}
  .btn-primary{background:var(--teal);color:#fff;}
  .btn-primary:hover{background:var(--teal-dark);}
  .btn-primary:active{transform:scale(.98);}
  .btn-primary:disabled{opacity:.6;cursor:default;}

  .legend{display:flex;gap:16px;font-size:12px;color:var(--sub);margin-bottom:12px;flex-wrap:wrap;}
  .legend span{display:inline-flex;align-items:center;gap:6px;}
  .legend i{width:9px;height:9px;border-radius:2px;display:inline-block;}

  /* excel-style sheet */
  .sheet-card{background:var(--paper);border:1px solid var(--line);border-radius:14px;overflow:hidden;}
  .sheet-scroll{overflow-x:auto;}
  table.grade-sheet{width:100%;border-collapse:collapse;min-width:1180px;}
  .grade-sheet thead th{
    text-align:left;font-size:11px;font-weight:700;text-transform:uppercase;letter-spacing:.04em;
    color:var(--sub);background:var(--bg);padding:12px 14px;border-bottom:1px solid var(--line);
    border-right:1px solid var(--line);white-space:nowrap;position:sticky;top:0;
  }
  .grade-sheet thead th:last-child{border-right:none;}
  .grade-sheet tbody td{
    padding:0;font-size:13.5px;border-bottom:1px solid var(--line);border-right:1px solid var(--line);
    color:var(--ink);white-space:nowrap;
  }
  .grade-sheet tbody tr:last-child td{border-bottom:none;}
  .grade-sheet tbody td:last-child{border-right:none;}
  .grade-sheet tbody tr:hover{background:#F7FBFA;}
  .cell-pad{padding:11px 14px;display:block;}
  .col-num{color:var(--sub);font-variant-numeric:tabular-nums;width:40px;text-align:center;}
  .col-name{font-weight:600;min-width:230px;}
  .grade-input{
    width:72px;padding:9px 10px;border:1px solid transparent;border-radius:8px;
    background:transparent;font-family:'Inter',sans-serif;font-size:13.5px;color:var(--ink);
    text-align:center;outline:none;transition:border-color .15s ease, background .15s ease;
    font-variant-numeric:tabular-nums;
  }
  /* Remove the native up/down spinner arrows on number inputs — plain numeric entry only */
  .grade-input::-webkit-outer-spin-button,
  .grade-input::-webkit-inner-spin-button{
    -webkit-appearance:none;
    margin:0;
  }
  .grade-input[type="number"]{
    -moz-appearance:textfield;
    appearance:textfield;
  }
  .grade-input:hover{background:var(--bg);}
  .grade-input:focus{border-color:var(--teal);background:#fff;box-shadow:0 0 0 3px rgba(15,118,110,.12);}
  .grade-input.dirty{background:#FFF8E1;border-color:#F0C93B;}
  .col-average{font-weight:700;text-align:center;font-variant-numeric:tabular-nums;}
  .remarks-badge{
    display:inline-block;font-size:11.5px;font-weight:700;padding:4px 10px;border-radius:100px;
  }
  .remarks-passed{background:#E6F6F1;color:#0F8B6C;}
  .remarks-failed{background:#FBEAE9;color:#B3261E;}
  .remarks-pending{background:#EEF0F7;color:#6C7597;}
  .col-date{color:var(--sub);font-size:12.5px;}
  .row-save{
    width:32px;height:32px;border-radius:8px;border:1px solid var(--line);background:var(--paper);
    color:var(--sub);display:flex;align-items:center;justify-content:center;cursor:pointer;
    transition:background .15s ease, color .15s ease, border-color .15s ease;
  }
  .row-save svg{width:15px;height:15px;}
  .row-save:hover{background:var(--teal);border-color:var(--teal);color:#fff;}
  .row-save.saved{background:#E6F6F1;border-color:#E6F6F1;color:#0F8B6C;}
  .row-save.saving{opacity:.5;pointer-events:none;}
  .empty-row td{text-align:center;color:var(--sub);padding:34px 16px !important;font-size:14px;white-space:normal !important;}

  .toast{
    position:fixed;bottom:24px;right:24px;background:var(--teal-deep);color:#fff;
    padding:12px 18px;border-radius:11px;font-size:13.5px;font-weight:500;
    display:flex;align-items:center;gap:9px;box-shadow:0 10px 30px rgba(0,0,0,.18);
    transform:translateY(20px);opacity:0;pointer-events:none;transition:transform .22s ease, opacity .22s ease;
    z-index:200;
  }
  .toast.show{transform:translateY(0);opacity:1;}
  .toast svg{width:16px;height:16px;flex-shrink:0;}

  footer.page-footer{padding:20px 32px 32px;font-size:12.5px;color:var(--sub);display:flex;justify-content:space-between;}

  @media (max-width: 860px){
    .sidebar{transform:translateX(-100%);width:var(--sidebar-w);}
    .sidebar.collapsed{transform:translateX(-100%);width:var(--sidebar-w);}
    .sidebar.mobile-open{transform:translateX(0);}
    .main, .main.collapsed{margin-left:0;}
    .topbar{padding:14px 18px;}
    .content{padding:20px;}
    .clock-box{display:none;}
    .sheet-toolbar{flex-direction:column;align-items:stretch;}
    .sheet-actions{justify-content:stretch;}
    .sheet-actions .btn{flex:1;justify-content:center;}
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
        <div class="page-title"><?php echo h($course); ?> Gradesheet</div>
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
    <a href="grades.php" class="back-link">
      <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><line x1="19" y1="12" x2="5" y2="12"></line><polyline points="12 19 5 12 12 5"></polyline></svg>
      Back to departments
    </a>

    <div class="content-head">
      <div>
        <h1><?php echo h($course); ?> — Gradesheet</h1>
        <p><?php echo h($deptFullName); ?></p>
      </div>
    </div>

    <?php if ($dbError): ?>
      <div class="db-error">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"></circle><line x1="12" y1="8" x2="12" y2="12"></line><line x1="12" y1="16" x2="12.01" y2="16"></line></svg>
        <span><?php echo h($dbError); ?></span>
      </div>
    <?php endif; ?>

    <?php if ($subject === ''): ?>
      <!-- STEP 1: choose a subject before the sheet opens -->
      <div class="subject-card">
        <h2>Which subject are you recording grades for?</h2>
        <p>Every subject gets its own gradesheet for <?php echo h($course); ?>, so grades never mix between classes.</p>
        <form method="get" action="grade-sheet.php">
          <input type="hidden" name="course" value="<?php echo h($course); ?>">
          <label for="subjectField">Subject / Class name</label>
          <input type="text" id="subjectField" name="subject" class="subject-input" placeholder="e.g. Web Systems and Technologies" required autofocus>
          <div class="subject-suggestions" id="subjectSuggestions"></div>
          <button type="submit" class="subject-submit">Open Gradesheet</button>
        </form>
      </div>
    <?php else: ?>
      <!-- STEP 2: the actual excel-style gradesheet -->
      <div class="sheet-toolbar">
        <div class="sheet-meta">
          <span class="subject-pill">
            <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M4 19.5A2.5 2.5 0 0 1 6.5 17H20"></path><path d="M6.5 2H20v20H6.5A2.5 2.5 0 0 1 4 19.5v-15A2.5 2.5 0 0 1 6.5 2z"></path></svg>
            <?php echo h($subject); ?>
          </span>
          <a href="grade-sheet.php?course=<?php echo urlencode($course); ?>" class="change-subject">Change subject</a>
        </div>
        <div class="sheet-actions">
          <button type="button" class="btn btn-primary" id="saveAllBtn">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M19 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h11l5 5v11a2 2 0 0 1-2 2Z"></path><polyline points="17 21 17 13 7 13 7 21"></polyline><polyline points="7 3 7 8 15 8"></polyline></svg>
            <span id="saveAllLabel">Save All</span>
          </button>
        </div>
      </div>

      <div class="legend">
        <span><i style="background:#0F8B6C"></i> Passed (grade mark 1.00 – 3.00)</span>
        <span><i style="background:#B3261E"></i> Failed (grade mark 5.00)</span>
        <span><i style="background:#6C7597"></i> Incomplete — periods not yet complete</span>
      </div>

      <div class="sheet-card">
        <div class="sheet-scroll">
          <table class="grade-sheet" id="gradeSheet">
            <thead>
              <tr>
                <th class="col-num">#</th>
                <th class="col-name">Student Name</th>
                <th>Prelim</th>
                <th>Midterm</th>
                <th>Pre-Final</th>
                <th>Finals</th>
                <th>Average</th>
                <th>Remarks</th>
                <th>Date Recorded</th>
                <th style="width:52px;"></th>
              </tr>
            </thead>
            <tbody>
              <?php if (empty($students)): ?>
                <tr class="empty-row"><td colspan="10">No students found in <?php echo h($course); ?> yet.</td></tr>
              <?php else:
                $i = 1;
                foreach ($students as $s):
                  $sid = (int)$s['id'];
                  $g = $gradesByStudent[$sid] ?? null;
                  $prelim = $g['prelim'] ?? '';
                  $midterm = $g['midterm'] ?? '';
                  $prefinal = $g['prefinal'] ?? '';
                  $finals = $g['finals'] ?? '';
                  $average = $g['average'] ?? '';
                  $remarks = $g['remarks'] ?? '';
                  $recordedAt = formatRecordedAt($g['recorded_at'] ?? null);
                  $remarksClass = 'remarks-pending';
                  $remarksLabel = 'Incomplete';
                  if ($remarks === 'Passed') { $remarksClass = 'remarks-passed'; $remarksLabel = 'Passed'; }
                  elseif ($remarks === 'Failed') { $remarksClass = 'remarks-failed'; $remarksLabel = 'Failed'; }
              ?>
              <tr data-student-id="<?php echo $sid; ?>">
                <td class="col-num"><span class="cell-pad"><?php echo $i; ?></span></td>
                <td class="col-name"><span class="cell-pad"><?php echo h(studentDisplayName($s)); ?></span></td>
                <td><input type="number" class="grade-input" data-field="prelim" min="1" max="5" step="0.01" placeholder="1.00" value="<?php echo h($prelim); ?>"></td>
                <td><input type="number" class="grade-input" data-field="midterm" min="1" max="5" step="0.01" placeholder="1.00" value="<?php echo h($midterm); ?>"></td>
                <td><input type="number" class="grade-input" data-field="prefinal" min="1" max="5" step="0.01" placeholder="1.00" value="<?php echo h($prefinal); ?>"></td>
                <td><input type="number" class="grade-input" data-field="finals" min="1" max="5" step="0.01" placeholder="1.00" value="<?php echo h($finals); ?>"></td>
                <td class="col-average" data-role="average"><?php echo $average !== '' ? formatMark($average) : '—'; ?></td>
                <td data-role="remarks-cell"><span class="cell-pad"><span class="remarks-badge <?php echo $remarksClass; ?>" data-role="remarks-badge"><?php echo h($remarksLabel); ?></span></span></td>
                <td class="col-date" data-role="date-cell"><span class="cell-pad"><?php echo h($recordedAt); ?></span></td>
                <td>
                  <span class="cell-pad" style="padding:8px 10px;">
                    <button type="button" class="row-save" data-role="row-save" title="Save this row">
                      <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M19 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h11l5 5v11a2 2 0 0 1-2 2Z"></path><polyline points="17 21 17 13 7 13 7 21"></polyline></svg>
                    </button>
                  </span>
                </td>
              </tr>
              <?php $i++; endforeach; endif; ?>
            </tbody>
          </table>
        </div>
      </div>
    <?php endif; ?>
  </div>

  <footer class="page-footer">
    <span>&copy; 2026 Edu-PH</span>
    <span>Instructor Portal v1.0</span>
  </footer>
</div>

<div class="toast" id="toast">
  <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"></path><polyline points="22 4 12 14.01 9 11.01"></polyline></svg>
  <span id="toastText">Saved</span>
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

  // Recently-used subjects, remembered locally per department for quick reuse (no browser storage — just in-memory for this load).
  const suggestBox = document.getElementById('subjectSuggestions');
  if (suggestBox) {
    const commonSubjects = ['General Education', 'Major Subject', 'Thesis / Capstone', 'On-the-Job Training'];
    commonSubjects.forEach(name => {
      const chip = document.createElement('button');
      chip.type = 'button';
      chip.className = 'subject-chip';
      chip.textContent = name;
      chip.addEventListener('click', () => { document.getElementById('subjectField').value = name; });
      suggestBox.appendChild(chip);
    });
  }

  // --- Gradesheet logic ---
  const course = <?php echo json_encode($course); ?>;
  const subject = <?php echo json_encode($subject); ?>;
  const sheet = document.getElementById('gradeSheet');
  const toast = document.getElementById('toast');
  const toastText = document.getElementById('toastText');

  function showToast(msg, isError){
    toastText.textContent = msg;
    toast.style.background = isError ? '#B3261E' : '#042f2b';
    toast.classList.add('show');
    clearTimeout(showToast._t);
    showToast._t = setTimeout(() => toast.classList.remove('show'), 2400);
  }

  // Grades are entered directly as Philippine college grade-point marks
  // (1.00 = highest, 3.00 = lowest passing, 5.00 = fail) for each period.
  // The Average is simply the mean of the four period marks — no
  // percentage conversion involved. Keep in sync with save-grade-ajax.php.
  function computeLocal(prelim, midterm, prefinal, finals){
    const p = parseFloat(prelim), m = parseFloat(midterm), pf = parseFloat(prefinal), f = parseFloat(finals);
    if (!isNaN(p) && !isNaN(m) && !isNaN(pf) && !isNaN(f)) {
      const mark = (p + m + pf + f) / 4;
      return { average: mark.toFixed(2), remarks: mark <= 3.00 ? 'Passed' : 'Failed' };
    }
    return { average: null, remarks: null };
  }

  function updateRowPreview(row){
    const prelim = row.querySelector('[data-field="prelim"]').value;
    const midterm = row.querySelector('[data-field="midterm"]').value;
    const prefinal = row.querySelector('[data-field="prefinal"]').value;
    const finals = row.querySelector('[data-field="finals"]').value;
    const { average, remarks } = computeLocal(prelim, midterm, prefinal, finals);

    row.querySelector('[data-role="average"]').textContent = average !== null ? average : '—';

    const badge = row.querySelector('[data-role="remarks-badge"]');
    badge.classList.remove('remarks-passed', 'remarks-failed', 'remarks-pending');
    if (remarks === 'Passed') { badge.classList.add('remarks-passed'); badge.textContent = 'Passed'; }
    else if (remarks === 'Failed') { badge.classList.add('remarks-failed'); badge.textContent = 'Failed'; }
    else { badge.classList.add('remarks-pending'); badge.textContent = 'Incomplete'; }
  }

  function markDirty(row, dirty){
    row.querySelectorAll('.grade-input').forEach(inp => inp.classList.toggle('dirty', dirty));
    const saveBtn = row.querySelector('[data-role="row-save"]');
    saveBtn.classList.toggle('saved', false);
  }

  function saveRow(row){
    return new Promise((resolve) => {
      const studentId = row.getAttribute('data-student-id');
      const prelim = row.querySelector('[data-field="prelim"]').value;
      const midterm = row.querySelector('[data-field="midterm"]').value;
      const prefinal = row.querySelector('[data-field="prefinal"]').value;
      const finals = row.querySelector('[data-field="finals"]').value;
      const saveBtn = row.querySelector('[data-role="row-save"]');
      saveBtn.classList.add('saving');

      const body = new URLSearchParams({
        student_id: studentId, course, subject, prelim, midterm, prefinal, finals
      });

      fetch('save-grade-ajax.php', { method: 'POST', headers: { 'Content-Type': 'application/x-www-form-urlencoded' }, body })
        .then(res => {
          if (!res.ok) throw new Error('HTTP ' + res.status);
          return res.json();
        })
        .then(data => {
          saveBtn.classList.remove('saving');
          if (data.success) {
            row.querySelector('[data-role="average"]').textContent = data.average !== null ? data.average : '—';
            const badge = row.querySelector('[data-role="remarks-badge"]');
            badge.classList.remove('remarks-passed', 'remarks-failed', 'remarks-pending');
            if (data.remarks === 'Passed') { badge.classList.add('remarks-passed'); badge.textContent = 'Passed'; }
            else if (data.remarks === 'Failed') { badge.classList.add('remarks-failed'); badge.textContent = 'Failed'; }
            else { badge.classList.add('remarks-pending'); badge.textContent = 'Incomplete'; }
            row.querySelector('[data-role="date-cell"]').innerHTML = '<span class="cell-pad">' + data.recorded_at_display + '</span>';
            markDirty(row, false);
            saveBtn.classList.add('saved');
            setTimeout(() => saveBtn.classList.remove('saved'), 1200);
            resolve(true);
          } else {
            showToast(data.message || 'Could not save that row.', true);
            resolve(false);
          }
        })
        .catch(() => {
          saveBtn.classList.remove('saving');
          showToast('Network error while saving. Check your connection.', true);
          resolve(false);
        });
    });
  }

  if (sheet) {
    sheet.querySelectorAll('tbody tr[data-student-id]').forEach(row => {
      row.querySelectorAll('.grade-input').forEach(inp => {
        inp.addEventListener('input', () => { updateRowPreview(row); markDirty(row, true); });
      });
      row.querySelector('[data-role="row-save"]').addEventListener('click', () => saveRow(row));
    });
  }

  const saveAllBtn = document.getElementById('saveAllBtn');
  if (saveAllBtn) {
    saveAllBtn.addEventListener('click', async () => {
      const rows = Array.from(sheet.querySelectorAll('tbody tr[data-student-id]'));
      if (rows.length === 0) return;
      saveAllBtn.disabled = true;
      document.getElementById('saveAllLabel').textContent = 'Saving...';
      let okCount = 0;
      for (const row of rows) {
        const ok = await saveRow(row);
        if (ok) okCount++;
      }
      saveAllBtn.disabled = false;
      document.getElementById('saveAllLabel').textContent = 'Save All';
      showToast('Saved ' + okCount + ' of ' + rows.length + ' student record(s).', okCount !== rows.length);
    });
  }
</script>
</body>
</html>