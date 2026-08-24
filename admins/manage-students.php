<?php
session_start();
require_once __DIR__ . '/../db.php';
if (empty($_SESSION['id']) || (($_SESSION['role'] ?? 'instructor') !== 'admin')) {
    header('Location: ../auth/login.php');
    exit;
}

$adminName = $_SESSION['admin_name'] ?? $_SESSION['name'] ?? 'Admin';

/**
 * Null-safe htmlspecialchars wrapper.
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

$COURSES = ['BSIT', 'BEED', 'BSCRIM', 'BSA', 'BSBA'];
$COURSE_LABELS = [
    'BSIT'   => 'BS Information Technology',
    'BEED'   => 'BS Elementary Education',
    'BSCRIM' => 'BS Criminology',
    'BSA'    => 'BS Accountancy',
    'BSBA'   => 'BS Business Administration',
];
$YEAR_LEVELS = ['1st Year', '2nd Year', '3rd Year', '4th Year'];
$STATUSES = ['active' => 'Active', 'drop' => 'Dropped'];

$dbError = null;

/* ---------------------------------------------------------------------
   Ensure the students table exists (defensive — mirrors the schema
   that manage-students.php already reads from).
--------------------------------------------------------------------- */
$check = mysqli_query($conn, "SHOW TABLES LIKE 'students'");
if ($check && mysqli_num_rows($check) === 0) {
    $createSql = "CREATE TABLE students (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        first_name  VARCHAR(100) NOT NULL,
        middle_name VARCHAR(100) NULL,
        last_name   VARCHAR(100) NOT NULL,
        suffix      VARCHAR(20) NULL,
        age         INT UNSIGNED NULL,
        course      ENUM('BSIT','BEED','BSCRIM','BSA','BSBA') NOT NULL,
        yearlevel   ENUM('1st Year','2nd Year','3rd Year','4th Year') NULL,
        status      ENUM('active','drop') NOT NULL DEFAULT 'active',
        created_at  TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
    )";
    if (!mysqli_query($conn, $createSql)) {
        $dbError = 'Could not create the "students" table: ' . mysqli_error($conn);
    }
}

/* ---------------------------------------------------------------------
   Validation helper shared by add/update.
--------------------------------------------------------------------- */
function validateStudentInput($body, $courses, $yearLevels, $statuses) {
    $out = [
        'first_name'  => trim((string)($body['first_name'] ?? '')),
        'middle_name' => trim((string)($body['middle_name'] ?? '')),
        'last_name'   => trim((string)($body['last_name'] ?? '')),
        'suffix'      => trim((string)($body['suffix'] ?? '')),
        'age'         => ($body['age'] ?? '') === '' ? null : (int)$body['age'],
        'course'      => (string)($body['course'] ?? ''),
        'yearlevel'   => (string)($body['yearlevel'] ?? ''),
        'status'      => (string)($body['status'] ?? 'active'),
    ];
    $errors = [];

    if ($out['first_name'] === '' || mb_strlen($out['first_name']) > 100) {
        $errors[] = 'First name is required (max 100 characters).';
    }
    if ($out['last_name'] === '' || mb_strlen($out['last_name']) > 100) {
        $errors[] = 'Last name is required (max 100 characters).';
    }
    if (mb_strlen($out['middle_name']) > 100) {
        $errors[] = 'Middle name is too long.';
    }
    if (mb_strlen($out['suffix']) > 20) {
        $errors[] = 'Suffix is too long.';
    }
    if ($out['age'] !== null && ($out['age'] < 0 || $out['age'] > 120)) {
        $errors[] = 'Age must be between 0 and 120.';
    }
    if (!in_array($out['course'], $courses, true)) {
        $errors[] = 'Please select a valid course.';
    }
    if ($out['yearlevel'] !== '' && !in_array($out['yearlevel'], $yearLevels, true)) {
        $errors[] = 'Please select a valid year level.';
    }
    if (!array_key_exists($out['status'], $statuses)) {
        $errors[] = 'Please select a valid status.';
    }

    return ['data' => $out, 'errors' => $errors];
}

