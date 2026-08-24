<?php
session_start();
require_once __DIR__ . '/../db.php';
if (empty($_SESSION['instructor_id'])) {
    header('Location: ../auth/login.php');
    exit;
}

$instructorId   = (int)$_SESSION['instructor_id'];
$instructorName = $_SESSION['instructor_name'] ?? 'Instructor';
$courses = ['BSIT', 'BEED', 'BSCRIM', 'BSA', 'BSBA'];
$courseCounts = array_fill_keys($courses, 0);
$totalStudents = 0;
$dbError = null;

/* -----------------------------------------------------------------
   instructor_students is the single source of truth for "which
   students belong to which instructor" — owned by the admin side
   (manage-instructors.php / attendance.php bootstrap it too) and
   used by manage-students.php / attendance-record.php. We make sure
   it exists here too so this page never hard-fails on a fresh
   database just because it happened to load before the admin pages.
   NOTE: we intentionally do NOT rely on a students.instructor_id
   column anymore — that was a second, divergent assignment path
   that could get out of sync with instructor_students.
------------------------------------------------------------------*/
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

$checkStudents = mysqli_query($conn, "SHOW TABLES LIKE 'students'");
if (!$checkStudents || mysqli_num_rows($checkStudents) === 0) {
    $dbError = 'The "students" table has not been created yet.';
} else {
    ensureInstructorStudentsTable($conn);
    $checkJoin = mysqli_query($conn, "SHOW TABLES LIKE 'instructor_students'");
    if (!$checkJoin || mysqli_num_rows($checkJoin) === 0) {
        $dbError = 'The "instructor_students" table has not been created yet.';
    }
}

/* -----------------------------------------------------------------
   Only pull counts for students the admin has assigned to THIS
   instructor via instructor_students — same table/logic used by
   manage-students.php and attendance-record.php, so the numbers
   here always match what shows up on those pages.
------------------------------------------------------------------*/
if (!$dbError) {
    $stmt = mysqli_prepare(
        $conn,
        "SELECT s.course, COUNT(*) AS total
         FROM students s
         INNER JOIN instructor_students isx ON isx.student_id = s.id
         WHERE s.status = 'active' AND isx.users_id = ?
         GROUP BY s.course"
    );
    if ($stmt) {
        mysqli_stmt_bind_param($stmt, 'i', $instructorId);
        mysqli_stmt_execute($stmt);
        $result = mysqli_stmt_get_result($stmt);
        while ($row = mysqli_fetch_assoc($result)) {
            $courseName = $row['course'];
            if (isset($courseCounts[$courseName])) {
                $courseCounts[$courseName] = (int)$row['total'];
            }
            $totalStudents += (int)$row['total'];
        }
        mysqli_stmt_close($stmt);
    } else {
        $dbError = 'Could not read student records: ' . mysqli_error($conn);
    }
}

$courseMeta = [
    'BSIT'   => ['label' => 'BS Information Technology', 'color' => '#0f766e', 'tint' => '#E6F6F4'],
    'BEED'   => ['label' => 'BS Elementary Education',   'color' => '#0F8B6C', 'tint' => '#E6F6F1'],
    'BSCRIM' => ['label' => 'BS Criminology',             'color' => '#B3261E', 'tint' => '#FBEAE9'],
    'BSA'    => ['label' => 'BS Accountancy',             'color' => '#B45309', 'tint' => '#FBF1E3'],
    'BSBA'   => ['label' => 'BS Business Administration', 'color' => '#6D28D9', 'tint' => '#F1EBFC'],
];
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Dashboard — Edu-PH</title>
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

  .stat-grid{
    display:grid;
    grid-template-columns:repeat(5, 1fr);
    gap:18px;
    margin-bottom:34px;
  }
  .stat-card{
    background:var(--paper);
    border:1px solid var(--line);
    border-radius:14px;
    padding:22px 24px;
    display:flex;
    flex-direction:column;
    gap:14px;
  }
  .stat-icon{
    width:38px;height:38px;border-radius:10px;
    display:flex;align-items:center;justify-content:center;
  }
  .stat-icon svg{width:19px;height:19px;}
  .stat-label{font-size:12.5px;font-weight:600;text-transform:uppercase;letter-spacing:.04em;color:var(--sub);}
  .stat-value{font-family:'Space Grotesk',sans-serif;font-size:30px;font-weight:700;}
  .stat-foot{font-size:12.5px;color:var(--sub);}

  @media (max-width: 1180px){
    .stat-grid{grid-template-columns:repeat(3, 1fr);}
  }
  @media (max-width: 640px){
    .stat-grid{grid-template-columns:1fr;}
  }

  .section-head{
    display:flex;align-items:baseline;justify-content:space-between;
    margin-bottom:16px;
  }
  .section-head h2{font-family:'Space Grotesk',sans-serif;font-size:17px;font-weight:700;}
  .section-head span{font-size:13px;color:var(--sub);}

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
    <a href="dashboard.php" class="nav-item active">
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
        <div class="page-title">Dashboard</div>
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
    <div class="content-head">
      <h1>Overview</h1>
      <p>A quick look at the students the admin has assigned to you.</p>
    </div>

    <?php if ($dbError): ?>
      <div class="db-error">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"></circle><line x1="12" y1="8" x2="12" y2="12"></line><line x1="12" y1="16" x2="12.01" y2="16"></line></svg>
        <span><?php echo htmlspecialchars($dbError); ?></span>
      </div>
    <?php elseif ($totalStudents === 0): ?>
      <div class="assign-notice">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"></circle><line x1="12" y1="16" x2="12" y2="12"></line><line x1="12" y1="8" x2="12.01" y2="8"></line></svg>
        <span>No students are assigned to your account yet. Please contact the admin to have students assigned to you.</span>
      </div>
    <?php endif; ?>

    <div class="stat-grid">
      <?php foreach ($courses as $c): $meta = $courseMeta[$c]; ?>
      <div class="stat-card">
        <div class="stat-icon" style="background:<?php echo $meta['tint']; ?>;color:<?php echo $meta['color']; ?>;">
          <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M22 10 12 5 2 10l10 5 10-5Z"></path><path d="M6 12v5c0 1.5 2.7 3 6 3s6-1.5 6-3v-5"></path></svg>
        </div>
        <div class="stat-label"><?php echo $c; ?></div>
        <div class="stat-value"><?php echo number_format($courseCounts[$c]); ?></div>
        <div class="stat-foot"><?php echo $meta['label']; ?></div>
      </div>
      <?php endforeach; ?>
    </div>

    <div class="section-head">
      <h2>Programs at a glance</h2>
      <span><?php echo number_format($totalStudents); ?> student<?php echo $totalStudents === 1 ? '' : 's'; ?> assigned to you</span>
    </div>
  </div>

  <footer class="page-footer">
    <span>&copy; 2026 Edu-PH</span>
    <span>Instructor Portal v1.0</span>
  </footer>
</div>

<script>
  // ---------------- sidebar toggle ----------------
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
    const secWithPeriod = parts[2]; // "42 PM"
    clockTime.innerHTML = hm + ':<span class="tick">' + secWithPeriod + '</span>';
  }

  renderClock();
  setInterval(renderClock, 1000);
</script>
</body>
</html>