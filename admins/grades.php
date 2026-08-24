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
   Schema bootstrap — same tables as instructor grades.php / attendance.php.
========================================================================= */
function eduPhTableExists($conn, $table) {
    $r = mysqli_query($conn, "SHOW TABLES LIKE '" . mysqli_real_escape_string($conn, $table) . "'");
    return $r && mysqli_num_rows($r) > 0;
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
/**
 * Matches your existing grades table exactly. CREATE TABLE IF NOT EXISTS is
 * a no-op if it's already there — this only protects a brand-new database.
 * NOTE: prelim/midterm/prefinal/finals/average store the PH grade-point
 * scale (1.00 highest – 5.00 failing), not a raw 0-100 percentage.
 */
function ensureGradesTable($conn) {
    mysqli_query($conn, "CREATE TABLE IF NOT EXISTS grades (
        id INT AUTO_INCREMENT PRIMARY KEY,
        student_id INT NOT NULL,
        course VARCHAR(20) NOT NULL,
        subject VARCHAR(100) NOT NULL,
        prelim DECIMAL(3,2) NULL,
        midterm DECIMAL(3,2) NULL,
        prefinal DECIMAL(3,2) NULL,
        finals DECIMAL(3,2) NULL,
        average DECIMAL(3,2) NULL,
        remarks VARCHAR(20) NULL,
        recorded_at DATETIME NULL,
        updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        INDEX idx_grades_student (student_id),
        INDEX idx_grades_course (course),
        INDEX idx_grades_subject (subject)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
}
ensureGradesTable($conn);

/* =========================================================================
   Grade-point <-> percentage equivalence (PH college grading scale)
   Same table as instructor grades.php — keep both in sync if you adjust it.
========================================================================= */
$GRADE_EQUIV = [
    '1.00' => '97-100%',
    '1.25' => '94-96%',
    '1.50' => '91-93%',
    '1.75' => '89-90%',
    '2.00' => '85-88%',
    '2.25' => '83-84%',
    '2.50' => '80-82%',
    '2.75' => '78-79%',
    '3.00' => '75-77%',
    '3.25' => '72-74%',
    '3.50' => '69-71%',
    '3.75' => '66-68%',
    '4.00' => '60-65%',
    '4.25' => '55-59%',
    '4.50' => '50-54%',
    '4.75' => '45-49%',
    '5.00' => 'Below 45%',
];

/** Snaps any grade to the nearest 0.25 step within 1.00-5.00 and returns its % range, or null. */
function gradeEquivalent($grade) {
    global $GRADE_EQUIV;
    if ($grade === null) return null;
    $snapped = round(((float)$grade) * 4) / 4;
    if ($snapped < 1) $snapped = 1.0;
    if ($snapped > 5) $snapped = 5.0;
    $key = number_format($snapped, 2);
    return $GRADE_EQUIV[$key] ?? null;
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
    $last  = $row['last_name']   ?? ($row['lastname']   ?? '');
    $first = $row['first_name']  ?? ($row['firstname']  ?? '');
    $mid   = $row['middle_name'] ?? ($row['middlename'] ?? '');
    return trim($last) . ', ' . trim($first) . ' ' . middleInitial($mid);
}
// Detects which column naming convention the `students` table actually uses.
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

function fetchGradesForSubject($conn, $course, $subjectName) {
    $map = [];
    $stmt = mysqli_prepare($conn, "SELECT student_id, prelim, midterm, prefinal, finals, average, remarks
        FROM grades WHERE course = ? AND subject = ?");
    mysqli_stmt_bind_param($stmt, 'ss', $course, $subjectName);
    mysqli_stmt_execute($stmt);
    $result = mysqli_stmt_get_result($stmt);
    while ($row = mysqli_fetch_assoc($result)) $map[(int)$row['student_id']] = $row;
    mysqli_stmt_close($stmt);
    return $map;
}

/** PASSING_GRADE assumes the PH grade-point scale where LOWER is better (1.00 highest, 5.00 failing).
 *  3.00 is the common minimum passing grade — adjust if your school's cutoff differs. */
const PASSING_GRADE = 3.00;

function toNullableGrade($v) {
    if ($v === null) return null;
    $v = trim((string)$v);
    if ($v === '') return null;
    if (!is_numeric($v)) return null;
    $f = (float)$v;
    if ($f < 1) $f = 1.0;
    if ($f > 5) $f = 5.0;
    return round($f, 2);
}
function computeAverageRemarks($prelim, $midterm, $prefinal, $finals) {
    foreach ([$prelim, $midterm, $prefinal, $finals] as $v) {
        if ($v === null) return [null, null];
    }
    $avg = round(($prelim + $midterm + $prefinal + $finals) / 4, 2);
    $remarks = $avg <= PASSING_GRADE ? 'Passed' : 'Failed';
    return [$avg, $remarks];
}
function upsertGrade($conn, $studentId, $course, $subject, $prelim, $midterm, $prefinal, $finals, $average, $remarks) {
    $stmt = mysqli_prepare($conn, "SELECT id FROM grades WHERE student_id = ? AND course = ? AND subject = ? LIMIT 1");
    mysqli_stmt_bind_param($stmt, 'iss', $studentId, $course, $subject);
    mysqli_stmt_execute($stmt);
    $res = mysqli_stmt_get_result($stmt);
    $existing = mysqli_fetch_assoc($res);
    mysqli_stmt_close($stmt);

    if ($existing) {
        $id = (int)$existing['id'];
        $stmt = mysqli_prepare($conn, "UPDATE grades SET prelim=?, midterm=?, prefinal=?, finals=?, average=?, remarks=? WHERE id=?");
        mysqli_stmt_bind_param($stmt, 'ddddssi', $prelim, $midterm, $prefinal, $finals, $average, $remarks, $id);
        $ok = mysqli_stmt_execute($stmt);
        mysqli_stmt_close($stmt);
        return $ok;
    }
    $stmt = mysqli_prepare($conn, "INSERT INTO grades (student_id, course, subject, prelim, midterm, prefinal, finals, average, remarks, recorded_at)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())");
    mysqli_stmt_bind_param($stmt, 'issddddss', $studentId, $course, $subject, $prelim, $midterm, $prefinal, $finals, $average, $remarks);
    $ok = mysqli_stmt_execute($stmt);
    mysqli_stmt_close($stmt);
    return $ok;
}

/* =========================================================================
   AJAX endpoints
========================================================================= */
if (isset($_POST['ajax'])) {
    header('Content-Type: application/json');
    $action = $_POST['ajax'];

    if ($action === 'save_grade') {
        $studentId = (int)($_POST['student_id'] ?? 0);
        $course    = trim($_POST['course'] ?? '');
        $subject   = trim($_POST['subject'] ?? '');

        if (!$studentId || !in_array($course, $GLOBALS['COURSES'], true) || $subject === '') {
            echo json_encode(['success' => false, 'error' => 'Invalid request']);
            exit;
        }
        $validSubject = false;
        foreach (fetchSubjectsForCourse($conn, $course) as $s) {
            if ($s['subject_name'] === $subject) { $validSubject = true; break; }
        }
        if (!$validSubject) {
            echo json_encode(['success' => false, 'error' => 'Unknown subject for this course']);
            exit;
        }

        $prelim   = toNullableGrade($_POST['prelim']   ?? null);
        $midterm  = toNullableGrade($_POST['midterm']  ?? null);
        $prefinal = toNullableGrade($_POST['prefinal'] ?? null);
        $finals   = toNullableGrade($_POST['finals']   ?? null);
        [$average, $remarks] = computeAverageRemarks($prelim, $midterm, $prefinal, $finals);

        $ok = upsertGrade($conn, $studentId, $course, $subject, $prelim, $midterm, $prefinal, $finals, $average, $remarks);

        echo json_encode([
            'success'        => (bool)$ok,
            'prelim'         => $prelim,
            'midterm'        => $midterm,
            'prefinal'       => $prefinal,
            'finals'         => $finals,
            'prelim_equiv'   => gradeEquivalent($prelim),
            'midterm_equiv'  => gradeEquivalent($midterm),
            'prefinal_equiv' => gradeEquivalent($prefinal),
            'finals_equiv'   => gradeEquivalent($finals),
            'average'        => $average,
            'average_equiv'  => gradeEquivalent($average),
            'remarks'        => $remarks,
        ]);
        exit;
    }

    if ($action === 'add_subject') {
        $course = trim($_POST['course'] ?? '');
        $name   = trim($_POST['subject_name'] ?? '');
        $units  = $_POST['units'] !== '' ? (float)$_POST['units'] : null;

        if (!in_array($course, $GLOBALS['COURSES'], true) || $name === '' || mb_strlen($name) > 150) {
            echo json_encode(['success' => false, 'error' => 'Please provide a course and a subject name.']);
            exit;
        }
        $stmt = mysqli_prepare($conn, "INSERT INTO subjects (course, subject_name, units) VALUES (?, ?, ?)");
        mysqli_stmt_bind_param($stmt, 'ssd', $course, $name, $units);
        $ok = mysqli_stmt_execute($stmt);
        $newId = mysqli_insert_id($conn);
        mysqli_stmt_close($stmt);
        echo json_encode(['success' => (bool)$ok, 'id' => $newId]);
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

$courses = [];
foreach ($COURSES as $c) {
    $roster = fetchStudentsForCourse($conn, $c);
    $subjects = fetchSubjectsForCourse($conn, $c);
    $courses[$c] = ['count' => count($roster), 'subjects' => count($subjects)];
}

$view = $selectedCourse === '' ? 'overview' : 'roster';

$roster = [];
$subjects = [];
$selectedSubject = '';
$gradesMap = [];

if ($view === 'roster') {
    $roster = fetchStudentsForCourse($conn, $selectedCourse);
    $subjects = fetchSubjectsForCourse($conn, $selectedCourse);
    if (!empty($subjects) && !empty($roster)) {
        $requestedSubject = isset($_GET['subject']) ? trim($_GET['subject']) : '';
        $validNames = array_column($subjects, 'subject_name');
        $selectedSubject = in_array($requestedSubject, $validNames, true) ? $requestedSubject : $subjects[0]['subject_name'];
        $gradesMap = fetchGradesForSubject($conn, $selectedCourse, $selectedSubject);
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Grades — Edu-PH Admin</title>
<link rel="preconnect" href="https://fonts.googleapis.com">
<link href="https://fonts.googleapis.com/css2?family=Space+Grotesk:wght@500;600;700&family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet">
<style>
  :root{
    --teal:#0f766e; --teal-dark:#0b5b54; --teal-deep:#042f2b;
    --ink:#151A33; --paper:#FFFFFF; --bg:#F5FAF9; --line:#DDEAE8;
    --sub:#5B6866; --accent:#5EEAD4;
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
  .content-head p{color:var(--sub);font-size:14.5px;max-width:640px;}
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
  .back-link{display:inline-flex;align-items:center;gap:7px;color:var(--teal);text-decoration:none;font-size:13.5px;font-weight:600;margin-bottom:16px;}
  .back-link:hover{text-decoration:underline;}
  .back-link svg{width:15px;height:15px;}
  .roster-toolbar{display:flex;align-items:center;justify-content:space-between;gap:16px;flex-wrap:wrap;margin-bottom:18px;}
  .course-badge{display:flex;align-items:center;gap:10px;background:var(--paper);border:1px solid var(--line);border-radius:11px;padding:10px 16px;}
  .course-badge b{font-family:'Space Grotesk',sans-serif;font-size:15px;}
  .subject-select-wrap{display:flex;align-items:center;gap:9px;background:var(--paper);border:1px solid var(--line);border-radius:11px;padding:8px 14px;}
  .subject-select-wrap label{font-size:12px;font-weight:600;color:var(--sub);white-space:nowrap;}
  .subject-select-wrap select{border:none;background:transparent;font-family:'Space Grotesk',sans-serif;font-weight:700;font-size:14px;color:var(--ink);cursor:pointer;outline:none;max-width:220px;}
  .search-wrap-sm{position:relative;min-width:200px;}
  .search-wrap-sm svg{position:absolute;left:12px;top:50%;transform:translateY(-50%);width:15px;height:15px;color:var(--sub);}
  .search-input-sm{width:100%;padding:9px 12px 9px 34px;border:1px solid var(--line);border-radius:9px;font-family:'Inter',sans-serif;font-size:13px;outline:none;}
  .search-input-sm:focus{border-color:var(--teal);box-shadow:0 0 0 3px rgba(15,118,110,.12);}
  .summary-row{display:flex;gap:12px;margin-bottom:18px;flex-wrap:wrap;}
  .summary-chip{display:flex;align-items:center;gap:9px;background:var(--paper);border:1px solid var(--line);border-radius:11px;padding:10px 16px;font-size:13px;}
  .summary-chip b{font-family:'Space Grotesk',sans-serif;font-size:14.5px;}
  .subjects-panel{background:var(--paper);border:1px solid var(--line);border-radius:14px;padding:18px 20px;margin-bottom:22px;}
  .subjects-panel h2{font-family:'Space Grotesk',sans-serif;font-size:16px;font-weight:700;margin-bottom:12px;}
  .subject-add-row{display:flex;gap:8px;flex-wrap:wrap;}
  .subject-add-row input{border:1px solid var(--line);border-radius:9px;padding:9px 12px;font-family:'Inter',sans-serif;font-size:13px;color:var(--ink);background:var(--bg);}
  .subject-add-row input[name=subject_name]{flex:1;min-width:200px;}
  .subject-add-row input[name=units]{width:90px;}
  .btn-primary{display:flex;align-items:center;gap:8px;background:var(--teal);color:#fff;border:none;border-radius:10px;padding:11px 16px;font-family:'Inter',sans-serif;font-weight:600;font-size:13.5px;cursor:pointer;transition:background .15s ease;white-space:nowrap;}
  .btn-primary:hover{background:var(--teal-dark);}
  .btn-primary svg{width:15px;height:15px;}
  .subject-empty{color:var(--sub);font-size:13px;margin-bottom:12px;}
  .scale-toggle-btn{display:inline-flex;align-items:center;gap:7px;border:1px solid var(--line);background:var(--paper);color:var(--teal);padding:9px 14px;border-radius:10px;font-size:12.5px;font-weight:700;cursor:pointer;white-space:nowrap;transition:background .15s ease,border-color .15s ease;}
  .scale-toggle-btn:hover{background:var(--ok-tint);border-color:var(--teal);}
  .scale-toggle-btn svg{width:15px;height:15px;}
  .scale-panel{display:none;background:var(--paper);border:1px solid var(--line);border-radius:14px;padding:18px 20px;margin-bottom:22px;}
  .scale-panel.open{display:block;}
  .scale-panel h2{font-family:'Space Grotesk',sans-serif;font-size:15px;font-weight:700;margin-bottom:4px;}
  .scale-panel p.hint{font-size:12.5px;color:var(--sub);margin-bottom:14px;}
  .scale-grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(120px,1fr));gap:8px;}
  .scale-chip{display:flex;flex-direction:column;gap:2px;background:var(--bg);border:1px solid var(--line);border-radius:10px;padding:9px 12px;}
  .scale-chip b{font-family:'Space Grotesk',sans-serif;font-size:14px;color:var(--teal-dark);}
  .scale-chip span{font-size:11.5px;color:var(--sub);}
  .scale-chip.pass{border-color:#BFE6D6;}
  .scale-chip.fail{border-color:#F6C7CE;}
  .table-card{background:var(--paper);border:1px solid var(--line);border-radius:14px;overflow:hidden;}
  .table-scroll{overflow-x:auto;}
  table.grades-table{width:100%;border-collapse:collapse;min-width:960px;}
  .grades-table thead th{text-align:center;font-size:11.5px;font-weight:700;text-transform:uppercase;letter-spacing:.04em;color:var(--sub);background:var(--bg);padding:13px 10px;border-bottom:1px solid var(--line);white-space:nowrap;}
  .grades-table thead th.th-name{text-align:left;padding-left:16px;}
  .grades-table tbody td{padding:10px;font-size:13.5px;border-bottom:1px solid var(--line);color:var(--ink);text-align:center;vertical-align:middle;}
  .grades-table tbody tr:last-child td{border-bottom:none;}
  .grades-table tbody tr:hover{background:#F7FBFA;}
  .grades-table td.name-cell{text-align:left;font-weight:600;padding-left:16px;white-space:nowrap;}
  .grade-cell{display:flex;flex-direction:column;align-items:center;gap:4px;}
  .score-input{width:66px;text-align:center;border:1px solid var(--line);border-radius:8px;padding:7px 4px;font-family:'Inter',sans-serif;font-size:13px;color:var(--ink);outline:none;transition:border-color .15s ease, box-shadow .15s ease, background .15s ease;}
  .score-input:focus{border-color:var(--teal);box-shadow:0 0 0 3px rgba(15,118,110,.12);}
  .score-input.saving{background:#FBF1E3;}
  .score-input.saved{border-color:var(--ok);}
  .score-input.save-error{border-color:var(--red);}
  .grade-equiv{font-size:10.5px;font-weight:600;color:var(--sub);white-space:nowrap;min-height:13px;}
  .grade-equiv.filled{color:var(--teal-dark);}
  .avg-value{font-family:'Space Grotesk',sans-serif;font-weight:700;font-size:14.5px;}
  .avg-equiv{display:block;font-size:10.5px;font-weight:600;color:var(--sub);margin-top:2px;}
  .remarks-badge{display:inline-block;font-size:11.5px;font-weight:700;padding:4px 11px;border-radius:100px;background:var(--bg);color:var(--sub);}
  .remarks-badge.passed{background:var(--ok-tint);color:var(--ok);}
  .remarks-badge.failed{background:var(--red-tint);color:var(--red);}
  .empty-row td{text-align:center;color:var(--sub);padding:34px 16px !important;font-size:14px;white-space:normal !important;}
  .no-subjects{background:var(--paper);border:1px dashed var(--line);border-radius:14px;padding:40px 24px;text-align:center;color:var(--sub);font-size:14px;line-height:1.6;}
  .no-subjects b{color:var(--ink);}
  .empty-state{background:var(--paper);border:1px dashed var(--line);border-radius:14px;padding:40px 20px;text-align:center;color:var(--sub);font-size:14px;line-height:1.6;}
  .empty-state b{color:var(--ink);}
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
    <a href="grades.php" class="nav-item active">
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
        <div class="page-title">Grades</div>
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
          <h1>Grades Overview</h1>
          <p>All courses at a glance. Open a course to pick a subject and enter grades for the full roster.</p>
        </div>
      </div>

      <div class="section-head">
        <h2>Courses</h2>
        <span>Tap a course to open its roster</span>
      </div>
      <div class="course-grid">
        <?php foreach ($COURSES as $c): $meta = $courseMeta[$c]; $st = $courses[$c]; ?>
          <a class="course-card" href="grades.php?course=<?php echo urlencode($c); ?>">
            <div class="course-icon" style="background:<?php echo $meta['tint']; ?>;color:<?php echo $meta['color']; ?>;">
              <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M22 10v6M2 10l10-5 10 5-10 5-10-5Z"></path><path d="M6 12v5c0 1.5 2.7 3 6 3s6-1.5 6-3v-5"></path></svg>
            </div>
            <div class="course-name"><?php echo $c; ?></div>
            <div class="course-meta-row">
              <span><?php echo $st['count']; ?> student<?php echo $st['count'] === 1 ? '' : 's'; ?></span>
              <span><?php echo $st['subjects']; ?> subject<?php echo $st['subjects'] === 1 ? '' : 's'; ?></span>
            </div>
          </a>
        <?php endforeach; ?>
      </div>

    <?php else: ?>

      <a class="back-link" href="grades.php">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M19 12H5"></path><path d="m12 19-7-7 7-7"></path></svg>
        All Courses
      </a>

      <div class="content-head">
        <div>
          <h1><?php echo htmlspecialchars($selectedCourse); ?> Grades</h1>
          <p>Subjects here are shared with Attendance — add one and it becomes available to instructors immediately. Grades use the PH grade-point scale (1.00 highest – 5.00 failing); each entry's percentage equivalent shows automatically.</p>
        </div>
        <?php if (!empty($roster) && !empty($subjects)): ?>
        <button type="button" class="scale-toggle-btn" id="scaleToggleBtn">
          <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"></circle><path d="M9.09 9a3 3 0 0 1 5.83 1c0 2-3 3-3 3"></path><line x1="12" y1="17" x2="12.01" y2="17"></line></svg>
          Grade Scale
        </button>
        <?php endif; ?>
      </div>

      <?php if (!empty($roster) && !empty($subjects)): ?>
      <div class="scale-panel" id="scalePanel">
        <h2>Grade-Point ↔ Percentage Reference</h2>
        <p class="hint">This is the scale used to show each grade's percentage equivalent below. <?php echo number_format(PASSING_GRADE, 2); ?> or lower is a passing average.</p>
        <div class="scale-grid">
          <?php foreach ($GRADE_EQUIV as $g => $pct):
              $isPass = (float)$g <= PASSING_GRADE;
          ?>
            <div class="scale-chip <?php echo $isPass ? 'pass' : 'fail'; ?>">
              <b><?php echo htmlspecialchars($g); ?></b>
              <span><?php echo htmlspecialchars($pct); ?></span>
            </div>
          <?php endforeach; ?>
        </div>
      </div>
      <?php endif; ?>

      <div class="subjects-panel">
        <h2>Subjects under <?php echo htmlspecialchars($selectedCourse); ?></h2>
        <?php if (empty($subjects)): ?>
          <div class="subject-empty">No subjects defined yet for this course. Add one below — it will also appear on the Attendance page.</div>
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

      <?php if (empty($roster)): ?>

        <div class="empty-state">No active students found for <b><?php echo htmlspecialchars($selectedCourse); ?></b>.</div>

      <?php elseif (empty($subjects)): ?>

        <div class="no-subjects">Add a subject above to start entering grades for <b><?php echo htmlspecialchars($selectedCourse); ?></b>.</div>

      <?php else: ?>

      <div class="roster-toolbar">
        <div class="course-badge">
          <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="#0f766e" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M22 10v6M2 10l10-5 10 5-10 5-10-5Z"></path><path d="M6 12v5c0 1.5 2.7 3 6 3s6-1.5 6-3v-5"></path></svg>
          <b><?php echo htmlspecialchars($selectedCourse); ?></b>
        </div>

        <div class="subject-select-wrap">
          <label for="subjectSelect">Subject</label>
          <select id="subjectSelect">
            <?php foreach ($subjects as $sub): ?>
              <option value="<?php echo htmlspecialchars($sub['subject_name']); ?>" <?php echo ($sub['subject_name'] === $selectedSubject) ? 'selected' : ''; ?>>
                <?php echo htmlspecialchars($sub['subject_name']); ?>
              </option>
            <?php endforeach; ?>
          </select>
        </div>

        <div class="search-wrap-sm">
          <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="11" cy="11" r="8"></circle><line x1="21" y1="21" x2="16.65" y2="16.65"></line></svg>
          <input type="text" id="rosterSearch" class="search-input-sm" placeholder="Filter by name...">
        </div>
      </div>

      <?php
        $passedCount = 0; $failedCount = 0; $gradedCount = 0;
        foreach ($roster as $s) {
            $g = $gradesMap[(int)$s['id']] ?? null;
            if ($g && $g['remarks'] !== null) {
                $gradedCount++;
                if ($g['remarks'] === 'Passed') $passedCount++; else $failedCount++;
            }
        }
      ?>
      <div class="summary-row">
        <div class="summary-chip">Students: <b><?php echo count($roster); ?></b></div>
        <div class="summary-chip">Fully graded: <b><?php echo $gradedCount; ?></b></div>
        <div class="summary-chip">Passed: <b style="color:var(--ok);"><?php echo $passedCount; ?></b></div>
        <div class="summary-chip">Failed: <b style="color:var(--red);"><?php echo $failedCount; ?></b></div>
      </div>

      <div class="table-card">
        <div class="table-scroll">
          <table class="grades-table" id="rosterTable">
            <thead>
              <tr>
                <th class="th-name">Student</th>
                <th>Prelim</th>
                <th>Midterm</th>
                <th>Pre-Final</th>
                <th>Finals</th>
                <th>Average</th>
                <th>Remarks</th>
              </tr>
            </thead>
            <tbody id="gradesBody">
              <?php foreach ($roster as $s):
                  $sid = (int)$s['id'];
                  $g = $gradesMap[$sid] ?? null;
                  $displayName = studentDisplayName($s);
                  $prelim   = $g['prelim']   ?? '';
                  $midterm  = $g['midterm']  ?? '';
                  $prefinal = $g['prefinal'] ?? '';
                  $finals   = $g['finals']   ?? '';
                  $average  = $g['average']  ?? null;
                  $remarks  = $g['remarks']  ?? null;
                  $remarksClass = $remarks === 'Passed' ? 'passed' : ($remarks === 'Failed' ? 'failed' : '');

                  $prelimEquiv   = $prelim   !== '' ? gradeEquivalent($prelim)   : null;
                  $midtermEquiv  = $midterm  !== '' ? gradeEquivalent($midterm)  : null;
                  $prefinalEquiv = $prefinal !== '' ? gradeEquivalent($prefinal) : null;
                  $finalsEquiv   = $finals   !== '' ? gradeEquivalent($finals)   : null;
                  $averageEquiv  = $average  !== null ? gradeEquivalent($average) : null;
              ?>
                <tr data-student-id="<?php echo $sid; ?>" data-search="<?php echo htmlspecialchars(strtolower($s['last_name'] . ' ' . $s['first_name'] . ' ' . $s['middle_name'])); ?>">
                  <td class="name-cell" title="<?php echo htmlspecialchars($displayName); ?>"><?php echo htmlspecialchars($displayName); ?></td>
                  <td>
                    <div class="grade-cell">
                      <input type="number" class="score-input" data-field="prelim" min="1" max="5" step="0.25" placeholder="1.00" value="<?php echo htmlspecialchars($prelim); ?>">
                      <span class="grade-equiv<?php echo $prelimEquiv ? ' filled' : ''; ?>" data-equiv="prelim"><?php echo $prelimEquiv ? htmlspecialchars($prelimEquiv) : ''; ?></span>
                    </div>
                  </td>
                  <td>
                    <div class="grade-cell">
                      <input type="number" class="score-input" data-field="midterm" min="1" max="5" step="0.25" placeholder="1.00" value="<?php echo htmlspecialchars($midterm); ?>">
                      <span class="grade-equiv<?php echo $midtermEquiv ? ' filled' : ''; ?>" data-equiv="midterm"><?php echo $midtermEquiv ? htmlspecialchars($midtermEquiv) : ''; ?></span>
                    </div>
                  </td>
                  <td>
                    <div class="grade-cell">
                      <input type="number" class="score-input" data-field="prefinal" min="1" max="5" step="0.25" placeholder="1.00" value="<?php echo htmlspecialchars($prefinal); ?>">
                      <span class="grade-equiv<?php echo $prefinalEquiv ? ' filled' : ''; ?>" data-equiv="prefinal"><?php echo $prefinalEquiv ? htmlspecialchars($prefinalEquiv) : ''; ?></span>
                    </div>
                  </td>
                  <td>
                    <div class="grade-cell">
                      <input type="number" class="score-input" data-field="finals" min="1" max="5" step="0.25" placeholder="1.00" value="<?php echo htmlspecialchars($finals); ?>">
                      <span class="grade-equiv<?php echo $finalsEquiv ? ' filled' : ''; ?>" data-equiv="finals"><?php echo $finalsEquiv ? htmlspecialchars($finalsEquiv) : ''; ?></span>
                    </div>
                  </td>
                  <td class="avg-cell">
                    <span class="avg-value" data-avg><?php echo $average !== null ? htmlspecialchars($average) : '—'; ?></span>
                    <span class="avg-equiv" data-avg-equiv><?php echo $averageEquiv ? htmlspecialchars($averageEquiv) : ''; ?></span>
                  </td>
                  <td data-remarks><span class="remarks-badge <?php echo $remarksClass; ?>"><?php echo $remarks !== null ? htmlspecialchars($remarks) : 'Pending'; ?></span></td>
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

  <?php if ($view === 'roster'): ?>
  const COURSE = <?php echo json_encode($selectedCourse); ?>;

  const scaleToggleBtn = document.getElementById('scaleToggleBtn');
  const scalePanel = document.getElementById('scalePanel');
  if (scaleToggleBtn && scalePanel) {
    scaleToggleBtn.addEventListener('click', () => scalePanel.classList.toggle('open'));
  }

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
      const res = await fetch('grades.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
        body: 'ajax=add_subject&course=' + encodeURIComponent(COURSE) + '&subject_name=' + encodeURIComponent(name) + '&units=' + encodeURIComponent(unitsInput.value || '')
      });
      const data = await res.json();
      if (!data.success) { alert(data.error || 'Could not add subject.'); return; }
      window.location.reload();
    } catch (err) {
      alert('Network error. Please try again.');
    } finally {
      submitBtn.disabled = false;
    }
  });
  <?php endif; ?>

  <?php if ($view === 'roster' && !empty($roster) && !empty($subjects)): ?>
  const SUBJECT = <?php echo json_encode($selectedSubject); ?>;
  const GRADE_EQUIV = <?php echo json_encode($GRADE_EQUIV); ?>;

  // Snap any typed grade to the nearest 0.25 step within 1.00-5.00 and look up its % range.
  function nearestEquivalent(value){
    const n = parseFloat(value);
    if (isNaN(n)) return '';
    let snapped = Math.round(n * 4) / 4;
    if (snapped < 1) snapped = 1;
    if (snapped > 5) snapped = 5;
    return GRADE_EQUIV[snapped.toFixed(2)] || '';
  }

  function updateEquivSpan(row, field, value){
    const span = row.querySelector('.grade-equiv[data-equiv="' + field + '"]');
    if (!span) return;
    if (value === '' || value === null) {
      span.textContent = '';
      span.classList.remove('filled');
      return;
    }
    const equiv = nearestEquivalent(value);
    span.textContent = equiv;
    span.classList.toggle('filled', !!equiv);
  }

  const subjectSelect = document.getElementById('subjectSelect');
  subjectSelect.addEventListener('change', () => {
    window.location.href = 'grades.php?course=' + encodeURIComponent(COURSE) + '&subject=' + encodeURIComponent(subjectSelect.value);
  });

  const rosterSearch = document.getElementById('rosterSearch');
  rosterSearch.addEventListener('input', () => {
    const q = rosterSearch.value.trim().toLowerCase();
    document.querySelectorAll('#gradesBody tr[data-student-id]').forEach(row => {
      row.style.display = (q !== '' && !row.dataset.search.includes(q)) ? 'none' : '';
    });
  });

  let saveTimers = {};
  document.getElementById('gradesBody').addEventListener('input', (e) => {
    const input = e.target.closest('.score-input');
    if (!input) return;
    const row = input.closest('tr');
    const studentId = row.dataset.studentId;
    input.classList.remove('saved', 'save-error');
    updateEquivSpan(row, input.dataset.field, input.value.trim());
    clearTimeout(saveTimers[studentId]);
    saveTimers[studentId] = setTimeout(() => saveRow(row, studentId), 500);
  });

  function saveRow(row, studentId){
    const inputs = row.querySelectorAll('.score-input');
    inputs.forEach(i => i.classList.add('saving'));
    const body = new URLSearchParams({
      ajax: 'save_grade',
      student_id: studentId,
      course: COURSE,
      subject: SUBJECT,
      prelim: row.querySelector('[data-field=prelim]').value,
      midterm: row.querySelector('[data-field=midterm]').value,
      prefinal: row.querySelector('[data-field=prefinal]').value,
      finals: row.querySelector('[data-field=finals]').value
    });
    fetch('grades.php', {
      method: 'POST',
      headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
      body: body.toString()
    })
    .then(r => r.json())
    .then(data => {
      inputs.forEach(i => i.classList.remove('saving'));
      if (!data.success) { inputs.forEach(i => i.classList.add('save-error')); return; }
      inputs.forEach(i => i.classList.add('saved'));

      ['prelim', 'midterm', 'prefinal', 'finals'].forEach(field => {
        const span = row.querySelector('.grade-equiv[data-equiv="' + field + '"]');
        const equiv = data[field + '_equiv'];
        if (span) {
          span.textContent = equiv || '';
          span.classList.toggle('filled', !!equiv);
        }
      });

      row.querySelector('[data-avg]').textContent = data.average !== null ? data.average : '—';
      const avgEquivCell = row.querySelector('[data-avg-equiv]');
      if (avgEquivCell) avgEquivCell.textContent = data.average_equiv || '';

      const badgeClass = data.remarks === 'Passed' ? 'passed' : (data.remarks === 'Failed' ? 'failed' : '');
      row.querySelector('[data-remarks]').innerHTML = '<span class="remarks-badge ' + badgeClass + '">' + (data.remarks || 'Pending') + '</span>';
    })
    .catch(() => { inputs.forEach(i => { i.classList.remove('saving'); i.classList.add('save-error'); }); });
  }
  <?php endif; ?>
</script>
</body>
</html>