/* ---------------------------------------------------------------------
   AJAX endpoints (this same file).
--------------------------------------------------------------------- */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && !$dbError) {
    header('Content-Type: application/json');
    $raw  = file_get_contents('php://input');
    $body = json_decode($raw, true);
    if (!is_array($body)) {
        $body = $_POST;
    }
    $action = $body['action'] ?? '';

    if ($action === 'add_student') {
        $v = validateStudentInput($body, $COURSES, $YEAR_LEVELS, $STATUSES);
        if ($v['errors']) {
            echo json_encode(['ok' => false, 'errors' => $v['errors']]);
            exit;
        }
        $d = $v['data'];
        $yearlevel = $d['yearlevel'] === '' ? null : $d['yearlevel'];
        $stmt = mysqli_prepare(
            $conn,
            "INSERT INTO students (first_name, middle_name, last_name, suffix, age, course, yearlevel, status)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?)"
        );
        if (!$stmt) {
            echo json_encode(['ok' => false, 'errors' => ['Database error: ' . mysqli_error($conn)]]);
            exit;
        }
        mysqli_stmt_bind_param(
            $stmt,
            'ssssisss',
            $d['first_name'], $d['middle_name'], $d['last_name'], $d['suffix'],
            $d['age'], $d['course'], $yearlevel, $d['status']
        );
        $success = mysqli_stmt_execute($stmt);
        $newId = mysqli_insert_id($conn);
        mysqli_stmt_close($stmt);

        if (!$success) {
            echo json_encode(['ok' => false, 'errors' => ['Could not add the student.']]);
            exit;
        }

        echo json_encode([
            'ok' => true,
            'id' => $newId,
            'first_name' => $d['first_name'],
            'middle_name' => $d['middle_name'],
            'last_name' => $d['last_name'],
            'suffix' => $d['suffix'],
            'age' => $d['age'],
            'course' => $d['course'],
            'yearlevel' => $yearlevel,
            'status' => $d['status'],
            'created_at' => date('Y-m-d H:i:s'),
        ]);
        exit;
    }

    if ($action === 'update_student') {
        $id = (int)($body['id'] ?? 0);
        if ($id <= 0) {
            echo json_encode(['ok' => false, 'errors' => ['Invalid student id.']]);
            exit;
        }
        $v = validateStudentInput($body, $COURSES, $YEAR_LEVELS, $STATUSES);
        if ($v['errors']) {
            echo json_encode(['ok' => false, 'errors' => $v['errors']]);
            exit;
        }
        $d = $v['data'];
        $yearlevel = $d['yearlevel'] === '' ? null : $d['yearlevel'];
        $stmt = mysqli_prepare(
            $conn,
            "UPDATE students SET first_name=?, middle_name=?, last_name=?, suffix=?, age=?, course=?, yearlevel=?, status=? WHERE id=?"
        );
        if (!$stmt) {
            echo json_encode(['ok' => false, 'errors' => ['Database error: ' . mysqli_error($conn)]]);
            exit;
        }
        mysqli_stmt_bind_param(
            $stmt,
            'ssssisssi',
            $d['first_name'], $d['middle_name'], $d['last_name'], $d['suffix'],
            $d['age'], $d['course'], $yearlevel, $d['status'], $id
        );
        $success = mysqli_stmt_execute($stmt);
        mysqli_stmt_close($stmt);

        if (!$success) {
            echo json_encode(['ok' => false, 'errors' => ['Could not update the student.']]);
            exit;
        }

        echo json_encode([
            'ok' => true,
            'id' => $id,
            'first_name' => $d['first_name'],
            'middle_name' => $d['middle_name'],
            'last_name' => $d['last_name'],
            'suffix' => $d['suffix'],
            'age' => $d['age'],
            'course' => $d['course'],
            'yearlevel' => $yearlevel,
            'status' => $d['status'],
        ]);
        exit;
    }

    if ($action === 'delete_student') {
        $id = (int)($body['id'] ?? 0);
        if ($id <= 0) {
            echo json_encode(['ok' => false, 'errors' => ['Invalid student id.']]);
            exit;
        }
        $stmt = mysqli_prepare($conn, "DELETE FROM students WHERE id = ?");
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
   Reads (list + AJAX search) — same query shape as manage-students.php.
--------------------------------------------------------------------- */
function fetchStudents($conn, $q = '') {
    $rows = [];
    $checkTable = mysqli_query($conn, "SHOW TABLES LIKE 'students'");
    if (!$checkTable || mysqli_num_rows($checkTable) === 0) {
        return ['rows' => $rows, 'error' => 'The "students" table has not been created yet.'];
    }

    $sql = "SELECT id, first_name, middle_name, last_name, suffix, age, course, yearlevel, status, created_at
            FROM students";
    $params = [];
    $types = '';

    $q = trim($q);
    if ($q !== '') {
        $sql .= " WHERE first_name LIKE ? ESCAPE '\\\\' OR middle_name LIKE ? ESCAPE '\\\\' OR last_name LIKE ? ESCAPE '\\\\' OR course LIKE ? ESCAPE '\\\\'
                  OR CONCAT(first_name, ' ', last_name) LIKE ? ESCAPE '\\\\' OR CONCAT(last_name, ' ', first_name) LIKE ? ESCAPE '\\\\'";
        $like = '%' . escapeLike($q) . '%';
        $params = [$like, $like, $like, $like, $like, $like];
        $types = str_repeat('s', count($params));
    }

    $sql .= " ORDER BY last_name ASC, first_name ASC, middle_name ASC";

    $stmt = mysqli_prepare($conn, $sql);
    if (!$stmt) {
        return ['rows' => $rows, 'error' => 'Could not read student records: ' . mysqli_error($conn)];
    }
    if ($params) {
        mysqli_stmt_bind_param($stmt, $types, ...$params);
    }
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
        $dataAttrs = sprintf(
            'data-id="%d" data-first="%s" data-middle="%s" data-last="%s" data-suffix="%s" data-age="%s" data-course="%s" data-yearlevel="%s" data-status="%s"',
            (int)$r['id'],
            h($r['first_name']),
            h($r['middle_name']),
            h($r['last_name']),
            h($suffix),
            h($r['age']),
            h($r['course']),
            h($r['yearlevel']),
            h($r['status'])
        );
        echo '<tr ' . $dataAttrs . '>';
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
        echo '<td>
                <div class="row-actions">
                  <button class="icon-btn edit-student-btn" type="button" title="Edit student">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M12 20h9"></path><path d="M16.5 3.5a2.12 2.12 0 0 1 3 3L7 19l-4 1 1-4Z"></path></svg>
                  </button>
                  <button class="icon-btn del-student-btn" type="button" title="Delete student" data-id="' . (int)$r['id'] . '">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="3 6 5 6 21 6"></polyline><path d="M19 6l-1 14a2 2 0 0 1-2 2H8a2 2 0 0 1-2-2L5 6"></path><path d="M10 11v6"></path><path d="M14 11v6"></path><path d="M9 6V4a1 1 0 0 1 1-1h4a1 1 0 0 1 1 1v2"></path></svg>
                  </button>
                </div>
              </td>';
        echo '</tr>';
        $i++;
    }
}

if (isset($_GET['ajax'])) {
    header('Content-Type: text/html; charset=utf-8');
    $q = isset($_GET['q']) ? $_GET['q'] : '';
    $data = fetchStudents($conn, $q);
    if ($data['error']) {
        echo '<tr class="empty-row"><td colspan="11">' . h($data['error']) . '</td></tr>';
        echo '<!--COUNT:0-->';
        exit;
    }
    renderRows($data['rows']);
    echo '<!--COUNT:' . count($data['rows']) . '-->';
    exit;
}

$data = fetchStudents($conn, '');
$students = $data['rows'];
if (!$dbError) {
    $dbError = $data['error'];
}
$totalCount = count($students);
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Manage Students — Edu-PH Admin</title>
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

  .db-error{display:flex;gap:10px;align-items:flex-start;background:#FDEDEF;border:1px solid #F6C7CE;color:#B3261E;padding:13px 16px;border-radius:10px;font-size:13.5px;line-height:1.55;margin-bottom:24px;}
  .db-error svg{width:17px;height:17px;flex-shrink:0;margin-top:1px;}

  .toolbar{display:flex;align-items:center;justify-content:space-between;gap:16px;margin-bottom:20px;flex-wrap:wrap;}
  .search-wrap{position:relative;flex:1;min-width:240px;max-width:460px;}
  .search-wrap svg{position:absolute;left:14px;top:50%;transform:translateY(-50%);width:17px;height:17px;color:var(--sub);pointer-events:none;}
  .search-input{width:100%;padding:11px 14px 11px 40px;border:1px solid var(--line);border-radius:11px;background:var(--paper);font-family:'Inter',sans-serif;font-size:14px;color:var(--ink);outline:none;transition:border-color .15s ease, box-shadow .15s ease;}
  .search-input::placeholder{color:#A9B8B6;}
  .search-input:focus{border-color:var(--teal);box-shadow:0 0 0 3px rgba(15,118,110,.12);}
  .search-clear{position:absolute;right:10px;top:50%;transform:translateY(-50%);width:22px;height:22px;border-radius:50%;border:none;background:var(--bg);color:var(--sub);display:none;align-items:center;justify-content:center;cursor:pointer;font-size:14px;line-height:1;}
  .search-clear.show{display:flex;}
  .search-clear:hover{background:var(--line);}

  .action-group{display:flex;align-items:center;gap:10px;flex-wrap:wrap;}
  .btn-primary{display:flex;align-items:center;gap:8px;background:var(--teal);color:#fff;border:none;border-radius:10px;padding:12px 18px;font-family:'Inter',sans-serif;font-weight:600;font-size:14px;cursor:pointer;transition:background .15s ease;white-space:nowrap;}
  .btn-primary:hover{background:var(--teal-dark);}
  .btn-primary svg{width:16px;height:16px;}

  .results-line{font-size:13px;color:var(--sub);margin-bottom:14px;}
  .results-line b{color:var(--ink);}

  .table-card{background:var(--paper);border:1px solid var(--line);border-radius:14px;overflow:hidden;}
  .table-scroll{overflow-x:auto;}
  table.students-table{width:100%;border-collapse:collapse;min-width:1020px;}
  .students-table thead th{text-align:left;font-size:11.5px;font-weight:700;text-transform:uppercase;letter-spacing:.04em;color:var(--sub);background:var(--bg);padding:13px 16px;border-bottom:1px solid var(--line);white-space:nowrap;}
  .students-table tbody td{padding:13px 16px;font-size:13.5px;border-bottom:1px solid var(--line);color:var(--ink);white-space:nowrap;}
  .students-table tbody tr:last-child td{border-bottom:none;}
  .students-table tbody tr:hover{background:#F7FBFA;}
  .col-num{color:var(--sub);font-variant-numeric:tabular-nums;width:44px;}
  .col-name{font-weight:600;}
  .muted{color:var(--sub);}

  .course-pill{display:inline-block;background:#E6F6F4;color:var(--teal);font-size:12px;font-weight:600;padding:4px 10px;border-radius:100px;}
  .status-badge{display:inline-block;font-size:12px;font-weight:600;padding:4px 11px;border-radius:100px;}
  .empty-row td{text-align:center;color:var(--sub);padding:34px 16px !important;font-size:14px;white-space:normal !important;}
  .table-loading{opacity:.5;pointer-events:none;}

  .row-actions{display:flex;gap:6px;}
  .icon-btn{border:none;background:transparent;color:var(--sub);cursor:pointer;padding:7px;border-radius:8px;transition:background .15s ease, color .15s ease;}
  .icon-btn svg{width:16px;height:16px;display:block;}
  .edit-student-btn:hover{background:#E6F6F4;color:var(--teal);}
  .del-student-btn:hover{background:#FDEDEF;color:#B3261E;}

  footer.page-footer{padding:20px 32px 32px;font-size:12.5px;color:var(--sub);display:flex;justify-content:space-between;}

  /* ---------- modal ---------- */
  .modal-overlay{position:fixed;inset:0;background:rgba(4,47,43,.45);display:none;align-items:center;justify-content:center;z-index:200;padding:20px;}
  .modal-overlay.open{display:flex;}
  .modal{background:var(--paper);border-radius:16px;width:100%;max-width:520px;padding:26px;max-height:90vh;overflow-y:auto;}
  .modal h3{font-family:'Space Grotesk',sans-serif;font-size:18px;margin-bottom:4px;}
  .modal p.sub{color:var(--sub);font-size:13px;margin-bottom:20px;}
  .form-grid{display:grid;grid-template-columns:1fr 1fr;gap:14px 16px;}
  .form-grid .field.full{grid-column:1 / -1;}
  .field{margin-bottom:0;}
  .field label{display:block;font-size:12.5px;font-weight:600;color:var(--sub);margin-bottom:6px;}
  .field input, .field select{width:100%;border:1px solid var(--line);border-radius:9px;padding:10px 12px;font-family:'Inter',sans-serif;font-size:13.5px;color:var(--ink);background:var(--bg);}
  .field input:focus, .field select:focus{outline:none;border-color:var(--teal);}
  .form-error{background:#FDEDEF;border:1px solid #F6C7CE;color:#B3261E;padding:10px 12px;border-radius:9px;font-size:12.5px;margin-bottom:14px;display:none;}
  .modal-actions{display:flex;justify-content:flex-end;gap:10px;margin-top:20px;}
  .btn-ghost{border:1px solid var(--line);background:var(--paper);color:var(--ink);border-radius:10px;padding:11px 16px;font-weight:600;font-size:13.5px;cursor:pointer;}
  .btn-ghost:hover{background:var(--bg);}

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
    .action-group{flex-direction:column;align-items:stretch;}
    .form-grid{grid-template-columns:1fr;}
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
    <a href="admin-manage-student.php" class="nav-item active">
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
    <a href="settings.php" class="nav-item">
      <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="3"></circle><path d="M19.4 15a1.65 1.65 0 0 0 .33 1.82l.06.06a2 2 0 1 1-2.83 2.83l-.06-.06a1.65 1.65 0 0 0-1.82-.33 1.65 1.65 0 0 0-1 1.51V21a2 2 0 0 1-4 0v-.09A1.65 1.65 0 0 0 9 19.4a1.65 1.65 0 0 0-1.82.33l-.06.06a2 2 0 1 1-2.83-2.83l.06-.06a1.65 1.65 0 0 0 .33-1.82 1.65 1.65 0 0 0-1.51-1H3a2 2 0 0 1 0-4h.09A1.65 1.65 0 0 0 4.6 9a1.65 1.65 0 0 0-.33-1.82l-.06-.06a2 2 0 1 1 2.83-2.83l.06.06a1.65 1.65 0 0 0 1.82.33H9a1.65 1.65 0 0 0 1-1.51V3a2 2 0 0 1 4 0v.09a1.65 1.65 0 0 0 1 1.51 1.65 1.65 0 0 0 1.82-.33l.06-.06a2 2 0 1 1 2.83 2.83l-.06.06a1.65 1.65 0 0 0-.33 1.82V9a1.65 1.65 0 0 0 1.51 1H21a2 2 0 0 1 0 4h-.09a1.65 1.65 0 0 0-1.51 1z"></path></svg>
      <span class="nav-label">Settings</span>
    </a>
  </nav>

  <div class="sidebar-foot">
    <div class="avatar"><?php echo h(strtoupper(substr($adminName, 0, 1))); ?></div>
    <div class="foot-text">
      <b><?php echo h($adminName); ?></b>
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
        <div class="page-title">Manage Students</div>
        <div class="page-sub">Welcome back, <?php echo h($adminName); ?></div>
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
      <div>
        <h1>All Students</h1>
        <p>Search, add, edit, and manage every enrolled student across all programs.</p>
      </div>
      <button class="btn-primary" id="openAddBtn" type="button">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><line x1="12" y1="5" x2="12" y2="19"></line><line x1="5" y1="12" x2="19" y2="12"></line></svg>
        Add Student
      </button>
    </div>

    <?php if ($dbError): ?>
      <div class="db-error">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"></circle><line x1="12" y1="8" x2="12" y2="12"></line><line x1="12" y1="16" x2="12.01" y2="16"></line></svg>
        <span><?php echo h($dbError); ?></span>
      </div>
    <?php endif; ?>

    <div class="toolbar">
      <div class="search-wrap">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="11" cy="11" r="8"></circle><line x1="21" y1="21" x2="16.65" y2="16.65"></line></svg>
        <input type="text" id="searchInput" class="search-input" placeholder="Search by first, middle, or last name, or course...">
        <button type="button" id="searchClear" class="search-clear" aria-label="Clear search">&times;</button>
      </div>
    </div>

    <div class="results-line" id="resultsLine">
      Showing <b><?php echo number_format($totalCount); ?></b> student<?php echo $totalCount === 1 ? '' : 's'; ?>, sorted alphabetically by last name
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
              <th style="text-align:right;">Actions</th>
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
    <span>Admin Portal v1.0</span>
  </footer>
</div>

<!-- ============ Add / Edit Student Modal ============ -->
<div class="modal-overlay" id="studentModal">
  <div class="modal">
    <h3 id="modalTitle">Add Student</h3>
    <p class="sub" id="modalSub">Add a new student record to the portal.</p>
    <div class="form-error" id="formError"></div>
    <form id="studentForm">
      <input type="hidden" id="f-id" value="">
      <div class="form-grid">
        <div class="field">
          <label for="f-first">First Name</label>
          <input type="text" id="f-first" maxlength="100" required>
        </div>
        <div class="field">
          <label for="f-middle">Middle Name <span style="color:var(--sub);font-weight:400;">(optional)</span></label>
          <input type="text" id="f-middle" maxlength="100">
        </div>
        <div class="field">
          <label for="f-last">Last Name</label>
          <input type="text" id="f-last" maxlength="100" required>
        </div>
        <div class="field">
          <label for="f-suffix">Suffix <span style="color:var(--sub);font-weight:400;">(optional)</span></label>
          <input type="text" id="f-suffix" maxlength="20" placeholder="Jr., III, etc.">
        </div>
        <div class="field">
          <label for="f-age">Age</label>
          <input type="number" id="f-age" min="0" max="120" placeholder="e.g. 19">
        </div>
        <div class="field">
          <label for="f-yearlevel">Year Level</label>
          <select id="f-yearlevel">
            <option value="">Select year level</option>
            <?php foreach ($YEAR_LEVELS as $yl): ?>
              <option value="<?php echo h($yl); ?>"><?php echo h($yl); ?></option>
            <?php endforeach; ?>
          </select>
        </div>
        <div class="field">
          <label for="f-course">Course</label>
          <select id="f-course" required>
            <option value="">Select course</option>
            <?php foreach ($COURSES as $c): ?>
              <option value="<?php echo h($c); ?>"><?php echo h($COURSE_LABELS[$c]); ?></option>
            <?php endforeach; ?>
          </select>
        </div>
        <div class="field">
          <label for="f-status">Status</label>
          <select id="f-status">
            <?php foreach ($STATUSES as $val => $label): ?>
              <option value="<?php echo h($val); ?>"><?php echo h($label); ?></option>
            <?php endforeach; ?>
          </select>
        </div>
      </div>
      <div class="modal-actions">
        <button type="button" class="btn-ghost" id="cancelModalBtn">Cancel</button>
        <button type="submit" class="btn-primary" id="submitBtn">Add Student</button>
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

  /* ---------------- search (server-side AJAX, same pattern as manage-students.php) ---------------- */
  const searchInput = document.getElementById('searchInput');
  const searchClear = document.getElementById('searchClear');
  const studentsBody = document.getElementById('studentsBody');
  const resultsLine = document.getElementById('resultsLine');
  const tableCard = document.querySelector('.table-card');

  let debounceTimer = null;
  let activeRequest = null;

  function runSearch(query){
    tableCard.classList.add('table-loading');
    if (activeRequest) activeRequest.abort();
    const controller = new AbortController();
    activeRequest = controller;

    fetch('admin-manage-student.php?ajax=1&q=' + encodeURIComponent(query), { signal: controller.signal })
      .then(res => res.text())
      .then(html => {
        const match = html.match(/<!--COUNT:(\d+)-->/);
        const count = match ? parseInt(match[1], 10) : 0;
        const cleanHtml = html.replace(/<!--COUNT:\d+-->/, '');
        studentsBody.innerHTML = cleanHtml;
        tableCard.classList.remove('table-loading');

        if (query.trim() === '') {
          resultsLine.innerHTML = 'Showing <b>' + count.toLocaleString() + '</b> student' + (count === 1 ? '' : 's') + ', sorted alphabetically by last name';
        } else {
          resultsLine.innerHTML = 'Found <b>' + count.toLocaleString() + '</b> result' + (count === 1 ? '' : 's') + ' for "' + query.replace(/</g, '&lt;') + '"';
        }
      })
      .catch(err => {
        if (err.name !== 'AbortError') tableCard.classList.remove('table-loading');
      });
  }

  searchInput.addEventListener('input', () => {
    const value = searchInput.value;
    searchClear.classList.toggle('show', value.length > 0);
    clearTimeout(debounceTimer);
    debounceTimer = setTimeout(() => runSearch(value), 280);
  });
  searchClear.addEventListener('click', () => {
    searchInput.value = '';
    searchClear.classList.remove('show');
    runSearch('');
    searchInput.focus();
  });

  /* ---------------- add / edit modal ---------------- */
  const studentModal = document.getElementById('studentModal');
  const openAddBtn = document.getElementById('openAddBtn');
  const cancelModalBtn = document.getElementById('cancelModalBtn');
  const studentForm = document.getElementById('studentForm');
  const formError = document.getElementById('formError');
  const submitBtn = document.getElementById('submitBtn');
  const modalTitle = document.getElementById('modalTitle');
  const modalSub = document.getElementById('modalSub');

  const fId = document.getElementById('f-id');
  const fFirst = document.getElementById('f-first');
  const fMiddle = document.getElementById('f-middle');
  const fLast = document.getElementById('f-last');
  const fSuffix = document.getElementById('f-suffix');
  const fAge = document.getElementById('f-age');
  const fYearlevel = document.getElementById('f-yearlevel');
  const fCourse = document.getElementById('f-course');
  const fStatus = document.getElementById('f-status');

  function resetForm(){
    studentForm.reset();
    fId.value = '';
    formError.style.display = 'none';
  }

  function openAddModal(){
    resetForm();
    modalTitle.textContent = 'Add Student';
    modalSub.textContent = 'Add a new student record to the portal.';
    submitBtn.textContent = 'Add Student';
    studentModal.classList.add('open');
    fFirst.focus();
  }

  function openEditModal(row){
    resetForm();
    modalTitle.textContent = 'Edit Student';
    modalSub.textContent = 'Update this student\'s record.';
    submitBtn.textContent = 'Save Changes';

    fId.value = row.dataset.id;
    fFirst.value = row.dataset.first || '';
    fMiddle.value = row.dataset.middle || '';
    fLast.value = row.dataset.last || '';
    fSuffix.value = row.dataset.suffix || '';
    fAge.value = row.dataset.age && row.dataset.age !== '0' ? row.dataset.age : '';
    fYearlevel.value = row.dataset.yearlevel || '';
    fCourse.value = row.dataset.course || '';
    fStatus.value = row.dataset.status || 'active';

    studentModal.classList.add('open');
  }

  function closeModal(){ studentModal.classList.remove('open'); }

  openAddBtn.addEventListener('click', openAddModal);
  cancelModalBtn.addEventListener('click', closeModal);
  studentModal.addEventListener('click', (e) => { if (e.target === studentModal) closeModal(); });

  studentsBody.addEventListener('click', (e) => {
    const editBtn = e.target.closest('.edit-student-btn');
    if (editBtn) {
      const row = editBtn.closest('tr');
      if (row) openEditModal(row);
    }
  });

  function escapeHtml(str){
    const div = document.createElement('div');
    div.textContent = str == null ? '' : str;
    return div.innerHTML;
  }

  function ordinalYear(str){
    return str && str.length ? str : '—';
  }

  const STATUS_META = {
    active: { label: 'Active', color: '#0F8B6C', tint: '#E6F6F1' },
    drop:   { label: 'Dropped', color: '#B3261E', tint: '#FBEAE9' }
  };

  function buildStudentRow(data, num, registeredLabel){
    const tr = document.createElement('tr');
    tr.dataset.id = data.id;
    tr.dataset.first = data.first_name || '';
    tr.dataset.middle = data.middle_name || '';
    tr.dataset.last = data.last_name || '';
    tr.dataset.suffix = data.suffix || '';
    tr.dataset.age = data.age != null ? data.age : '';
    tr.dataset.course = data.course || '';
    tr.dataset.yearlevel = data.yearlevel || '';
    tr.dataset.status = data.status || 'active';

    const st = STATUS_META[(data.status || 'active').toLowerCase()] || { label: data.status, color: '#6C7597', tint: '#EEF0F7' };
    const suffix = (data.suffix || '').trim();

    tr.innerHTML = `
      <td class="col-num">${num}</td>
      <td class="col-name">${escapeHtml(data.last_name)}</td>
      <td class="col-name">${escapeHtml(data.first_name)}</td>
      <td class="col-name">${escapeHtml(data.middle_name)}</td>
      <td>${suffix ? escapeHtml(suffix) : '<span class="muted">—</span>'}</td>
      <td>${data.age != null && data.age !== '' ? escapeHtml(String(data.age)) : ''}</td>
      <td>${escapeHtml(ordinalYear(data.yearlevel))}</td>
      <td><span class="course-pill">${escapeHtml(data.course)}</span></td>
      <td><span class="status-badge" style="background:${st.tint};color:${st.color};">${escapeHtml(st.label)}</span></td>
      <td class="muted">${escapeHtml(registeredLabel)}</td>
      <td>
        <div class="row-actions">
          <button class="icon-btn edit-student-btn" type="button" title="Edit student">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M12 20h9"></path><path d="M16.5 3.5a2.12 2.12 0 0 1 3 3L7 19l-4 1 1-4Z"></path></svg>
          </button>
          <button class="icon-btn del-student-btn" type="button" title="Delete student" data-id="${data.id}">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="3 6 5 6 21 6"></polyline><path d="M19 6l-1 14a2 2 0 0 1-2 2H8a2 2 0 0 1-2-2L5 6"></path><path d="M10 11v6"></path><path d="M14 11v6"></path><path d="M9 6V4a1 1 0 0 1 1-1h4a1 1 0 0 1 1 1v2"></path></svg>
          </button>
        </div>
      </td>
    `;
    return tr;
  }

  studentForm.addEventListener('submit', async (e) => {
    e.preventDefault();
    formError.style.display = 'none';

    const payload = {
      first_name: fFirst.value.trim(),
      middle_name: fMiddle.value.trim(),
      last_name: fLast.value.trim(),
      suffix: fSuffix.value.trim(),
      age: fAge.value.trim(),
      course: fCourse.value,
      yearlevel: fYearlevel.value,
      status: fStatus.value || 'active'
    };

    if (!payload.first_name || !payload.last_name) {
      formError.textContent = 'First name and last name are required.';
      formError.style.display = 'block';
      return;
    }
    if (!payload.course) {
      formError.textContent = 'Please select a course.';
      formError.style.display = 'block';
      return;
    }

    const isEdit = !!fId.value;
    payload.action = isEdit ? 'update_student' : 'add_student';
    if (isEdit) payload.id = fId.value;

    submitBtn.disabled = true;
    const originalLabel = submitBtn.textContent;
    submitBtn.textContent = isEdit ? 'Saving...' : 'Adding...';

    try {
      const res = await fetch(window.location.href, {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify(payload)
      });
      const data = await res.json();

      if (!data.ok) {
        formError.textContent = (data.errors && data.errors[0]) || 'Something went wrong.';
        formError.style.display = 'block';
        return;
      }

      if (isEdit) {
        const existingRow = studentsBody.querySelector('tr[data-id="' + data.id + '"]');
        if (existingRow) {
          const num = existingRow.querySelector('.col-num') ? existingRow.querySelector('.col-num').textContent : '';
          const registeredLabel = existingRow.querySelector('.muted') ? existingRow.querySelector('.muted').textContent : '—';
          const newRow = buildStudentRow(data, num, registeredLabel);
          existingRow.replaceWith(newRow);
        }
      } else {
        const emptyRow = studentsBody.querySelector('.empty-row');
        if (emptyRow) emptyRow.remove();
        const num = studentsBody.querySelectorAll('tr[data-id]').length + 1;
        const registeredLabel = new Date().toLocaleDateString('en-US', { month: 'short', day: 'numeric', year: 'numeric' });
        studentsBody.appendChild(buildStudentRow(data, num, registeredLabel));

        const currentCount = studentsBody.querySelectorAll('tr[data-id]').length;
        resultsLine.innerHTML = 'Showing <b>' + currentCount.toLocaleString() + '</b> student' + (currentCount === 1 ? '' : 's') + ', sorted alphabetically by last name';
      }

      closeModal();
    } catch (err) {
      formError.textContent = 'Network error. Please try again.';
      formError.style.display = 'block';
    } finally {
      submitBtn.disabled = false;
      submitBtn.textContent = originalLabel;
    }
  });

  /* ---------------- delete student ---------------- */
  studentsBody.addEventListener('click', async (e) => {
    const btn = e.target.closest('.del-student-btn');
    if (!btn) return;
    const id = btn.dataset.id;
    if (!confirm('Delete this student record? This cannot be undone.')) return;
    btn.disabled = true;
    try {
      const res = await fetch(window.location.href, {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ action: 'delete_student', id })
      });
      const data = await res.json();
      if (data.ok) {
        const row = btn.closest('tr');
        row.remove();
        const remaining = studentsBody.querySelectorAll('tr[data-id]');
        if (!remaining.length) {
          const tr = document.createElement('tr');
          tr.className = 'empty-row';
          tr.innerHTML = '<td colspan="11">No students found.</td>';
          studentsBody.appendChild(tr);
        }
        resultsLine.innerHTML = 'Showing <b>' + remaining.length.toLocaleString() + '</b> student' + (remaining.length === 1 ? '' : 's') + ', sorted alphabetically by last name';
      } else {
        alert((data.errors && data.errors[0]) || 'Could not delete this student.');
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