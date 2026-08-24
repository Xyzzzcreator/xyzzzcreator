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

/* =========================================================================
   Schema bootstrap (safe no-ops if these already exist in your database)
========================================================================= */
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
/**
 * Matches the grades table schema you already have in production:
 * id, student_id, course, subject (VARCHAR — the subject NAME, not an id),
 * prelim, midterm, prefinal, finals, average, remarks, recorded_at, updated_at.
 * CREATE TABLE IF NOT EXISTS is a no-op against your existing table.
 * NOTE: prelim/midterm/prefinal/finals/average now store the PH grade-point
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
ensureSubjectsTable($conn);
ensureInstructorStudentsTable($conn);
ensureGradesTable($conn);

/* =========================================================================
   Grade-point <-> percentage equivalence (PH college grading scale)
   Adjust the ranges below if your school uses a different table.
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
   Data access — same "instructor_students owns the roster" rule used by
   attendance-record.php, so Manage Students / Attendance / Grades always
   show the exact same set of students for this instructor.
========================================================================= */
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
    while ($row = mysqli_fetch_assoc($result)) $courses[] = $row;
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
    while ($row = mysqli_fetch_assoc($result)) $rows[] = $row;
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
    while ($row = mysqli_fetch_assoc($result)) $rows[] = $row;
    mysqli_stmt_close($stmt);
    return $rows;
}

function middleInitial($middlename) {
    $m = trim((string)$middlename);
    if ($m === '') return '';
    return strtoupper(substr($m, 0, 1)) . '.';
}

/**
 * grades.subject is a plain string (matches your table exactly), so grades
 * are looked up by student_id + course + subject NAME rather than an id.
 * Returns [student_id => row].
 */
