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

/* =========================================================================
   Schema bootstrap — self-healing, safe to leave in.
   `attendance` (course-level, written by attendance-record.php) is assumed
   to already exist; we only create it here as a defensive fallback so this
   page never hard-crashes on a brand-new database. `subjects` and
   `subject_attendance` are new tables owned by this page.
========================================================================= */
function eduPhTableExists($conn, $table) {
    $r = mysqli_query($conn, "SHOW TABLES LIKE '" . mysqli_real_escape_string($conn, $table) . "'");
    return $r && mysqli_num_rows($r) > 0;
}

if (!eduPhTableExists($conn, 'attendance')) {
    mysqli_query($conn, "CREATE TABLE attendance (
        id INT AUTO_INCREMENT PRIMARY KEY,
        student_id INT NOT NULL,
        course VARCHAR(55) NOT NULL,
        attendance_date DATE NOT NULL,
        status ENUM('present','absent') NOT NULL DEFAULT 'present',
        marked_by INT DEFAULT NULL,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        UNIQUE KEY uniq_student_date (student_id, attendance_date),
        INDEX idx_course_date (course, attendance_date)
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

if (!eduPhTableExists($conn, 'subject_attendance')) {
    mysqli_query($conn, "CREATE TABLE subject_attendance (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        student_id INT NOT NULL,
        subject_id INT UNSIGNED NOT NULL,
        course VARCHAR(55) NOT NULL,
        attendance_date DATE NOT NULL,
        status ENUM('present','absent') NOT NULL DEFAULT 'present',
        marked_by INT DEFAULT NULL,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        UNIQUE KEY uniq_student_subject_date (student_id, subject_id, attendance_date),
        INDEX idx_subject_date (subject_id, attendance_date),
        INDEX idx_student (student_id),
        CONSTRAINT fk_subject_attendance_subject FOREIGN KEY (subject_id) REFERENCES subjects(id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
}

/* =========================================================================
   Helpers
========================================================================= */
function middleInitial($middlename) {
    $m = trim((string)$middlename);
    if ($m === '') return '';
    return strtoupper(substr($m, 0, 1)) . '.';
}

function studentDisplayName($row) {
    // Supports either first_name/middle_name/last_name (underscored, used by
    // attendance-record.php) or firstname/middlename/lastname (used by the
    // students table CREATE statement in admin-dashboard.php) — whichever
    // columns actually exist gets picked up by fetchStudentsForCourse().
    $last  = $row['last_name']   ?? ($row['lastname']   ?? '');
    $first = $row['first_name']  ?? ($row['firstname']  ?? '');
    $mid   = $row['middle_name'] ?? ($row['middlename'] ?? '');
    return trim($last) . ', ' . trim($first) . ' ' . middleInitial($mid);
}

// Detects which column naming convention the `students` table actually uses,
// so this page works whichever version of the table was created first.
function studentNameColumns($conn) {
    static $cols = null;
    if ($cols !== null) return $cols;
    $res = mysqli_query($conn, "SHOW COLUMNS FROM students LIKE 'first_name'");
    if ($res && mysqli_num_rows($res) > 0) {
        $cols = ['first' => 'first_name', 'middle' => 'middle_name', 'last' => 'last_name'];
    } else {
        $cols = ['first' => 'firstname', 'middle' => 'middlename', 'last' => 'lastname'];
    }
    return $cols;
}

function studentStatusColumnValue($conn) {
    // Some installs use status ENUM('active','inactive'), others ENUM('active','drop').
    // Either way we only ever filter WHERE LOWER(status) = 'active'.
    return 'active';
}

function fetchStudentsForCourse($conn, $course) {
    $c = studentNameColumns($conn);
    $rows = [];
    $sql = "SELECT id, {$c['first']} AS first_name, {$c['middle']} AS middle_name, {$c['last']} AS last_name
            FROM students
            WHERE course = ? AND LOWER(status) = 'active'
            ORDER BY {$c['last']} ASC, {$c['first']} ASC";
    $stmt = mysqli_prepare($conn, $sql);
    mysqli_stmt_bind_param($stmt, 's', $course);
    mysqli_stmt_execute($stmt);
    $result = mysqli_stmt_get_result($stmt);
    while ($row = mysqli_fetch_assoc($result)) $rows[] = $row;
    mysqli_stmt_close($stmt);
    return $rows;
}

function fetchStudentById($conn, $studentId) {
    $c = studentNameColumns($conn);
    $sql = "SELECT id, {$c['first']} AS first_name, {$c['middle']} AS middle_name, {$c['last']} AS last_name, course
            FROM students WHERE id = ? LIMIT 1";
    $stmt = mysqli_prepare($conn, $sql);
    mysqli_stmt_bind_param($stmt, 'i', $studentId);
    mysqli_stmt_execute($stmt);
    $result = mysqli_stmt_get_result($stmt);
    $row = mysqli_fetch_assoc($result);
    mysqli_stmt_close($stmt);
    return $row ?: null;
}

function daysInMonthArray($year, $mon, $todayDate) {
    $days = [];
    $total = (int)date('t', mktime(0, 0, 0, $mon, 1, $year));
    for ($d = 1; $d <= $total; $d++) {
        $ts = mktime(0, 0, 0, $mon, $d, $year);
        $dateStr = sprintf('%04d-%02d-%02d', $year, $mon, $d);
        $days[] = [
            'day'        => $d,
            'date'       => $dateStr,
            'label'      => date('m/d', $ts),
            'dow'        => date('D', $ts),
            'is_weekend' => in_array((int)date('N', $ts), [6, 7], true),
            'is_today'   => $dateStr === $todayDate,
        ];
    }
    return $days;
}

// Course-level (attendance table) stats for a whole course in a given month.
function fetchCourseAttendanceStats($conn, $course, $year, $mon, $rosterCount) {
    $start = sprintf('%04d-%02d-01', $year, $mon);
    $end   = date('Y-m-t', strtotime($start));
    $stmt = mysqli_prepare($conn, "SELECT student_id, DAY(attendance_date) AS d
        FROM attendance
        WHERE course = ? AND status = 'present' AND attendance_date BETWEEN ? AND ?");
    mysqli_stmt_bind_param($stmt, 'sss', $course, $start, $end);
    mysqli_stmt_execute($stmt);
    $result = mysqli_stmt_get_result($stmt);
    $perStudent = [];
    $daysWithRecords = [];
    $presentMarks = 0;
    while ($row = mysqli_fetch_assoc($result)) {
        $sid = (int)$row['student_id'];
        $d   = (int)$row['d'];
        $perStudent[$sid] = ($perStudent[$sid] ?? 0) + 1;
        $daysWithRecords[$d] = true;
        $presentMarks++;
    }
    mysqli_stmt_close($stmt);
    $daysRecorded = count($daysWithRecords);
    $rate = ($daysRecorded > 0 && $rosterCount > 0)
        ? round(($presentMarks / ($daysRecorded * $rosterCount)) * 100)
        : 0;
    return ['per_student' => $perStudent, 'days_recorded' => $daysRecorded, 'present_marks' => $presentMarks, 'rate' => max(0, min(100, $rate))];
}

function fetchSubjectsForCourse($conn, $course) {
    $rows = [];
    $stmt = mysqli_prepare($conn, "SELECT id, subject_name, units FROM subjects WHERE course = ? ORDER BY subject_name ASC");
    mysqli_stmt_bind_param($stmt, 's', $course);
    mysqli_stmt_execute($stmt);
    $result = mysqli_stmt_get_result($stmt);
    while ($row = mysqli_fetch_assoc($result)) $rows[] = $row;
    mysqli_stmt_close($stmt);
    return $rows;
}

// Subject-level month map for one student: [subject_id => [day => true]]
function fetchStudentSubjectMonth($conn, $studentId, $year, $mon) {
    $start = sprintf('%04d-%02d-01', $year, $mon);
    $end   = date('Y-m-t', strtotime($start));
    $stmt = mysqli_prepare($conn, "SELECT subject_id, DAY(attendance_date) AS d
        FROM subject_attendance
        WHERE student_id = ? AND status = 'present' AND attendance_date BETWEEN ? AND ?");
    mysqli_stmt_bind_param($stmt, 'iss', $studentId, $start, $end);
    mysqli_stmt_execute($stmt);
    $result = mysqli_stmt_get_result($stmt);
    $map = [];
    while ($row = mysqli_fetch_assoc($result)) {
        $sub = (int)$row['subject_id'];
        $d   = (int)$row['d'];
        if (!isset($map[$sub])) $map[$sub] = [];
        $map[$sub][$d] = true;
    }
    mysqli_stmt_close($stmt);
    return $map;
}

/* =========================================================================
   AJAX endpoints
========================================================================= */
if (isset($_POST['ajax'])) {
    header('Content-Type: application/json');
    $action = $_POST['ajax'];

    if ($action === 'mark_subject') {
        $studentId = (int)($_POST['student_id'] ?? 0);
        $subjectId = (int)($_POST['subject_id'] ?? 0);
        $course    = trim($_POST['course'] ?? '');
        $date      = trim($_POST['date'] ?? '');
        $status    = trim($_POST['status'] ?? '');

        if (!$studentId || !$subjectId || $course === '' || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || !in_array($status, ['present', 'clear'], true)) {
            echo json_encode(['success' => false, 'error' => 'Invalid request']);
            exit;
        }

        if ($status === 'clear') {
            $stmt = mysqli_prepare($conn, "DELETE FROM subject_attendance WHERE student_id = ? AND subject_id = ? AND attendance_date = ?");
            mysqli_stmt_bind_param($stmt, 'iis', $studentId, $subjectId, $date);
            mysqli_stmt_execute($stmt);
            mysqli_stmt_close($stmt);
            echo json_encode(['success' => true, 'status' => 'clear']);
            exit;
        }

        $stmt = mysqli_prepare($conn, "INSERT INTO subject_attendance (student_id, subject_id, course, attendance_date, status, marked_by)
            VALUES (?, ?, ?, ?, 'present', ?)
            ON DUPLICATE KEY UPDATE status = 'present', marked_by = VALUES(marked_by), updated_at = CURRENT_TIMESTAMP");
        mysqli_stmt_bind_param($stmt, 'iissi', $studentId, $subjectId, $course, $date, $adminId);
        $ok = mysqli_stmt_execute($stmt);
        mysqli_stmt_close($stmt);
        echo json_encode(['success' => (bool)$ok, 'status' => 'present']);
        exit;
    }

    if ($action === 'bulk_subject') {
        $subjectId = (int)($_POST['subject_id'] ?? 0);
        $course    = trim($_POST['course'] ?? '');
        $date      = trim($_POST['date'] ?? '');
        $status    = trim($_POST['status'] ?? '');

        if (!$subjectId || $course === '' || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || !in_array($status, ['present', 'clear'], true)) {
            echo json_encode(['success' => false, 'error' => 'Invalid request']);
            exit;
        }

        $roster = fetchStudentsForCourse($conn, $course);

        if ($status === 'clear') {
            $stmt = mysqli_prepare($conn, "DELETE FROM subject_attendance WHERE student_id = ? AND subject_id = ? AND attendance_date = ?");
            foreach ($roster as $s) {
                $sid = (int)$s['id'];
                mysqli_stmt_bind_param($stmt, 'iis', $sid, $subjectId, $date);
                mysqli_stmt_execute($stmt);
            }
            mysqli_stmt_close($stmt);
            echo json_encode(['success' => true, 'count' => count($roster)]);
            exit;
        }

        $stmt = mysqli_prepare($conn, "INSERT INTO subject_attendance (student_id, subject_id, course, attendance_date, status, marked_by)
            VALUES (?, ?, ?, ?, 'present', ?)
            ON DUPLICATE KEY UPDATE status = 'present', marked_by = VALUES(marked_by), updated_at = CURRENT_TIMESTAMP");
        foreach ($roster as $s) {
            $sid = (int)$s['id'];
            mysqli_stmt_bind_param($stmt, 'iissi', $sid, $subjectId, $course, $date, $adminId);
            mysqli_stmt_execute($stmt);
        }
        mysqli_stmt_close($stmt);
        echo json_encode(['success' => true, 'count' => count($roster)]);
        exit;
    }

    if ($action === 'add_subject') {
        $course  = trim($_POST['course'] ?? '');
        $name    = trim($_POST['subject_name'] ?? '');
        $units   = $_POST['units'] !== '' ? (float)$_POST['units'] : null;

        if (!in_array($course, $GLOBALS['COURSES'], true) || $name === '' || mb_strlen($name) > 150) {
            echo json_encode(['success' => false, 'error' => 'Please provide a course and a subject name.']);
            exit;
        }

        $stmt = mysqli_prepare($conn, "INSERT INTO subjects (course, subject_name, units) VALUES (?, ?, ?)");
        mysqli_stmt_bind_param($stmt, 'ssd', $course, $name, $units);
        $ok = mysqli_stmt_execute($stmt);
        $newId = mysqli_insert_id($conn);
        mysqli_stmt_close($stmt);

        echo json_encode(['success' => (bool)$ok, 'id' => $newId, 'subject_name' => $name, 'units' => $units]);
        exit;
    }

    if ($action === 'delete_subject') {
        $subjectId = (int)($_POST['subject_id'] ?? 0);
        if (!$subjectId) {
            echo json_encode(['success' => false, 'error' => 'Invalid subject']);
            exit;
        }
        $stmt = mysqli_prepare($conn, "DELETE FROM subjects WHERE id = ?");
        mysqli_stmt_bind_param($stmt, 'i', $subjectId);
        $ok = mysqli_stmt_execute($stmt);
        mysqli_stmt_close($stmt);
        echo json_encode(['success' => (bool)$ok]);
        exit;
    }

    echo json_encode(['success' => false, 'error' => 'Unknown action']);
    exit;
}

/* =========================================================================
   Page state
========================================================================= */
$selectedCourse = isset($_GET['course']) ? trim($_GET['course']) : '';
if ($selectedCourse !== '' && !in_array($selectedCourse, $COURSES, true)) $selectedCourse = '';
$selectedStudentId = isset($_GET['student_id']) ? (int)$_GET['student_id'] : 0;
$selectedMonth  = isset($_GET['month']) && preg_match('/^\d{4}-\d{2}$/', $_GET['month']) ? $_GET['month'] : date('Y-m');
$year = (int)substr($selectedMonth, 0, 4);
$mon  = (int)substr($selectedMonth, 5, 2);
$todayDate  = date('Y-m-d');
$monthLabel = date('F Y', mktime(0, 0, 0, $mon, 1, $year));
$prevMonth  = date('Y-m', mktime(0, 0, 0, $mon - 1, 1, $year));
$nextMonth  = date('Y-m', mktime(0, 0, 0, $mon + 1, 1, $year));

$view = 'overview';
if ($selectedCourse !== '' && $selectedStudentId > 0) {
    $view = 'student';
} elseif ($selectedCourse !== '') {
    $view = 'roster';
}

/* ---- data for each view ---- */
$overviewCourseStats = [];
$totalActiveStudents = 0;
$totalPresentToday = 0;
$totalSubjects = 0;

$roster = [];
$courseStats = null;
$subjects = [];

$student = null;
$studentSubjectMonth = [];
$monthDays = [];
$courseWideStudentRate = 0;

if ($view === 'overview') {
    $r = mysqli_query($conn, "SELECT COUNT(*) AS c FROM attendance WHERE status='present' AND attendance_date='" . mysqli_real_escape_string($conn, $todayDate) . "'");
    if ($r) $totalPresentToday = (int)(mysqli_fetch_assoc($r)['c'] ?? 0);

    $r = mysqli_query($conn, "SELECT COUNT(*) AS c FROM subjects");
    if ($r) $totalSubjects = (int)(mysqli_fetch_assoc($r)['c'] ?? 0);

    foreach ($COURSES as $c) {
        $roster_c = fetchStudentsForCourse($conn, $c);
        $count = count($roster_c);
        $totalActiveStudents += $count;
        $stats = fetchCourseAttendanceStats($conn, $c, $year, $mon, $count);
        $subjCount = 0;
        $rs = mysqli_prepare($conn, "SELECT COUNT(*) AS c FROM subjects WHERE course = ?");
        mysqli_stmt_bind_param($rs, 's', $c);
        mysqli_stmt_execute($rs);
        $res = mysqli_stmt_get_result($rs);
        if ($res) $subjCount = (int)(mysqli_fetch_assoc($res)['c'] ?? 0);
        mysqli_stmt_close($rs);

        $overviewCourseStats[$c] = [
            'count' => $count,
            'rate'  => $stats['rate'],
            'subjects' => $subjCount,
        ];
    }
}

if ($view === 'roster') {
    $roster = fetchStudentsForCourse($conn, $selectedCourse);
    $courseStats = fetchCourseAttendanceStats($conn, $selectedCourse, $year, $mon, count($roster));
    $subjects = fetchSubjectsForCourse($conn, $selectedCourse);
}

if ($view === 'student') {
    $student = fetchStudentById($conn, $selectedStudentId);
    if (!$student || $student['course'] !== $selectedCourse) {
        $view = 'roster';
        $roster = fetchStudentsForCourse($conn, $selectedCourse);
        $courseStats = fetchCourseAttendanceStats($conn, $selectedCourse, $year, $mon, count($roster));
        $subjects = fetchSubjectsForCourse($conn, $selectedCourse);
    } else {
        $subjects = fetchSubjectsForCourse($conn, $selectedCourse);
        $monthDays = daysInMonthArray($year, $mon, $todayDate);
        $studentSubjectMonth = fetchStudentSubjectMonth($conn, $selectedStudentId, $year, $mon);
        $roster1 = fetchStudentsForCourse($conn, $selectedCourse);
        $cStats = fetchCourseAttendanceStats($conn, $selectedCourse, $year, $mon, count($roster1));
        $daysRecorded = $cStats['days_recorded'];
        $presentDaysForStudent = $cStats['per_student'][$selectedStudentId] ?? 0;
        $courseWideStudentRate = $daysRecorded > 0 ? round(($presentDaysForStudent / $daysRecorded) * 100) : 0;
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Attendance — Edu-PH Admin</title>
<link rel="preconnect" href="https://fonts.googleapis.com">
<link href="https://fonts.googleapis.com/css2?family=Space+Grotesk:wght@500;600;700&family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet">
<style>
  :root{
    --teal:#0f766e; --teal-dark:#0b5b54; --teal-deep:#042f2b;
    --ink:#151A33; --paper:#FFFFFF; --bg:#F5FAF9; --line:#DDEAE8;
    --sub:#5B6866; --text-3:#93A3A0; --accent:#5EEAD4;
    --ok:#0F8B6C; --ok-tint:#E6F6F1; --red:#B3261E; --red-tint:#FBEAE9;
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
  .btn-ghost{border:1px solid var(--line);background:var(--paper);color:var(--ink);border-radius:10px;padding:11px 16px;font-weight:600;font-size:13.5px;cursor:pointer;}
  .btn-ghost:hover{background:var(--bg);}

  .stat-grid{display:grid;grid-template-columns:repeat(4, 1fr);gap:18px;margin-bottom:30px;}
  .stat-card{background:var(--paper);border:1px solid var(--line);border-radius:14px;padding:22px 24px;display:flex;flex-direction:column;gap:14px;}
  .stat-icon{width:38px;height:38px;border-radius:10px;display:flex;align-items:center;justify-content:center;}
  .stat-icon svg{width:19px;height:19px;}
  .stat-label{font-size:12.5px;font-weight:600;text-transform:uppercase;letter-spacing:.04em;color:var(--sub);}
  .stat-value{font-family:'Space Grotesk',sans-serif;font-size:30px;font-weight:700;}
  .stat-foot{font-size:12.5px;color:var(--sub);}
  @media (max-width: 1180px){.stat-grid{grid-template-columns:repeat(2, 1fr);}}
  @media (max-width: 640px){.stat-grid{grid-template-columns:1fr;}}

  .section-head{display:flex;align-items:center;justify-content:space-between;margin-bottom:16px;gap:14px;flex-wrap:wrap;}
  .section-head h2{font-family:'Space Grotesk',sans-serif;font-size:17px;font-weight:700;}
  .section-head span{font-size:13px;color:var(--sub);}

  .course-grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(220px,1fr));gap:16px;}
  .course-card{background:var(--paper);border:1px solid var(--line);border-radius:14px;padding:22px 20px;text-align:left;text-decoration:none;color:var(--ink);display:flex;flex-direction:column;gap:10px;transition:border-color .15s ease, transform .12s ease, box-shadow .15s ease;}
  .course-card:hover{border-color:var(--teal);transform:translateY(-2px);box-shadow:0 10px 24px -14px rgba(15,118,110,.3);}
  .course-icon{width:42px;height:42px;border-radius:11px;display:flex;align-items:center;justify-content:center;}
  .course-icon svg{width:22px;height:22px;}
  .course-name{font-family:'Space Grotesk',sans-serif;font-weight:700;font-size:16px;}
  .course-meta-row{display:flex;justify-content:space-between;font-size:12.5px;color:var(--sub);}
  .course-rate-wrap{height:7px;background:var(--bg);border-radius:100px;overflow:hidden;}
  .course-rate-fill{height:100%;background:linear-gradient(90deg,var(--teal),var(--accent));border-radius:100px;}
  .course-rate-label{font-family:'Space Grotesk',sans-serif;font-weight:700;font-size:13px;text-align:right;}

  .back-link{display:inline-flex;align-items:center;gap:7px;color:var(--teal);text-decoration:none;font-size:13.5px;font-weight:600;margin-bottom:16px;}
  .back-link:hover{text-decoration:underline;}
  .back-link svg{width:15px;height:15px;}

  .roster-toolbar{display:flex;align-items:center;justify-content:space-between;gap:16px;flex-wrap:wrap;margin-bottom:18px;}
  .course-badge{display:flex;align-items:center;gap:10px;background:var(--paper);border:1px solid var(--line);border-radius:11px;padding:10px 16px;}
  .course-badge b{font-family:'Space Grotesk',sans-serif;font-size:15px;}
  .month-nav{display:flex;align-items:center;gap:6px;background:var(--paper);border:1px solid var(--line);border-radius:11px;padding:6px 8px;}
  .month-nav-btn{width:32px;height:32px;border-radius:8px;border:1px solid var(--line);background:var(--paper);display:flex;align-items:center;justify-content:center;cursor:pointer;color:var(--ink);transition:background .15s ease,border-color .15s ease;text-decoration:none;}
  .month-nav-btn:hover{background:var(--bg);border-color:var(--teal);color:var(--teal);}
  .month-nav-btn svg{width:16px;height:16px;}
  .month-label-wrap{display:flex;flex-direction:column;align-items:center;min-width:118px;position:relative;}
  .month-label{font-family:'Space Grotesk',sans-serif;font-weight:700;font-size:14px;}
  .month-input{position:absolute;inset:0;opacity:0;cursor:pointer;}

  .summary-row{display:flex;gap:12px;margin-bottom:18px;flex-wrap:wrap;}
  .summary-chip{display:flex;align-items:center;gap:9px;background:var(--paper);border:1px solid var(--line);border-radius:11px;padding:10px 16px;font-size:13px;}
  .summary-chip b{font-family:'Space Grotesk',sans-serif;font-size:14.5px;}

  .search-wrap-sm{position:relative;min-width:200px;}
  .search-wrap-sm svg{position:absolute;left:12px;top:50%;transform:translateY(-50%);width:15px;height:15px;color:var(--sub);}
  .search-input-sm{width:100%;padding:9px 12px 9px 34px;border:1px solid var(--line);border-radius:9px;font-family:'Inter',sans-serif;font-size:13px;outline:none;}
  .search-input-sm:focus{border-color:var(--teal);box-shadow:0 0 0 3px rgba(15,118,110,.12);}

  .table-card{background:var(--paper);border:1px solid var(--line);border-radius:14px;overflow:hidden;margin-bottom:28px;}
  table{width:100%;border-collapse:collapse;}
  thead th{text-align:left;font-size:11.5px;font-weight:700;text-transform:uppercase;letter-spacing:.04em;color:var(--sub);background:var(--bg);padding:13px 20px;border-bottom:1px solid var(--line);}
  tbody td{padding:14px 20px;font-size:13.5px;border-bottom:1px solid var(--line);vertical-align:middle;}
  tbody tr:last-child td{border-bottom:none;}
  tbody tr:hover{background:var(--bg);}
  .student-row{cursor:pointer;}
  .student-cell{display:flex;align-items:center;gap:10px;}
  .student-avatar{width:32px;height:32px;border-radius:50%;background:var(--teal-deep);color:#fff;display:flex;align-items:center;justify-content:center;font-family:'Space Grotesk',sans-serif;font-weight:700;font-size:12.5px;flex-shrink:0;}
  .student-name{font-weight:600;}
  .rate-bar-wrap{display:flex;align-items:center;gap:10px;}
  .rate-bar-track{width:100px;height:7px;background:var(--bg);border-radius:100px;overflow:hidden;}
  .rate-bar-fill{height:100%;background:linear-gradient(90deg,var(--teal),var(--accent));border-radius:100px;}
  .rate-num{font-family:'Space Grotesk',sans-serif;font-weight:700;font-size:12.5px;min-width:34px;}
  .chev{width:16px;height:16px;color:var(--text-3);}
  .empty-row td{text-align:center;color:var(--sub);padding:34px 20px;}

  .subjects-panel{background:var(--paper);border:1px solid var(--line);border-radius:14px;padding:18px 20px;margin-bottom:28px;}
  .subjects-panel h2{font-family:'Space Grotesk',sans-serif;font-size:16px;font-weight:700;margin-bottom:12px;}
  .subject-chip-list{display:flex;flex-wrap:wrap;gap:8px;margin-bottom:14px;}
  .subject-chip{display:flex;align-items:center;gap:8px;background:var(--bg);border:1px solid var(--line);border-radius:100px;padding:7px 8px 7px 14px;font-size:12.5px;font-weight:600;}
  .subject-chip .units{color:var(--sub);font-weight:500;}
  .subject-chip button{border:none;background:transparent;color:var(--sub);cursor:pointer;width:20px;height:20px;border-radius:50%;display:flex;align-items:center;justify-content:center;transition:background .15s ease,color .15s ease;}
  .subject-chip button:hover{background:var(--red-tint);color:var(--red);}
  .subject-chip button svg{width:12px;height:12px;}
  .subject-add-row{display:flex;gap:8px;flex-wrap:wrap;}
  .subject-add-row input{border:1px solid var(--line);border-radius:9px;padding:9px 12px;font-family:'Inter',sans-serif;font-size:13px;color:var(--ink);background:var(--bg);}
  .subject-add-row input[name=subject_name]{flex:1;min-width:200px;}
  .subject-add-row input[name=units]{width:90px;}
  .subject-empty{color:var(--sub);font-size:13px;margin-bottom:12px;}

  .quick-bulk{display:flex;align-items:center;gap:10px;flex-wrap:wrap;background:var(--paper);border:1px solid var(--line);border-radius:11px;padding:10px 14px;margin-bottom:18px;}
  .quick-bulk .qb-label{font-size:12.5px;color:var(--sub);font-weight:600;white-space:nowrap;}
  .quick-bulk select, .quick-bulk input[type=date]{border:1px solid var(--line);border-radius:9px;padding:7px 10px;font-size:13px;font-family:'Inter',sans-serif;color:var(--ink);}
  .bulk-btn{display:flex;align-items:center;gap:7px;border:1px solid var(--line);background:var(--paper);color:var(--ink);padding:8px 14px;border-radius:9px;font-size:12.5px;font-weight:600;cursor:pointer;white-space:nowrap;transition:background .15s ease,border-color .15s ease;}
  .bulk-btn svg{width:14px;height:14px;}
  .bulk-btn.present:hover{border-color:var(--ok);color:var(--ok);background:var(--ok-tint);}
  .bulk-btn.clear:hover{border-color:var(--red);color:var(--red);background:var(--red-tint);}

  .grid-card{background:var(--paper);border:1px solid var(--line);border-radius:14px;overflow:hidden;}
  .grid-scroll{overflow-x:auto;}
  table.excel-table{border-collapse:collapse;}
  .excel-table th, .excel-table td{border-bottom:1px solid var(--line);border-right:1px solid var(--line);white-space:nowrap;}
  .excel-table thead th{background:var(--bg);font-size:10.5px;text-transform:uppercase;letter-spacing:.03em;color:var(--sub);font-weight:700;padding:9px 4px;text-align:center;}
  .sticky-col{position:sticky;background:var(--paper);z-index:3;}
  thead .sticky-col{z-index:6;background:var(--bg);}
  .sticky-name{left:0;width:220px;min-width:220px;text-align:left !important;padding:8px 10px !important;font-weight:600;font-size:12.8px;overflow:hidden;text-overflow:ellipsis;z-index:4;}
  thead .sticky-name{z-index:6;}
  .subj-units{font-weight:500;color:var(--sub);font-size:11px;display:block;}
  .day-th{width:38px;min-width:38px;padding:6px 2px !important;}
  .day-th .dlabel{display:block;font-size:10.5px;}
  .day-th .dow{display:block;font-size:8px;color:var(--text-3);font-weight:500;text-transform:uppercase;margin-top:1px;}
  .day-th.is-weekend{background:#EAF3F1;}
  .day-th.is-today{background:#E6F6F4;color:var(--teal);}
  .day-td{width:38px;min-width:38px;text-align:center;padding:4px !important;}
  .day-td.is-weekend{background:#F6FAF9;}
  .day-td.is-today{background:#F0F9F7;}
  .day-cell{width:25px;height:25px;border-radius:7px;border:1.5px solid var(--line);background:var(--paper);display:inline-flex;align-items:center;justify-content:center;cursor:pointer;transition:all .12s ease;padding:0;}
  .day-cell svg{width:13px;height:13px;display:none;}
  .day-cell:hover{border-color:var(--teal);}
  .day-cell.checked{background:var(--ok-tint);border-color:var(--ok);}
  .day-cell.checked svg{display:block;color:var(--ok);}
  .total-th, .total-td{position:sticky;right:0;background:var(--bg);z-index:3;width:60px;min-width:60px;text-align:center;font-weight:700;font-size:12.5px;}
  thead .total-th{z-index:6;}
  .empty-row-msg td{text-align:center;color:var(--sub);padding:34px 16px !important;font-size:14px;white-space:normal !important;}

  .modal-overlay{position:fixed;inset:0;background:rgba(4,47,43,.45);display:none;align-items:center;justify-content:center;z-index:200;padding:20px;}
  .modal-overlay.open{display:flex;}
  .modal{background:var(--paper);border-radius:16px;width:100%;max-width:420px;padding:26px;max-height:90vh;overflow-y:auto;}
  .modal h3{font-family:'Space Grotesk',sans-serif;font-size:18px;margin-bottom:4px;}
  .modal p.sub{color:var(--sub);font-size:13px;margin-bottom:20px;}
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
    .roster-toolbar{flex-direction:column;align-items:stretch;}
    .quick-bulk{flex-direction:column;align-items:stretch;}
    .table-card{overflow-x:auto;}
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
    <a href="attendance.php" class="nav-item active">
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
        <div class="page-title">Attendance</div>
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

    <?php if ($view === 'overview'): ?>

      <div class="content-head">
        <div>
          <h1>Attendance Overview</h1>
          <p>All courses at a glance. Open a course to see individual students, or a student to see subject-by-subject attendance.</p>
        </div>
      </div>

      <div class="stat-grid">
        <div class="stat-card">
          <div class="stat-icon" style="background:#E6F6F1;color:#0F8B6C;">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M22 10 12 5 2 10l10 5 10-5Z"></path><path d="M6 12v5c0 1.5 2.7 3 6 3s6-1.5 6-3v-5"></path></svg>
          </div>
          <div class="stat-label">Active Students</div>
          <div class="stat-value"><?php echo number_format($totalActiveStudents); ?></div>
          <div class="stat-foot">Across all courses</div>
        </div>
        <div class="stat-card">
          <div class="stat-icon" style="background:#E6F6F4;color:#0f766e;">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="m9 12 2 2 4-4"></path><circle cx="12" cy="12" r="10"></circle></svg>
          </div>
          <div class="stat-label">Present Today</div>
          <div class="stat-value"><?php echo number_format($totalPresentToday); ?></div>
          <div class="stat-foot"><?php echo date('F j, Y', strtotime($todayDate)); ?></div>
        </div>
        <div class="stat-card">
          <div class="stat-icon" style="background:#FBF1E3;color:#B45309;">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M4 19.5A2.5 2.5 0 0 1 6.5 17H20"></path><path d="M6.5 2H20v20H6.5A2.5 2.5 0 0 1 4 19.5v-15A2.5 2.5 0 0 1 6.5 2z"></path></svg>
          </div>
          <div class="stat-label">Subjects</div>
          <div class="stat-value"><?php echo number_format($totalSubjects); ?></div>
          <div class="stat-foot">Defined across all courses</div>
        </div>
        <div class="stat-card">
          <div class="stat-icon" style="background:#FBEAE9;color:#B3261E;">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="4" width="18" height="18" rx="2"></rect><line x1="16" y1="2" x2="16" y2="6"></line><line x1="8" y1="2" x2="8" y2="6"></line><line x1="3" y1="10" x2="21" y2="10"></line></svg>
          </div>
          <div class="stat-label">Viewing Month</div>
          <div class="stat-value" style="font-size:22px;"><?php echo htmlspecialchars($monthLabel); ?></div>
          <div class="stat-foot">Course-level attendance rate below</div>
        </div>
      </div>

      <div class="section-head">
        <h2>Courses</h2>
        <span>Tap a course to open its roster</span>
      </div>
      <div class="course-grid">
        <?php foreach ($COURSES as $c): $meta = $courseMeta[$c]; $st = $overviewCourseStats[$c]; ?>
          <a class="course-card" href="attendance.php?course=<?php echo urlencode($c); ?>&month=<?php echo urlencode($selectedMonth); ?>">
            <div class="course-icon" style="background:<?php echo $meta['tint']; ?>;color:<?php echo $meta['color']; ?>;">
              <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M22 10 12 5 2 10l10 5 10-5Z"></path><path d="M6 12v5c0 1.5 2.7 3 6 3s6-1.5 6-3v-5"></path></svg>
            </div>
            <div class="course-name"><?php echo $c; ?></div>
            <div class="course-meta-row">
              <span><?php echo $st['count']; ?> student<?php echo $st['count'] === 1 ? '' : 's'; ?></span>
              <span><?php echo $st['subjects']; ?> subject<?php echo $st['subjects'] === 1 ? '' : 's'; ?></span>
            </div>
            <div class="course-rate-wrap"><div class="course-rate-fill" style="width:<?php echo $st['rate']; ?>%;"></div></div>
            <div class="course-rate-label"><?php echo $st['rate']; ?>% this month</div>
          </a>
        <?php endforeach; ?>
      </div>

    <?php elseif ($view === 'roster'): ?>

      <a class="back-link" href="attendance.php">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M19 12H5"></path><path d="m12 19-7-7 7-7"></path></svg>
        All Courses
      </a>

      <div class="content-head">
        <div>
          <h1><?php echo htmlspecialchars($selectedCourse); ?> Attendance</h1>
          <p>Course-level attendance rate comes from what instructors record. Tap a student to open their subject-by-subject breakdown.</p>
        </div>
      </div>

      <div class="roster-toolbar">
        <div class="course-badge">
          <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="#0f766e" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="4" width="18" height="18" rx="2"></rect><line x1="16" y1="2" x2="16" y2="6"></line><line x1="8" y1="2" x2="8" y2="6"></line><line x1="3" y1="10" x2="21" y2="10"></line></svg>
          <b><?php echo htmlspecialchars($selectedCourse); ?></b>
        </div>
        <div class="month-nav">
          <a class="month-nav-btn" href="attendance.php?course=<?php echo urlencode($selectedCourse); ?>&month=<?php echo urlencode($prevMonth); ?>" aria-label="Previous month">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="m15 18-6-6 6-6"></path></svg>
          </a>
          <div class="month-label-wrap">
            <span class="month-label"><?php echo htmlspecialchars($monthLabel); ?></span>
            <input type="month" class="month-input" id="monthInput" value="<?php echo htmlspecialchars($selectedMonth); ?>">
          </div>
          <a class="month-nav-btn" href="attendance.php?course=<?php echo urlencode($selectedCourse); ?>&month=<?php echo urlencode($nextMonth); ?>" aria-label="Next month">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="m9 18 6-6-6-6"></path></svg>
          </a>
        </div>
        <div class="search-wrap-sm">
          <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="11" cy="11" r="8"></circle><line x1="21" y1="21" x2="16.65" y2="16.65"></line></svg>
          <input type="text" id="rosterSearch" class="search-input-sm" placeholder="Filter by name...">
        </div>
      </div>

      <div class="summary-row">
        <div class="summary-chip">Students: <b><?php echo count($roster); ?></b></div>
        <div class="summary-chip">Class days recorded: <b><?php echo $courseStats['days_recorded']; ?></b></div>
        <div class="summary-chip">Present marks: <b><?php echo $courseStats['present_marks']; ?></b></div>
        <div class="summary-chip">Course attendance rate: <b><?php echo $courseStats['rate']; ?>%</b></div>
      </div>

      <div class="subjects-panel">
        <h2>Subjects under <?php echo htmlspecialchars($selectedCourse); ?></h2>
        <?php if (empty($subjects)): ?>
          <div class="subject-empty">No subjects defined yet for this course. Add one below.</div>
        <?php else: ?>
          <div class="subject-chip-list" id="subjectChipList">
            <?php foreach ($subjects as $sub): ?>
              <span class="subject-chip" data-subject-id="<?php echo (int)$sub['id']; ?>">
                <?php echo htmlspecialchars($sub['subject_name']); ?>
                <?php if ($sub['units'] !== null): ?><span class="units">· <?php echo rtrim(rtrim(number_format((float)$sub['units'], 1), '0'), '.'); ?>u</span><?php endif; ?>
                <button type="button" class="del-subject-btn" data-id="<?php echo (int)$sub['id']; ?>" title="Delete subject">
                  <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><path d="M18 6 6 18"></path><path d="m6 6 12 12"></path></svg>
                </button>
              </span>
            <?php endforeach; ?>
          </div>
        <?php endif; ?>
        <form class="subject-add-row" id="addSubjectForm">
          <input type="text" name="subject_name" placeholder="New subject name" maxlength="150" required>
          <input type="number" name="units" placeholder="Units" min="0" step="0.5">
          <button type="submit" class="btn-primary">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><line x1="12" y1="5" x2="12" y2="19"></line><line x1="5" y1="12" x2="19" y2="12"></line></svg>
            Add Subject
          </button>
        </form>
      </div>

      <div class="table-card">
        <table id="rosterTable">
          <thead>
            <tr>
              <th>Student</th>
              <th>Class days recorded</th>
              <th>Attendance rate</th>
              <th></th>
            </tr>
          </thead>
          <tbody>
            <?php if (empty($roster)): ?>
              <tr class="empty-row"><td colspan="4">No active students found for this course.</td></tr>
            <?php else: foreach ($roster as $s):
                $sid = (int)$s['id'];
                $present = $courseStats['per_student'][$sid] ?? 0;
                $rate = $courseStats['days_recorded'] > 0 ? round(($present / $courseStats['days_recorded']) * 100) : 0;
                $rate = max(0, min(100, $rate));
                $displayName = studentDisplayName($s);
                $initial = strtoupper(substr($s['first_name'], 0, 1));
            ?>
              <tr class="student-row" data-search="<?php echo htmlspecialchars(strtolower($s['last_name'] . ' ' . $s['first_name'] . ' ' . $s['middle_name'])); ?>"
                  onclick="window.location.href='attendance.php?course=<?php echo urlencode($selectedCourse); ?>&student_id=<?php echo $sid; ?>&month=<?php echo urlencode($selectedMonth); ?>'">
                <td>
                  <div class="student-cell">
                    <div class="student-avatar"><?php echo htmlspecialchars($initial); ?></div>
                    <div class="student-name"><?php echo htmlspecialchars($displayName); ?></div>
                  </div>
                </td>
                <td><?php echo $courseStats['days_recorded']; ?></td>
                <td>
                  <div class="rate-bar-wrap">
                    <div class="rate-bar-track"><div class="rate-bar-fill" style="width:<?php echo $rate; ?>%;"></div></div>
                    <div class="rate-num"><?php echo $rate; ?>%</div>
                  </div>
                </td>
                <td>
                  <svg class="chev" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="m9 18 6-6-6-6"></path></svg>
                </td>
              </tr>
            <?php endforeach; endif; ?>
          </tbody>
        </table>
      </div>

    <?php elseif ($view === 'student'): ?>

      <a class="back-link" href="attendance.php?course=<?php echo urlencode($selectedCourse); ?>&month=<?php echo urlencode($selectedMonth); ?>">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M19 12H5"></path><path d="m12 19-7-7 7-7"></path></svg>
        <?php echo htmlspecialchars($selectedCourse); ?> Roster
      </a>

      <div class="content-head">
        <div>
          <h1><?php echo htmlspecialchars(studentDisplayName($student)); ?></h1>
          <p><?php echo htmlspecialchars($selectedCourse); ?> · Subject-by-subject attendance for <?php echo htmlspecialchars($monthLabel); ?>.</p>
        </div>
      </div>

      <div class="roster-toolbar">
        <div class="course-badge">
          <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="#0f766e" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="4" width="18" height="18" rx="2"></rect><line x1="16" y1="2" x2="16" y2="6"></line><line x1="8" y1="2" x2="8" y2="6"></line><line x1="3" y1="10" x2="21" y2="10"></line></svg>
          <b><?php echo htmlspecialchars($selectedCourse); ?></b>
        </div>
        <div class="month-nav">
          <a class="month-nav-btn" href="attendance.php?course=<?php echo urlencode($selectedCourse); ?>&student_id=<?php echo $selectedStudentId; ?>&month=<?php echo urlencode($prevMonth); ?>" aria-label="Previous month">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="m15 18-6-6 6-6"></path></svg>
          </a>
          <div class="month-label-wrap">
            <span class="month-label"><?php echo htmlspecialchars($monthLabel); ?></span>
            <input type="month" class="month-input" id="monthInput" value="<?php echo htmlspecialchars($selectedMonth); ?>">
          </div>
          <a class="month-nav-btn" href="attendance.php?course=<?php echo urlencode($selectedCourse); ?>&student_id=<?php echo $selectedStudentId; ?>&month=<?php echo urlencode($nextMonth); ?>" aria-label="Next month">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="m9 18 6-6-6-6"></path></svg>
          </a>
        </div>
      </div>

      <div class="summary-row">
        <div class="summary-chip">Subjects tracked: <b><?php echo count($subjects); ?></b></div>
        <div class="summary-chip">Course-level attendance rate: <b><?php echo $courseWideStudentRate; ?>%</b></div>
        <div class="summary-chip">(from instructor's daily check-ins, this month)</div>
      </div>

      <?php if (empty($subjects)): ?>
        <div class="grid-card"><div class="empty-row-msg" style="padding:34px 20px;text-align:center;color:var(--sub);">No subjects defined yet for <?php echo htmlspecialchars($selectedCourse); ?>. Go back to the roster to add subjects, then return here to mark this student's subject attendance.</div></div>
      <?php else: ?>

      <div class="quick-bulk">
        <span class="qb-label">Quick mark for whole class, on:</span>
        <select id="bulkSubject">
          <?php foreach ($subjects as $sub): ?>
            <option value="<?php echo (int)$sub['id']; ?>"><?php echo htmlspecialchars($sub['subject_name']); ?></option>
          <?php endforeach; ?>
        </select>
        <input type="date" id="bulkDate" min="<?php echo sprintf('%04d-%02d-01', $year, $mon); ?>" max="<?php echo date('Y-m-t', strtotime(sprintf('%04d-%02d-01', $year, $mon))); ?>" value="<?php echo ($todayDate >= sprintf('%04d-%02d-01', $year, $mon) && $todayDate <= date('Y-m-t', strtotime(sprintf('%04d-%02d-01', $year, $mon)))) ? $todayDate : sprintf('%04d-%02d-01', $year, $mon); ?>">
        <button type="button" class="bulk-btn present" id="bulkPresent">
          <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M20 6 9 17l-5-5"></path></svg>
          Mark All Present
        </button>
        <button type="button" class="bulk-btn clear" id="bulkClear">
          <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M18 6 6 18"></path><path d="m6 6 12 12"></path></svg>
          Clear Day
        </button>
      </div>

      <div class="grid-card">
        <div class="grid-scroll">
          <table class="excel-table">
            <thead>
              <tr>
                <th class="sticky-col sticky-name" style="text-align:left;">Subject</th>
                <?php foreach ($monthDays as $d): ?>
                  <th class="day-th<?php echo $d['is_weekend'] ? ' is-weekend' : ''; ?><?php echo $d['is_today'] ? ' is-today' : ''; ?>">
                    <span class="dlabel"><?php echo $d['label']; ?></span>
                    <span class="dow"><?php echo $d['dow']; ?></span>
                  </th>
                <?php endforeach; ?>
                <th class="total-th">Total</th>
              </tr>
            </thead>
            <tbody id="gridBody">
              <?php foreach ($subjects as $sub):
                  $subId = (int)$sub['id'];
                  $checkedDays = $studentSubjectMonth[$subId] ?? [];
                  $rowTotal = count($checkedDays);
              ?>
                <tr data-subject-id="<?php echo $subId; ?>">
                  <td class="sticky-col sticky-name" title="<?php echo htmlspecialchars($sub['subject_name']); ?>">
                    <?php echo htmlspecialchars($sub['subject_name']); ?>
                    <?php if ($sub['units'] !== null): ?><span class="subj-units"><?php echo rtrim(rtrim(number_format((float)$sub['units'], 1), '0'), '.'); ?> units</span><?php endif; ?>
                  </td>
                  <?php foreach ($monthDays as $d):
                      $isChecked = isset($checkedDays[$d['day']]);
                  ?>
                    <td class="day-td<?php echo $d['is_weekend'] ? ' is-weekend' : ''; ?><?php echo $d['is_today'] ? ' is-today' : ''; ?>">
                      <button type="button" class="day-cell<?php echo $isChecked ? ' checked' : ''; ?>" data-date="<?php echo $d['date']; ?>">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3" stroke-linecap="round" stroke-linejoin="round"><path d="M20 6 9 17l-5-5"></path></svg>
                      </button>
                    </td>
                  <?php endforeach; ?>
                  <td class="total-td"><b><?php echo $rowTotal; ?></b></td>
                </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        </div>
      </div>

      <?php endif; ?>

    <?php endif; ?>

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

  const monthInputEl = document.getElementById('monthInput');
  if (monthInputEl) {
    monthInputEl.addEventListener('change', () => {
      if (!monthInputEl.value) return;
      const url = new URL(window.location.href);
      url.searchParams.set('month', monthInputEl.value);
      window.location.href = url.toString();
    });
  }

  <?php if ($view === 'roster'): ?>
  const COURSE = <?php echo json_encode($selectedCourse); ?>;

  const rosterSearch = document.getElementById('rosterSearch');
  rosterSearch.addEventListener('input', () => {
    const q = rosterSearch.value.trim().toLowerCase();
    document.querySelectorAll('#rosterTable tbody tr[data-search]').forEach(row => {
      row.style.display = (q !== '' && !row.dataset.search.includes(q)) ? 'none' : '';
    });
  });

  const addSubjectForm = document.getElementById('addSubjectForm');
  addSubjectForm.addEventListener('submit', async (e) => {
    e.preventDefault();
    const nameInput = addSubjectForm.querySelector('input[name=subject_name]');
    const unitsInput = addSubjectForm.querySelector('input[name=units]');
    const name = nameInput.value.trim();
    if (!name) return;

    const submitBtn = addSubjectForm.querySelector('button[type=submit]');
    submitBtn.disabled = true;

    try {
      const res = await fetch('attendance.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
        body: 'ajax=add_subject&course=' + encodeURIComponent(COURSE) + '&subject_name=' + encodeURIComponent(name) + '&units=' + encodeURIComponent(unitsInput.value || '')
      });
      const data = await res.json();
      if (!data.success) {
        alert(data.error || 'Could not add subject.');
        return;
      }
      window.location.reload();
    } catch (err) {
      alert('Network error. Please try again.');
    } finally {
      submitBtn.disabled = false;
    }
  });

  const subjectChipList = document.getElementById('subjectChipList');
  if (subjectChipList) {
    subjectChipList.addEventListener('click', async (e) => {
      const btn = e.target.closest('.del-subject-btn');
      if (!btn) return;
      if (!confirm('Delete this subject? Its attendance records will also be removed.')) return;
      btn.disabled = true;
      try {
        const res = await fetch('attendance.php', {
          method: 'POST',
          headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
          body: 'ajax=delete_subject&subject_id=' + encodeURIComponent(btn.dataset.id)
        });
        const data = await res.json();
        if (data.success) {
          window.location.reload();
        } else {
          alert(data.error || 'Could not delete subject.');
          btn.disabled = false;
        }
      } catch (err) {
        alert('Network error. Please try again.');
        btn.disabled = false;
      }
    });
  }
  <?php endif; ?>

  <?php if ($view === 'student'): ?>
  const COURSE = <?php echo json_encode($selectedCourse); ?>;
  const STUDENT_ID = <?php echo (int)$selectedStudentId; ?>;

  const gridBody = document.getElementById('gridBody');
  if (gridBody) {
    gridBody.addEventListener('click', (e) => {
      const cell = e.target.closest('.day-cell');
      if (!cell) return;
      const row = cell.closest('tr');
      const subjectId = row.dataset.subjectId;
      const date = cell.dataset.date;
      const wasChecked = cell.classList.contains('checked');
      const newStatus = wasChecked ? 'clear' : 'present';

      cell.style.opacity = '.5';

      fetch('attendance.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
        body: 'ajax=mark_subject&student_id=' + encodeURIComponent(STUDENT_ID) + '&subject_id=' + encodeURIComponent(subjectId) + '&course=' + encodeURIComponent(COURSE) + '&date=' + encodeURIComponent(date) + '&status=' + encodeURIComponent(newStatus)
      })
      .then(r => r.json())
      .then(data => {
        cell.style.opacity = '';
        if (!data.success) return;
        cell.classList.toggle('checked', !wasChecked);
        const totalCell = row.querySelector('.total-td b');
        let total = parseInt(totalCell.textContent, 10) || 0;
        total += wasChecked ? -1 : 1;
        totalCell.textContent = total;
      })
      .catch(() => { cell.style.opacity = ''; });
    });
  }

  const bulkPresentBtn = document.getElementById('bulkPresent');
  const bulkClearBtn = document.getElementById('bulkClear');
  function bulkSubjectAction(status){
    const subjectId = document.getElementById('bulkSubject').value;
    const dateVal = document.getElementById('bulkDate').value;
    if (!dateVal || !subjectId) return;
    const label = status === 'present' ? 'mark the whole class present' : 'clear all marks';
    if (!confirm('Are you sure you want to ' + label + ' for this subject on ' + dateVal + '?')) return;

    fetch('attendance.php', {
      method: 'POST',
      headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
      body: 'ajax=bulk_subject&subject_id=' + encodeURIComponent(subjectId) + '&course=' + encodeURIComponent(COURSE) + '&date=' + encodeURIComponent(dateVal) + '&status=' + encodeURIComponent(status)
    })
    .then(r => r.json())
    .then(data => { if (data.success) window.location.reload(); })
    .catch(() => {});
  }
  if (bulkPresentBtn) bulkPresentBtn.addEventListener('click', () => bulkSubjectAction('present'));
  if (bulkClearBtn) bulkClearBtn.addEventListener('click', () => bulkSubjectAction('clear'));
  <?php endif; ?>
</script>
</body>
</html>