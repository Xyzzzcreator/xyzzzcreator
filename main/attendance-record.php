<?php
session_start();
require_once __DIR__ . '/../db.php';
if (empty($_SESSION['instructor_id'])) {
    header('Location: ../auth/login.php');
    exit;
}

date_default_timezone_set('Asia/Manila');

$instructorName = $_SESSION['instructor_name'] ?? 'Instructor';
$instructorId   = (int)$_SESSION['instructor_id'];

function ensureAttendanceTable($conn) {
    mysqli_query($conn, "CREATE TABLE IF NOT EXISTS attendance (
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
function ensureSubjectsTable($conn) {
    mysqli_query($conn, "CREATE TABLE IF NOT EXISTS subjects (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        course ENUM('BSIT','BEED','BSCRIM','BSA','BSBA') NOT NULL,
        subject_name VARCHAR(150) NOT NULL,
        units DECIMAL(3,1) NULL,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        INDEX idx_subjects_course (course)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
}
function ensureSubjectAttendanceTable($conn) {
    mysqli_query($conn, "CREATE TABLE IF NOT EXISTS subject_attendance (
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
ensureAttendanceTable($conn);
ensureSubjectsTable($conn);
ensureSubjectAttendanceTable($conn);
ensureInstructorStudentsTable($conn);

function getCourses($conn, $instructorId) {
    $courses = [];
    $stmt = mysqli_prepare($conn, "SELECT s.course, COUNT(*) AS cnt
        FROM students s
        INNER JOIN instructor_students isx ON isx.student_id = s.id
        WHERE isx.users_id = ? AND s.course IS NOT NULL AND TRIM(s.course) != '' AND LOWER(s.status) = 'active'
        GROUP BY s.course
        ORDER BY s.course ASC");
    mysqli_stmt_bind_param($stmt, 'i', $instructorId);
    mysqli_stmt_execute($stmt);
    $result = mysqli_stmt_get_result($stmt);
    while ($row = mysqli_fetch_assoc($result)) {
        $courses[] = $row;
    }
    mysqli_stmt_close($stmt);
    return $courses;
}

function fetchRoster($conn, $course, $instructorId) {
    $rows = [];
    $stmt = mysqli_prepare($conn, "SELECT s.id, s.first_name, s.middle_name, s.last_name
        FROM students s
        INNER JOIN instructor_students isx ON isx.student_id = s.id
        WHERE s.course = ? AND LOWER(s.status) = 'active' AND isx.users_id = ?
        ORDER BY s.last_name ASC, s.first_name ASC");
    mysqli_stmt_bind_param($stmt, 'si', $course, $instructorId);
    mysqli_stmt_execute($stmt);
    $result = mysqli_stmt_get_result($stmt);
    while ($row = mysqli_fetch_assoc($result)) {
        $rows[] = $row;
    }
    mysqli_stmt_close($stmt);
    return $rows;
}

function isStudentAssignedToInstructor($conn, $studentId, $instructorId) {
    $stmt = mysqli_prepare($conn, "SELECT id FROM instructor_students WHERE student_id = ? AND users_id = ? LIMIT 1");
    mysqli_stmt_bind_param($stmt, 'ii', $studentId, $instructorId);
    mysqli_stmt_execute($stmt);
    $result = mysqli_stmt_get_result($stmt);
    $row = mysqli_fetch_assoc($result);
    mysqli_stmt_close($stmt);
    return (bool)$row;
}

function fetchSubjectsForCourse($conn, $course) {
    $rows = [];
    $stmt = mysqli_prepare($conn, "SELECT id, subject_name, units FROM subjects WHERE course = ? ORDER BY subject_name ASC");
    mysqli_stmt_bind_param($stmt, 's', $course);
    mysqli_stmt_execute($stmt);
    $result = mysqli_stmt_get_result($stmt);
    while ($row = mysqli_fetch_assoc($result)) {
        $rows[] = $row;
    }
    mysqli_stmt_close($stmt);
    return $rows;
}

function fetchSubjectById($conn, $subjectId) {
    $stmt = mysqli_prepare($conn, "SELECT id, course, subject_name, units FROM subjects WHERE id = ? LIMIT 1");
    mysqli_stmt_bind_param($stmt, 'i', $subjectId);
    mysqli_stmt_execute($stmt);
    $result = mysqli_stmt_get_result($stmt);
    $row = mysqli_fetch_assoc($result);
    mysqli_stmt_close($stmt);
    return $row ?: null;
}

function middleInitial($middlename) {
    $m = trim((string)$middlename);
    if ($m === '') return '';
    return strtoupper(substr($m, 0, 1)) . '.';
}

function daysInMonthArray($year, $mon) {
    $days = [];
    $total = (int)date('t', mktime(0, 0, 0, $mon, 1, $year));
    for ($d = 1; $d <= $total; $d++) {
        $ts = mktime(0, 0, 0, $mon, $d, $year);
        $days[] = [
            'day'        => $d,
            'date'       => sprintf('%04d-%02d-%02d', $year, $mon, $d),
            'label'      => date('m/d', $ts),
            'dow'        => date('D', $ts),
            'is_weekend' => in_array((int)date('N', $ts), [6, 7], true),
        ];
    }
    return $days;
}

function fetchMonthAttendance($conn, $subjectId, $year, $mon) {
    $map = [];
    $start = sprintf('%04d-%02d-01', $year, $mon);
    $end   = date('Y-m-t', strtotime($start));
    $stmt = mysqli_prepare($conn, "SELECT student_id, DAY(attendance_date) AS d
        FROM subject_attendance
        WHERE subject_id = ? AND status = 'present' AND attendance_date BETWEEN ? AND ?");
    mysqli_stmt_bind_param($stmt, 'iss', $subjectId, $start, $end);
    mysqli_stmt_execute($stmt);
    $result = mysqli_stmt_get_result($stmt);
    while ($row = mysqli_fetch_assoc($result)) {
        $sid = (int)$row['student_id'];
        $d   = (int)$row['d'];
        if (!isset($map[$sid])) $map[$sid] = [];
        $map[$sid][$d] = true;
    }
    mysqli_stmt_close($stmt);
    return $map;
}

function getMonthsWithData($conn, $subjectId) {
    $months = [];
    $stmt = mysqli_prepare($conn, "SELECT DATE_FORMAT(attendance_date, '%Y-%m') AS ym,
            COUNT(DISTINCT attendance_date) AS days_recorded,
            COUNT(*) AS present_marks
        FROM subject_attendance
        WHERE subject_id = ? AND status = 'present'
        GROUP BY ym
        ORDER BY ym DESC");
    mysqli_stmt_bind_param($stmt, 'i', $subjectId);
    mysqli_stmt_execute($stmt);
    $result = mysqli_stmt_get_result($stmt);
    while ($row = mysqli_fetch_assoc($result)) {
        $months[] = $row;
    }
    mysqli_stmt_close($stmt);
    return $months;
}

if (isset($_POST['ajax']) && $_POST['ajax'] === 'mark') {
    header('Content-Type: application/json');
    $studentId = (int)($_POST['student_id'] ?? 0);
    $subjectId = (int)($_POST['subject_id'] ?? 0);
    $date      = trim($_POST['date'] ?? '');
    $status    = trim($_POST['status'] ?? '');

    $subject = $subjectId ? fetchSubjectById($conn, $subjectId) : null;

    if (!$studentId || !$subject || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || !in_array($status, ['present', 'clear'], true)) {
        echo json_encode(['success' => false, 'error' => 'Invalid request']);
        exit;
    }
    if (!isStudentAssignedToInstructor($conn, $studentId, $instructorId)) {
        echo json_encode(['success' => false, 'error' => 'This student is not assigned to you']);
        exit;
    }
    $course = $subject['course'];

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
    mysqli_stmt_bind_param($stmt, 'iissi', $studentId, $subjectId, $course, $date, $instructorId);
    $ok = mysqli_stmt_execute($stmt);
    mysqli_stmt_close($stmt);

    echo json_encode(['success' => (bool)$ok, 'status' => 'present']);
    exit;
}

if (isset($_POST['ajax']) && $_POST['ajax'] === 'bulk') {
    header('Content-Type: application/json');
    $subjectId = (int)($_POST['subject_id'] ?? 0);
    $date      = trim($_POST['date'] ?? '');
    $status    = trim($_POST['status'] ?? '');

    $subject = $subjectId ? fetchSubjectById($conn, $subjectId) : null;

    if (!$subject || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || !in_array($status, ['present', 'clear'], true)) {
        echo json_encode(['success' => false, 'error' => 'Invalid request']);
        exit;
    }
    $course = $subject['course'];
    $roster = fetchRoster($conn, $course, $instructorId);

    if ($status === 'clear') {
        $stmt = mysqli_prepare($conn, "DELETE FROM subject_attendance WHERE student_id = ? AND subject_id = ? AND attendance_date = ?");
        foreach ($roster as $s) {
            $sid = (int)$s['id'];
            mysqli_stmt_bind_param($stmt, 'iis', $sid, $subjectId, $date);
            mysqli_stmt_execute($stmt);
        }
        mysqli_stmt_close($stmt);
        echo json_encode(['success' => true]);
        exit;
    }

    $stmt = mysqli_prepare($conn, "INSERT INTO subject_attendance (student_id, subject_id, course, attendance_date, status, marked_by)
        VALUES (?, ?, ?, ?, 'present', ?)
        ON DUPLICATE KEY UPDATE status = 'present', marked_by = VALUES(marked_by), updated_at = CURRENT_TIMESTAMP");
    foreach ($roster as $s) {
        $sid = (int)$s['id'];
        mysqli_stmt_bind_param($stmt, 'iissi', $sid, $subjectId, $course, $date, $instructorId);
        mysqli_stmt_execute($stmt);
    }
    mysqli_stmt_close($stmt);

    echo json_encode(['success' => true, 'count' => count($roster)]);
    exit;
}

$courses        = getCourses($conn, $instructorId);
$selectedCourse = isset($_GET['course']) ? trim($_GET['course']) : '';
$selectedMonth  = isset($_GET['month']) && preg_match('/^\d{4}-\d{2}$/', $_GET['month']) ? $_GET['month'] : date('Y-m');

$year = (int)substr($selectedMonth, 0, 4);
$mon  = (int)substr($selectedMonth, 5, 2);

$subjects       = [];
$selectedSubjectId = 0;
$selectedSubject   = null;

$roster        = [];
$monthDays     = [];
$monthMap      = [];
$monthsHistory = [];
$presentMarksThisMonth = 0;
$daysRecordedThisMonth = 0;
$monthRate = 0;

$courseIsValidForInstructor = false;
if ($selectedCourse !== '') {
    foreach ($courses as $c) {
        if ($c['course'] === $selectedCourse) { $courseIsValidForInstructor = true; break; }
    }
}

if ($selectedCourse !== '' && $courseIsValidForInstructor) {
    $subjects = fetchSubjectsForCourse($conn, $selectedCourse);
    $roster = fetchRoster($conn, $selectedCourse, $instructorId);

    if (!empty($subjects) && !empty($roster)) {
        $requestedSubjectId = isset($_GET['subject']) ? (int)$_GET['subject'] : 0;
        $validIds = array_column($subjects, 'id');
        $selectedSubjectId = in_array($requestedSubjectId, $validIds, true) ? $requestedSubjectId : (int)$subjects[0]['id'];
        foreach ($subjects as $sub) {
            if ((int)$sub['id'] === $selectedSubjectId) { $selectedSubject = $sub; break; }
        }
    }

    if ($selectedSubject) {
        $monthDays = daysInMonthArray($year, $mon);
        $monthMap  = fetchMonthAttendance($conn, $selectedSubjectId, $year, $mon);
        $monthsHistory = getMonthsWithData($conn, $selectedSubjectId);

        $daysWithRecords = [];
        foreach ($monthMap as $sid => $days) {
            $presentMarksThisMonth += count($days);
            foreach (array_keys($days) as $d) $daysWithRecords[$d] = true;
        }
        $daysRecordedThisMonth = count($daysWithRecords);
        $rosterCount = count($roster);
        if ($daysRecordedThisMonth > 0 && $rosterCount > 0) {
            $monthRate = round(($presentMarksThisMonth / ($daysRecordedThisMonth * $rosterCount)) * 100);
        }
    }
}

$todayDate = date('Y-m-d');
$monthLabel = date('F Y', mktime(0, 0, 0, $mon, 1, $year));
$prevMonth  = date('Y-m', mktime(0, 0, 0, $mon - 1, 1, $year));
$nextMonth  = date('Y-m', mktime(0, 0, 0, $mon + 1, 1, $year));
$monthStart = sprintf('%04d-%02d-01', $year, $mon);
$monthEnd   = date('Y-m-t', strtotime($monthStart));
$defaultBulkDate = ($todayDate >= $monthStart && $todayDate <= $monthEnd) ? $todayDate : $monthStart;
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Attendance Record — Edu-PH</title>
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
    --text-3:#93A3A0;
    --accent:#5EEAD4;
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
  .content-head{margin-bottom:26px;}
  .content-head h1{font-family:'Space Grotesk',sans-serif;font-size:24px;font-weight:700;margin-bottom:6px;}
  .content-head p{color:var(--sub);font-size:14.5px;}

  .course-grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(190px,1fr));gap:16px;}
  .course-card{background:var(--paper);border:1px solid var(--line);border-radius:14px;padding:22px 20px;text-align:left;text-decoration:none;color:var(--ink);display:flex;flex-direction:column;gap:10px;transition:border-color .15s ease, transform .12s ease, box-shadow .15s ease;}
  .course-card:hover{border-color:var(--teal);transform:translateY(-2px);box-shadow:0 10px 24px -14px rgba(15,118,110,.3);}
  .course-icon{width:42px;height:42px;border-radius:11px;background:#E6F6F4;color:var(--teal);display:flex;align-items:center;justify-content:center;}
  .course-icon svg{width:22px;height:22px;}
  .course-name{font-family:'Space Grotesk',sans-serif;font-weight:700;font-size:16px;}
  .course-count{font-size:13px;color:var(--sub);}
  .empty-state{background:var(--paper);border:1px dashed var(--line);border-radius:14px;padding:40px 20px;text-align:center;color:var(--sub);font-size:14px;line-height:1.6;}
  .empty-state b{color:var(--ink);}

  .back-link{display:inline-flex;align-items:center;gap:7px;color:var(--teal);text-decoration:none;font-size:13.5px;font-weight:600;margin-bottom:16px;}
  .back-link:hover{text-decoration:underline;}
  .back-link svg{width:15px;height:15px;}

  .roster-toolbar{display:flex;align-items:center;justify-content:space-between;gap:16px;flex-wrap:wrap;margin-bottom:18px;}
  .course-badge{display:flex;align-items:center;gap:10px;background:var(--paper);border:1px solid var(--line);border-radius:11px;padding:10px 16px;}
  .course-badge b{font-family:'Space Grotesk',sans-serif;font-size:15px;}

  .subject-select-wrap{display:flex;align-items:center;gap:9px;background:var(--paper);border:1px solid var(--line);border-radius:11px;padding:8px 14px;}
  .subject-select-wrap label{font-size:12px;font-weight:600;color:var(--sub);white-space:nowrap;}
  .subject-select-wrap select{border:none;background:transparent;font-family:'Space Grotesk',sans-serif;font-weight:700;font-size:14px;color:var(--ink);cursor:pointer;outline:none;max-width:220px;}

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

  .quick-bulk{display:flex;align-items:center;gap:10px;flex-wrap:wrap;background:var(--paper);border:1px solid var(--line);border-radius:11px;padding:10px 14px;margin-bottom:18px;}
  .quick-bulk .qb-label{font-size:12.5px;color:var(--sub);font-weight:600;white-space:nowrap;}
  .quick-bulk input[type=date]{border:1px solid var(--line);border-radius:9px;padding:7px 10px;font-size:13px;font-family:'Inter',sans-serif;color:var(--ink);}
  .bulk-btn{display:flex;align-items:center;gap:7px;border:1px solid var(--line);background:var(--paper);color:var(--ink);padding:8px 14px;border-radius:9px;font-size:12.5px;font-weight:600;cursor:pointer;white-space:nowrap;transition:background .15s ease,border-color .15s ease;}
  .bulk-btn svg{width:14px;height:14px;}
  .bulk-btn.present:hover{border-color:var(--ok);color:var(--ok);background:var(--ok-tint);}
  .bulk-btn.clear:hover{border-color:var(--red);color:var(--red);background:var(--red-tint);}

  .search-wrap-sm{position:relative;min-width:200px;}
  .search-wrap-sm svg{position:absolute;left:12px;top:50%;transform:translateY(-50%);width:15px;height:15px;color:var(--sub);}
  .search-input-sm{width:100%;padding:9px 12px 9px 34px;border:1px solid var(--line);border-radius:9px;font-family:'Inter',sans-serif;font-size:13px;outline:none;}
  .search-input-sm:focus{border-color:var(--teal);box-shadow:0 0 0 3px rgba(15,118,110,.12);}

  .grid-card{background:var(--paper);border:1px solid var(--line);border-radius:14px;overflow:hidden;}
  .grid-scroll{overflow-x:auto;}
  table.excel-table{border-collapse:collapse;}
  .excel-table th, .excel-table td{border-bottom:1px solid var(--line);border-right:1px solid var(--line);white-space:nowrap;}
  .excel-table thead th{background:var(--bg);font-size:10.5px;text-transform:uppercase;letter-spacing:.03em;color:var(--sub);font-weight:700;padding:9px 4px;text-align:center;}
  .sticky-col{position:sticky;background:var(--paper);z-index:3;}
  thead .sticky-col{z-index:6;background:var(--bg);}
  .sticky-num{left:0;width:34px;min-width:34px;text-align:center;color:var(--sub);font-size:12px;}
  .sticky-name{left:34px;width:186px;min-width:186px;text-align:left !important;padding:8px 10px !important;font-weight:600;font-size:12.8px;overflow:hidden;text-overflow:ellipsis;z-index:4;}
  thead .sticky-name{z-index:6;}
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
  .excel-table tbody tr.row-hidden{display:none;}
  .empty-row td{text-align:center;color:var(--sub);padding:34px 16px !important;font-size:14px;white-space:normal !important;}

  .history-section{margin-top:32px;}
  .history-head{margin-bottom:14px;}
  .history-head h2{font-family:'Space Grotesk',sans-serif;font-size:16px;font-weight:700;margin-bottom:4px;}
  .history-head p{font-size:12.5px;color:var(--sub);}
  .history-list{display:flex;flex-direction:column;gap:10px;}
  .history-row{display:flex;align-items:center;gap:16px;background:var(--paper);border:1px solid var(--line);border-radius:12px;padding:14px 18px;text-decoration:none;color:var(--ink);transition:border-color .15s ease;flex-wrap:wrap;}
  .history-row:hover{border-color:var(--teal);}
  .history-row.is-current{border-color:var(--teal);background:#F0F9F7;}
  .history-month{font-family:'Space Grotesk',sans-serif;font-weight:700;font-size:14px;min-width:130px;display:flex;align-items:center;gap:8px;}
  .current-tag{font-size:10px;font-weight:700;background:var(--teal);color:#fff;padding:2px 8px;border-radius:100px;text-transform:uppercase;letter-spacing:.03em;}
  .history-meta{font-size:12px;color:var(--sub);min-width:150px;}
  .history-bar-wrap{flex:1;min-width:100px;height:8px;background:var(--bg);border-radius:100px;overflow:hidden;}
  .history-bar-fill{height:100%;background:linear-gradient(90deg,var(--teal),var(--accent));border-radius:100px;}
  .history-rate{font-family:'Space Grotesk',sans-serif;font-weight:700;font-size:13.5px;min-width:46px;text-align:right;}
  .history-empty{background:var(--paper);border:1px dashed var(--line);border-radius:14px;padding:26px 20px;text-align:center;color:var(--sub);font-size:13.5px;}

  .no-subjects{background:var(--paper);border:1px dashed var(--line);border-radius:14px;padding:40px 24px;text-align:center;color:var(--sub);font-size:14px;line-height:1.6;}
  .no-subjects b{color:var(--ink);}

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
    .history-row{flex-direction:column;align-items:flex-start;}
    .history-bar-wrap{width:100%;}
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
        <div class="page-title">Attendance Record</div>
        <div class="page-sub">Welcome back, <?php echo htmlspecialchars($instructorName); ?></div>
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

    <?php if ($selectedCourse === ''): ?>

      <div class="content-head">
        <h1>Select a Course</h1>
        <p>Choose a course, then pick which subject you're recording attendance for.</p>
      </div>

      <?php if (empty($courses)): ?>
        <div class="empty-state">
          You don't have any students assigned to you yet.<br>
          Ask your admin to assign students to you under <b>Manage Instructors</b>, then come back here to start recording attendance.
        </div>
      <?php else: ?>
        <div class="course-grid">
          <?php foreach ($courses as $c): ?>
            <a class="course-card" href="attendance-record.php?course=<?php echo urlencode($c['course']); ?>">
              <div class="course-icon">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M22 10 12 5 2 10l10 5 10-5Z"></path><path d="M6 12v5c0 1.5 2.7 3 6 3s6-1.5 6-3v-5"></path></svg>
              </div>
              <div class="course-name"><?php echo htmlspecialchars($c['course']); ?></div>
              <div class="course-count"><?php echo (int)$c['cnt']; ?> student<?php echo ((int)$c['cnt'] === 1 ? '' : 's'); ?> assigned</div>
            </a>
          <?php endforeach; ?>
        </div>
      <?php endif; ?>

    <?php elseif (!$courseIsValidForInstructor): ?>

      <a class="back-link" href="attendance-record.php">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M19 12H5"></path><path d="m12 19-7-7 7-7"></path></svg>
        All Courses
      </a>

      <div class="content-head">
        <h1><?php echo htmlspecialchars($selectedCourse); ?> Attendance</h1>
      </div>

      <div class="empty-state">
        You don't have any students assigned to you for <b><?php echo htmlspecialchars($selectedCourse); ?></b>.<br>
        Ask your admin to assign students to you under <b>Manage Instructors</b>.
      </div>

    <?php elseif (empty($roster)): ?>

      <a class="back-link" href="attendance-record.php">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M19 12H5"></path><path d="m12 19-7-7 7-7"></path></svg>
        All Courses
      </a>

      <div class="content-head">
        <h1><?php echo htmlspecialchars($selectedCourse); ?> Attendance</h1>
      </div>

      <div class="empty-state">
        No students have been assigned to you yet for <b><?php echo htmlspecialchars($selectedCourse); ?></b>.<br>
        Ask your admin to assign students to you under <b>Manage Instructors</b>.
      </div>

    <?php elseif (empty($subjects)): ?>

      <a class="back-link" href="attendance-record.php">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M19 12H5"></path><path d="m12 19-7-7 7-7"></path></svg>
        All Courses
      </a>

      <div class="content-head">
        <h1><?php echo htmlspecialchars($selectedCourse); ?> Attendance</h1>
        <p>Attendance is recorded per subject.</p>
      </div>

      <div class="no-subjects">
        No subjects have been set up yet for <b><?php echo htmlspecialchars($selectedCourse); ?></b>.<br>
        Ask your admin to add subjects for this course under Admin &rarr; Attendance, then come back here to start checking students present.
      </div>

    <?php else: ?>

      <a class="back-link" href="attendance-record.php">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M19 12H5"></path><path d="m12 19-7-7 7-7"></path></svg>
        All Courses
      </a>

      <div class="content-head">
        <h1><?php echo htmlspecialchars($selectedCourse); ?> Attendance — <?php echo htmlspecialchars($selectedSubject['subject_name']); ?></h1>
        <p>Click a cell to check a student present for that date, for this subject — like a spreadsheet, saved instantly.</p>
      </div>

      <div class="roster-toolbar">
        <div class="course-badge">
          <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="#0f766e" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="4" width="18" height="18" rx="2"></rect><line x1="16" y1="2" x2="16" y2="6"></line><line x1="8" y1="2" x2="8" y2="6"></line><line x1="3" y1="10" x2="21" y2="10"></line></svg>
          <b><?php echo htmlspecialchars($selectedCourse); ?></b>
        </div>

        <div class="subject-select-wrap">
          <label for="subjectSelect">Subject</label>
          <select id="subjectSelect">
            <?php foreach ($subjects as $sub): ?>
              <option value="<?php echo (int)$sub['id']; ?>" <?php echo ((int)$sub['id'] === $selectedSubjectId) ? 'selected' : ''; ?>>
                <?php echo htmlspecialchars($sub['subject_name']); ?>
              </option>
            <?php endforeach; ?>
          </select>
        </div>

        <div class="month-nav">
          <a class="month-nav-btn" href="attendance-record.php?course=<?php echo urlencode($selectedCourse); ?>&subject=<?php echo $selectedSubjectId; ?>&month=<?php echo urlencode($prevMonth); ?>" aria-label="Previous month">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="m15 18-6-6 6-6"></path></svg>
          </a>
          <div class="month-label-wrap">
            <span class="month-label"><?php echo htmlspecialchars($monthLabel); ?></span>
            <input type="month" class="month-input" id="monthInput" value="<?php echo htmlspecialchars($selectedMonth); ?>">
          </div>
          <a class="month-nav-btn" href="attendance-record.php?course=<?php echo urlencode($selectedCourse); ?>&subject=<?php echo $selectedSubjectId; ?>&month=<?php echo urlencode($nextMonth); ?>" aria-label="Next month">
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
        <div class="summary-chip">Days in <?php echo date('M', mktime(0,0,0,$mon,1,$year)); ?>: <b><?php echo count($monthDays); ?></b></div>
        <div class="summary-chip">Class days recorded: <b><?php echo $daysRecordedThisMonth; ?></b></div>
        <div class="summary-chip">Present marks: <b id="totalPresentChip"><?php echo $presentMarksThisMonth; ?></b></div>
        <div class="summary-chip">Attendance rate: <b><?php echo $monthRate; ?>%</b></div>
      </div>

      <div class="quick-bulk">
        <span class="qb-label">Quick mark whole class for <?php echo htmlspecialchars($selectedSubject['subject_name']); ?> on:</span>
        <input type="date" id="bulkDate" min="<?php echo $monthStart; ?>" max="<?php echo $monthEnd; ?>" value="<?php echo $defaultBulkDate; ?>">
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
                <th class="sticky-col sticky-num">#</th>
                <th class="sticky-col sticky-name" style="text-align:left;">Student</th>
                <?php foreach ($monthDays as $d): ?>
                  <th class="day-th<?php echo $d['is_weekend'] ? ' is-weekend' : ''; ?><?php echo $d['date'] === $todayDate ? ' is-today' : ''; ?>">
                    <span class="dlabel"><?php echo $d['label']; ?></span>
                    <span class="dow"><?php echo $d['dow']; ?></span>
                  </th>
                <?php endforeach; ?>
                <th class="total-th">Total</th>
              </tr>
            </thead>
            <tbody id="gridBody">
              <?php $i = 1; foreach ($roster as $s):
                  $sid = (int)$s['id'];
                  $checkedDays = $monthMap[$sid] ?? [];
                  $rowTotal = count($checkedDays);
                  $displayName = htmlspecialchars($s['last_name']) . ', ' . htmlspecialchars($s['first_name']) . ' ' . middleInitial($s['middle_name']);
              ?>
                <tr data-student-id="<?php echo $sid; ?>" data-search="<?php echo htmlspecialchars(strtolower($s['last_name'] . ' ' . $s['first_name'] . ' ' . $s['middle_name'])); ?>">
                  <td class="sticky-col sticky-num"><?php echo $i; ?></td>
                  <td class="sticky-col sticky-name" title="<?php echo $displayName; ?>"><?php echo $displayName; ?></td>
                  <?php foreach ($monthDays as $d):
                      $isChecked = isset($checkedDays[$d['day']]);
                  ?>
                    <td class="day-td<?php echo $d['is_weekend'] ? ' is-weekend' : ''; ?><?php echo $d['date'] === $todayDate ? ' is-today' : ''; ?>">
                      <button type="button" class="day-cell<?php echo $isChecked ? ' checked' : ''; ?>" data-date="<?php echo $d['date']; ?>">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3" stroke-linecap="round" stroke-linejoin="round"><path d="M20 6 9 17l-5-5"></path></svg>
                      </button>
                    </td>
                  <?php endforeach; ?>
                  <td class="total-td"><b><?php echo $rowTotal; ?></b></td>
                </tr>
              <?php $i++; endforeach; ?>
            </tbody>
          </table>
        </div>
      </div>

      <div class="history-section">
        <div class="history-head">
          <h2>Attendance History — <?php echo htmlspecialchars($selectedSubject['subject_name']); ?></h2>
          <p>Every month with recorded attendance for this subject — tap a month to open its sheet.</p>
        </div>

        <?php if (empty($monthsHistory)): ?>
          <div class="history-empty">No attendance has been recorded yet for this subject. Once you start checking students present, monthly summaries will appear here.</div>
        <?php else: ?>
          <div class="history-list">
            <?php
            $rosterCountForHistory = count($roster);
            foreach ($monthsHistory as $h):
                $ymLabel = date('F Y', strtotime($h['ym'] . '-01'));
                $rate = ($h['days_recorded'] > 0 && $rosterCountForHistory > 0)
                    ? round(($h['present_marks'] / ($h['days_recorded'] * $rosterCountForHistory)) * 100)
                    : 0;
                $rate = max(0, min(100, $rate));
                $isCurrent = $h['ym'] === $selectedMonth;
            ?>
              <a class="history-row<?php echo $isCurrent ? ' is-current' : ''; ?>" href="attendance-record.php?course=<?php echo urlencode($selectedCourse); ?>&subject=<?php echo $selectedSubjectId; ?>&month=<?php echo urlencode($h['ym']); ?>">
                <div class="history-month">
                  <?php echo htmlspecialchars($ymLabel); ?>
                  <?php if ($isCurrent): ?><span class="current-tag">Viewing</span><?php endif; ?>
                </div>
                <div class="history-meta"><?php echo (int)$h['days_recorded']; ?> class day<?php echo ((int)$h['days_recorded'] === 1 ? '' : 's'); ?> · <?php echo (int)$h['present_marks']; ?> present marks</div>
                <div class="history-bar-wrap"><div class="history-bar-fill" style="width:<?php echo $rate; ?>%;"></div></div>
                <div class="history-rate"><?php echo $rate; ?>%</div>
              </a>
            <?php endforeach; ?>
          </div>
        <?php endif; ?>
      </div>

    <?php endif; ?>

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

  <?php if ($selectedCourse !== '' && $courseIsValidForInstructor && !empty($roster) && !empty($subjects) && $selectedSubject): ?>
  const COURSE = <?php echo json_encode($selectedCourse); ?>;
  const SUBJECT_ID = <?php echo (int)$selectedSubjectId; ?>;
  const SELECTED_MONTH = <?php echo json_encode($selectedMonth); ?>;

  const monthInput = document.getElementById('monthInput');
  monthInput.addEventListener('change', () => {
    if (!monthInput.value) return;
    window.location.href = 'attendance-record.php?course=' + encodeURIComponent(COURSE) + '&subject=' + encodeURIComponent(SUBJECT_ID) + '&month=' + encodeURIComponent(monthInput.value);
  });

  const subjectSelect = document.getElementById('subjectSelect');
  subjectSelect.addEventListener('change', () => {
    window.location.href = 'attendance-record.php?course=' + encodeURIComponent(COURSE) + '&subject=' + encodeURIComponent(subjectSelect.value) + '&month=' + encodeURIComponent(SELECTED_MONTH);
  });

  const totalPresentChip = document.getElementById('totalPresentChip');

  document.getElementById('gridBody').addEventListener('click', (e) => {
    const cell = e.target.closest('.day-cell');
    if (!cell) return;
    const row = cell.closest('tr');
    const studentId = row.dataset.studentId;
    const date = cell.dataset.date;
    const wasChecked = cell.classList.contains('checked');
    const newStatus = wasChecked ? 'clear' : 'present';

    cell.style.opacity = '.5';

    fetch('attendance-record.php', {
      method: 'POST',
      headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
      body: 'ajax=mark&student_id=' + encodeURIComponent(studentId) + '&subject_id=' + encodeURIComponent(SUBJECT_ID) + '&date=' + encodeURIComponent(date) + '&status=' + encodeURIComponent(newStatus)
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

      let grandTotal = parseInt(totalPresentChip.textContent, 10) || 0;
      grandTotal += wasChecked ? -1 : 1;
      totalPresentChip.textContent = grandTotal;
    })
    .catch(() => { cell.style.opacity = ''; });
  });

  function bulkAction(status){
    const dateVal = document.getElementById('bulkDate').value;
    if (!dateVal) return;
    const label = status === 'present' ? 'mark everyone present' : 'clear all marks';
    if (!confirm('Are you sure you want to ' + label + ' for ' + dateVal + '?')) return;

    fetch('attendance-record.php', {
      method: 'POST',
      headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
      body: 'ajax=bulk&subject_id=' + encodeURIComponent(SUBJECT_ID) + '&date=' + encodeURIComponent(dateVal) + '&status=' + encodeURIComponent(status)
    })
    .then(r => r.json())
    .then(data => { if (data.success) window.location.reload(); })
    .catch(() => {});
  }
  document.getElementById('bulkPresent').addEventListener('click', () => bulkAction('present'));
  document.getElementById('bulkClear').addEventListener('click', () => bulkAction('clear'));

  const rosterSearch = document.getElementById('rosterSearch');
  rosterSearch.addEventListener('input', () => {
    const q = rosterSearch.value.trim().toLowerCase();
    document.querySelectorAll('#gridBody tr[data-student-id]').forEach(row => {
      row.classList.toggle('row-hidden', q !== '' && !row.dataset.search.includes(q));
    });
  });
  <?php endif; ?>
</script>
</body>
</html>