function fetchGradesForSubject($conn, $course, $subjectName) {
    $map = [];
    $stmt = mysqli_prepare($conn, "SELECT student_id, prelim, midterm, prefinal, finals, average, remarks
        FROM grades WHERE course = ? AND subject = ?");
    mysqli_stmt_bind_param($stmt, 'ss', $course, $subjectName);
    mysqli_stmt_execute($stmt);
    $result = mysqli_stmt_get_result($stmt);
    while ($row = mysqli_fetch_assoc($result)) {
        $map[(int)$row['student_id']] = $row;
    }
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
   AJAX: save a single student's grade row for the selected subject
========================================================================= */
if (isset($_POST['ajax']) && $_POST['ajax'] === 'save_grade') {
    header('Content-Type: application/json');
    $studentId = (int)($_POST['student_id'] ?? 0);
    $course    = trim($_POST['course'] ?? '');
    $subject   = trim($_POST['subject'] ?? '');

    if (!$studentId || $course === '' || $subject === '') {
        echo json_encode(['success' => false, 'error' => 'Invalid request']);
        exit;
    }
    if (!isStudentAssignedToInstructor($conn, $studentId, $instructorId)) {
        echo json_encode(['success' => false, 'error' => 'This student is not assigned to you']);
        exit;
    }
    // Confirm the subject actually belongs to this course (defense in depth).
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

/* =========================================================================
   Page state
========================================================================= */
$courses        = getCourses($conn, $instructorId);
$selectedCourse = isset($_GET['course']) ? trim($_GET['course']) : '';

$courseIsValidForInstructor = false;
if ($selectedCourse !== '') {
    foreach ($courses as $c) {
        if ($c['course'] === $selectedCourse) { $courseIsValidForInstructor = true; break; }
    }
}

$subjects          = [];
$selectedSubject   = '';
$roster            = [];
$gradesMap         = [];

if ($selectedCourse !== '' && $courseIsValidForInstructor) {
    $subjects = fetchSubjectsForCourse($conn, $selectedCourse);
    $roster   = fetchRoster($conn, $selectedCourse, $instructorId);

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
<title>Grades Record — Edu-PH</title>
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
  .content-head{margin-bottom:26px;display:flex;align-items:flex-start;justify-content:space-between;gap:16px;flex-wrap:wrap;}
  .content-head h1{font-family:'Space Grotesk',sans-serif;font-size:24px;font-weight:700;margin-bottom:6px;}
  .content-head p{color:var(--sub);font-size:14.5px;max-width:640px;}
  .course-grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(190px,1fr));gap:16px;}
  .course-card{background:var(--paper);border:1px solid var(--line);border-radius:14px;padding:22px 20px;text-align:left;text-decoration:none;color:var(--ink);display:flex;flex-direction:column;gap:10px;transition:border-color .15s ease, transform .12s ease, box-shadow .15s ease;}
  .course-card:hover{border-color:var(--teal);transform:translateY(-2px);box-shadow:0 10px 24px -14px rgba(15,118,110,.3);}
  .course-icon{width:42px;height:42px;border-radius:11px;background:#E6F6F4;color:var(--teal);display:flex;align-items:center;justify-content:center;}
  .course-icon svg{width:22px;height:22px;}
  .course-name{font-family:'Space Grotesk',sans-serif;font-weight:700;font-size:16px;}
  .course-count{font-size:13px;color:var(--sub);}
  .empty-state{background:var(--paper);border:1px dashed var(--line);border-radius:14px;padding:40px 20px;text-align:center;color:var(--sub);font-size:14px;line-height:1.6;}
  .empty-state b{color:var(--ink);}
  .no-subjects{background:var(--paper);border:1px dashed var(--line);border-radius:14px;padding:40px 24px;text-align:center;color:var(--sub);font-size:14px;line-height:1.6;}
  .no-subjects b{color:var(--ink);}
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
  .avg-cell{}
  .avg-value{font-family:'Space Grotesk',sans-serif;font-weight:700;font-size:14.5px;}
  .avg-equiv{display:block;font-size:10.5px;font-weight:600;color:var(--sub);margin-top:2px;}
  .remarks-badge{display:inline-block;font-size:11.5px;font-weight:700;padding:4px 11px;border-radius:100px;background:var(--bg);color:var(--sub);}
  .remarks-badge.passed{background:var(--ok-tint);color:var(--ok);}
  .remarks-badge.failed{background:var(--red-tint);color:var(--red);}
  .empty-row td{text-align:center;color:var(--sub);padding:34px 16px !important;font-size:14px;white-space:normal !important;}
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
    <div class="avatar"><?php echo htmlspecialchars(strtoupper(substr($instructorName, 0, 1))); ?></div>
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
        <div class="page-title">Grades Record</div>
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
        <div>
          <h1>Select a Course</h1>
          <p>Choose a course, then pick which subject you're recording grades for.</p>
        </div>
      </div>

      <?php if (empty($courses)): ?>
        <div class="empty-state">
          You don't have any students assigned to you yet.<br>
          Ask your admin to assign students to you, then come back here to start recording grades.
        </div>
      <?php else: ?>
        <div class="course-grid">
          <?php foreach ($courses as $c): ?>
            <a class="course-card" href="grades.php?course=<?php echo urlencode($c['course']); ?>">
              <div class="course-icon">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"></path><path d="M14 2v6h6"></path></svg>
              </div>
              <div class="course-name"><?php echo htmlspecialchars($c['course']); ?></div>
              <div class="course-count"><?php echo (int)$c['cnt']; ?> student<?php echo ((int)$c['cnt'] === 1 ? '' : 's'); ?> assigned</div>
            </a>
          <?php endforeach; ?>
        </div>
      <?php endif; ?>

    <?php elseif (!$courseIsValidForInstructor): ?>

      <a class="back-link" href="grades.php">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M19 12H5"></path><path d="m12 19-7-7 7-7"></path></svg>
        All Courses
      </a>
      <div class="content-head"><div><h1><?php echo htmlspecialchars($selectedCourse); ?> Grades</h1></div></div>
      <div class="empty-state">
        You don't have any students assigned to you for <b><?php echo htmlspecialchars($selectedCourse); ?></b>.<br>
        Ask your admin to assign students to you.
      </div>

    <?php elseif (empty($roster)): ?>

      <a class="back-link" href="grades.php">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M19 12H5"></path><path d="m12 19-7-7 7-7"></path></svg>
        All Courses
      </a>
      <div class="content-head"><div><h1><?php echo htmlspecialchars($selectedCourse); ?> Grades</h1></div></div>
      <div class="empty-state">
        No students have been assigned to you yet for <b><?php echo htmlspecialchars($selectedCourse); ?></b>.
      </div>

    <?php elseif (empty($subjects)): ?>

      <a class="back-link" href="grades.php">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M19 12H5"></path><path d="m12 19-7-7 7-7"></path></svg>
        All Courses
      </a>
      <div class="content-head">
        <div>
          <h1><?php echo htmlspecialchars($selectedCourse); ?> Grades</h1>
          <p>Grades are recorded per subject.</p>
        </div>
      </div>
      <div class="no-subjects">
        No subjects have been set up yet for <b><?php echo htmlspecialchars($selectedCourse); ?></b>.<br>
        Ask your admin to add subjects for this course, then come back here to start entering grades.
      </div>

    <?php else: ?>

      <a class="back-link" href="grades.php">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M19 12H5"></path><path d="m12 19-7-7 7-7"></path></svg>
        All Courses
      </a>

      <div class="content-head">
        <div>
          <h1><?php echo htmlspecialchars($selectedCourse); ?> Grades — <?php echo htmlspecialchars($selectedSubject); ?></h1>
          <p>Enter Prelim, Midterm, Pre-Final, and Finals using the grade-point scale (1.00 highest – 5.00 failing). Each grade's percentage equivalent shows automatically, and the average and remarks are calculated and saved for you.</p>
        </div>
        <button type="button" class="scale-toggle-btn" id="scaleToggleBtn">
          <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"></circle><path d="M9.09 9a3 3 0 0 1 5.83 1c0 2-3 3-3 3"></path><line x1="12" y1="17" x2="12.01" y2="17"></line></svg>
          Grade Scale
        </button>
      </div>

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

      <div class="roster-toolbar">
        <div class="course-badge">
          <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="#0f766e" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"></path><path d="M14 2v6h6"></path></svg>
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
          <table class="grades-table">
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
                  $displayName = htmlspecialchars($s['last_name']) . ', ' . htmlspecialchars($s['first_name']) . ' ' . middleInitial($s['middle_name']);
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
                  <td class="name-cell" title="<?php echo $displayName; ?>"><?php echo $displayName; ?></td>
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

  <?php if ($selectedCourse !== '' && $courseIsValidForInstructor && !empty($roster) && !empty($subjects)): ?>
  const COURSE = <?php echo json_encode($selectedCourse); ?>;
  const SUBJECT = <?php echo json_encode($selectedSubject); ?>;
  const PASSING_GRADE = <?php echo json_encode(PASSING_GRADE); ?>;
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
    const equiv = updateEquivSpan._noValue ? '' : nearestEquivalent(value);
    if (value === '' || value === null) {
      span.textContent = '';
      span.classList.remove('filled');
      return;
    }
    span.textContent = equiv;
    span.classList.toggle('filled', !!equiv);
  }

  // ---- Scale reference toggle ----
  const scaleToggleBtn = document.getElementById('scaleToggleBtn');
  const scalePanel = document.getElementById('scalePanel');
  scaleToggleBtn.addEventListener('click', () => {
    scalePanel.classList.toggle('open');
  });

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
      if (!data.success) {
        inputs.forEach(i => i.classList.add('save-error'));
        return;
      }
      inputs.forEach(i => i.classList.add('saved'));

      ['prelim', 'midterm', 'prefinal', 'finals'].forEach(field => {
        const span = row.querySelector('.grade-equiv[data-equiv="' + field + '"]');
        const equiv = data[field + '_equiv'];
        if (span) {
          span.textContent = equiv || '';
          span.classList.toggle('filled', !!equiv);
        }
      });

      const avgCell = row.querySelector('[data-avg]');
      avgCell.textContent = data.average !== null ? data.average : '—';
      const avgEquivCell = row.querySelector('[data-avg-equiv]');
      avgEquivCell.textContent = data.average_equiv || '';

      const remarksCell = row.querySelector('[data-remarks]');
      const badgeClass = data.remarks === 'Passed' ? 'passed' : (data.remarks === 'Failed' ? 'failed' : '');
      remarksCell.innerHTML = '<span class="remarks-badge ' + badgeClass + '">' + (data.remarks || 'Pending') + '</span>';
    })
    .catch(() => {
      inputs.forEach(i => { i.classList.remove('saving'); i.classList.add('save-error'); });
    });
  }
  <?php endif; ?>
</script>
</body>
</html>