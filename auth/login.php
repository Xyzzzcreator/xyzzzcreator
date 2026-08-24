<?php
error_reporting(E_ALL);
ini_set('display_errors', 1);
session_start();
require_once __DIR__ . '/../db.php';

/* ---------------------------------------------------------------------
   Ensure the users table has a "role" column. Older installs of this
   table (id, username, email, password, created_at) won't have it yet,
   so add it once, defaulting existing accounts to 'instructor' so no
   one gets locked out.
--------------------------------------------------------------------- */
$hasRoleColumn = false;
$roleColCheck = mysqli_query($conn, "SHOW COLUMNS FROM users LIKE 'role'");
if ($roleColCheck && mysqli_num_rows($roleColCheck) > 0) {
    $hasRoleColumn = true;
} elseif ($roleColCheck) {
    if (mysqli_query($conn, "ALTER TABLE users ADD COLUMN role ENUM('instructor','admin') NOT NULL DEFAULT 'instructor' AFTER password")) {
        $hasRoleColumn = true;
    }
}

function eduPhRedirectForRole(?string $role): string
{
    return (strtolower(trim((string)$role)) === 'admin')
        ? '../admins/admin-dashboard.php'
        : '../main/dashboard.php';
}

if (!empty($_SESSION['id'])) {
    header('Location: ' . eduPhRedirectForRole($_SESSION['role'] ?? 'instructor'));
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST'
    && !empty($_SERVER['HTTP_X_REQUESTED_WITH'])
    && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest') {

    header('Content-Type: application/json');

    $login    = trim($_POST['login'] ?? '');
    $password = (string)($_POST['password'] ?? '');
    $remember = !empty($_POST['remember']);

    if ($login === '' || $password === '') {
        echo json_encode(['success' => false, 'message' => 'Please enter your email/username and password.']);
        exit;
    }

    // NOTE: matches actual table columns: id, username, email, password, created_at
    // (plus role, once the migration above has run)
    $selectColumns = $hasRoleColumn
        ? "id, username, email, password, role"
        : "id, username, email, password";
    $stmt = mysqli_prepare(
        $conn,
        "SELECT {$selectColumns} FROM users WHERE email = ? OR username = ? LIMIT 1"
    );
    mysqli_stmt_bind_param($stmt, 'ss', $login, $login);
    mysqli_stmt_execute($stmt);
    $result = mysqli_stmt_get_result($stmt);
    $user = mysqli_fetch_assoc($result);
    mysqli_stmt_close($stmt);

    if (!$user) {
        echo json_encode(['success' => false, 'message' => 'No account found with that email or username.']);
        exit;
    }

    $storedPassword = $user['password'];
    $passwordOk = false;

    if (password_get_info($storedPassword)['algo'] !== null) {
        // Looks like a real hash
        $passwordOk = password_verify($password, $storedPassword);
    } else {
        // Plain text fallback
        $passwordOk = hash_equals($storedPassword, $password);
    }

    if (!$passwordOk) {
        echo json_encode(['success' => false, 'message' => 'Incorrect password. Please try again.']);
        exit;
    }

    session_regenerate_id(true);

    $role = $hasRoleColumn ? strtolower(trim((string)($user['role'] ?? 'instructor'))) : 'instructor';
    if (!in_array($role, ['instructor', 'admin'], true)) {
        $role = 'instructor'; // guard against any unexpected/blank value
    }
    $displayName = $user['username'] ?: $user['email'];

    $_SESSION['id']    = $user['id'];
    $_SESSION['role']  = $role;
    $_SESSION['email'] = $user['email'];
    $_SESSION['name']  = $displayName;

    if ($role === 'admin') {
        $_SESSION['admin_id']    = $user['id'];
        $_SESSION['admin_name']  = $displayName;
        $_SESSION['admin_email'] = $user['email'];
    } else {
        $_SESSION['instructor_id']    = $user['id'];
        $_SESSION['instructor_name']  = $displayName;
        $_SESSION['instructor_email'] = $user['email'];
    }

    if ($remember) {
        setcookie('eduph_remember_login', $login, time() + (30 * 24 * 60 * 60), '/');
    } else {
        setcookie('eduph_remember_login', '', time() - 3600, '/');
    }

    echo json_encode(['success' => true, 'redirect' => eduPhRedirectForRole($role)]);
    exit;
}

$rememberedLogin = $_COOKIE['eduph_remember_login'] ?? '';
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Edu-PH — Instructor Portal</title>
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
    --shape:#14B8A6;
    --red:#DC2626;
    --ok:#16A34A;
  }
  *{box-sizing:border-box;}
  html,body{height:100%;}
  body{
    margin:0;
    font-family:'Inter',sans-serif;
    color:var(--ink);
    background:var(--paper);
  }
  .shell{
    display:flex;
    min-height:100vh;
  }
  .brand-pane{
    flex:1 1 46%;
    position:relative;
    background:var(--teal-deep);
    color:#fff;
    display:flex;
    flex-direction:column;
    justify-content:space-between;
    padding:56px 60px;
    overflow:hidden;
  }
  .brand-shape{
    position:absolute;
    right:-70px;
    bottom:-60px;
    width:460px;
    height:460px;
    opacity:.14;
    pointer-events:none;
  }
  .brand-shape svg{width:100%;height:100%;}

  .brand-top{position:relative;z-index:1;}
  .mark-row{
    display:flex;
    align-items:center;
    gap:10px;
  }
  .mark{
    width:34px;height:34px;border-radius:8px;
    background:var(--teal);
    display:flex;align-items:center;justify-content:center;
    flex-shrink:0;
  }
  .mark svg{width:18px;height:18px;}
  .mark-wordmark{
    font-family:'Space Grotesk',sans-serif;
    font-weight:700;
    font-size:17px;
    letter-spacing:-0.01em;
    color:#fff;
  }
  .mark-wordmark span{color:#5EEAD4;}

  .brand-mid{position:relative;z-index:1;max-width:420px;}
  .eyebrow{
    display:inline-flex;
    align-items:center;
    gap:8px;
    font-size:12.5px;
    font-weight:600;
    letter-spacing:.06em;
    text-transform:uppercase;
    color:#5EEAD4;
    margin-bottom:18px;
  }
  .eyebrow::before{
    content:"";
    width:22px;height:1.5px;
    background:#5EEAD4;
  }
  .brand-mid h2{
    font-family:'Space Grotesk',sans-serif;
    font-size:32px;
    line-height:1.2;
    font-weight:700;
    letter-spacing:-0.01em;
    margin:0 0 18px;
  }
  .brand-mid p{
    font-size:15px;
    line-height:1.7;
    color:rgba(255,255,255,.76);
    margin:0 0 30px;
  }
  .access-note{
    position:relative;z-index:1;
    display:flex;
    gap:12px;
    background:rgba(255,255,255,.07);
    border:1px solid rgba(255,255,255,.14);
    border-radius:10px;
    padding:14px 16px;
    max-width:420px;
  }
  .access-note svg{width:18px;height:18px;flex-shrink:0;margin-top:1px;color:#5EEAD4;}
  .access-note p{
    margin:0;
    font-size:13px;
    line-height:1.6;
    color:rgba(255,255,255,.75);
  }
  .access-note b{color:#fff;}

  .brand-stats{
    position:relative;z-index:1;
    display:flex;
    gap:34px;
    margin-top:34px;
  }
  .stat b{
    display:block;
    font-family:'Space Grotesk',sans-serif;
    font-size:21px;
    font-weight:700;
  }
  .stat span{
    font-size:12px;
    color:rgba(255,255,255,.6);
  }

  .brand-bottom{
    position:relative;z-index:1;
    display:flex;
    align-items:center;
    justify-content:space-between;
    font-size:12.5px;
    color:rgba(255,255,255,.48);
    border-top:1px solid rgba(255,255,255,.12);
    padding-top:18px;
  }
  .login-pane{
    flex:1 1 54%;
    display:flex;
    align-items:center;
    justify-content:center;
    padding:48px 8vw;
    background:var(--bg);
  }
  .login-box{
    width:100%;
    max-width:380px;
  }
  .login-box .mark-row{margin-bottom:40px;}
  .login-box .mark-wordmark{color:var(--ink);}
  .login-box .mark-wordmark span{color:var(--teal);}

  .login-box h1{
    font-family:'Space Grotesk',sans-serif;
    font-size:26px;
    font-weight:700;
    letter-spacing:-0.01em;
    margin:0 0 6px;
  }
  .login-box p.lede{
    margin:0 0 34px;
    color:var(--sub);
    font-size:14.5px;
    line-height:1.5;
  }

  .field{margin-bottom:22px;}
  .field label{
    display:block;
    font-size:12.5px;
    font-weight:600;
    color:var(--sub);
    text-transform:uppercase;
    letter-spacing:.04em;
    margin-bottom:8px;
  }
  .field-input{
    position:relative;
    display:flex;
    align-items:center;
    background:var(--paper);
    border:1.5px solid var(--line);
    border-radius:8px;
    transition:border-color .15s ease;
  }
  .field-input:focus-within{border-color:var(--teal);}
  .field-input input{
    flex:1;
    border:none;
    outline:none;
    background:transparent;
    font-family:'Inter',sans-serif;
    font-size:15px;
    padding:12px 14px;
    color:var(--ink);
  }
  .field-input input::placeholder{color:#A9B8B6;}

  /* Suppress native browser password-reveal / clear icons so only
     the custom eye button shows */
  input[type="password"]::-ms-reveal,
  input[type="password"]::-ms-clear {
    display: none;
    width: 0;
    height: 0;
  }
  input[type="password"]::-webkit-credentials-auto-fill-button,
  input[type="password"]::-webkit-strong-password-auto-fill-button {
    display: none !important;
  }

  .eye-btn{
    background:none;border:none;padding:6px 12px;cursor:pointer;
    display:flex;align-items:center;color:var(--sub);flex-shrink:0;
  }
  .eye-btn:hover{color:var(--teal);}
  .eye-btn svg{width:19px;height:19px;}
  .eye-btn .eye-off{display:none;}
  .eye-btn.showing .eye-on{display:none;}
  .eye-btn.showing .eye-off{display:block;}

  .row-between{
    display:flex;align-items:center;justify-content:space-between;
    margin:-6px 0 26px;font-size:13px;
  }
  .remember{display:flex;align-items:center;gap:7px;color:var(--sub);}
  .remember input{accent-color:var(--teal);width:14px;height:14px;}
  .row-between a{color:var(--teal);text-decoration:none;font-weight:600;}
  .row-between a:hover{text-decoration:underline;}

  .btn-submit{
    width:100%;padding:13px;border:none;border-radius:8px;
    background:var(--teal);color:#fff;
    font-family:'Inter',sans-serif;font-weight:600;font-size:15px;
    cursor:pointer;display:flex;align-items:center;justify-content:center;gap:8px;
    transition:background .15s ease, transform .1s ease;
  }
  .btn-submit:hover{background:var(--teal-dark);}
  .btn-submit:active{transform:scale(.99);}
  .btn-submit:disabled{opacity:.7;cursor:default;}

  .spinner{
    width:15px;height:15px;
    border:2px solid rgba(255,255,255,.4);
    border-top-color:#fff;border-radius:50%;
    animation:spin .7s linear infinite;display:none;
  }
  @keyframes spin{to{transform:rotate(360deg);}}

  .alert{
    display:none;align-items:flex-start;gap:9px;
    background:#FDEDEF;border:1px solid #F6C7CE;color:var(--red);
    font-size:13.5px;padding:11px 13px;border-radius:8px;
    margin-bottom:20px;line-height:1.45;
  }
  .alert.show{display:flex;}
  .alert.info{background:#EAF6F4;border-color:#C7E7E2;color:var(--teal-dark);}
  .alert svg{width:16px;height:16px;flex-shrink:0;margin-top:1px;}

  .foot-note{margin-top:38px;font-size:13px;color:var(--sub);}
  .foot-note a{color:var(--teal);font-weight:600;text-decoration:none;}
  .foot-note a:hover{text-decoration:underline;}

  @media (max-width: 900px){
    .brand-pane{display:none;}
    .login-pane{padding:40px 8vw;flex:1 1 100%;}
  }
</style>
</head>
<body>

<div class="shell">

  <div class="brand-pane">
    <div class="brand-shape">
      <svg viewBox="0 0 200 200" fill="none" xmlns="http://www.w3.org/2000/svg">
        <path d="M100 20 190 62 100 104 10 62 100 20Z" fill="#fff"/>
        <path d="M55 82v40c0 14 20 26 45 26s45-12 45-26V82" stroke="#fff" stroke-width="6" fill="none"/>
        <path d="M170 68v46" stroke="#fff" stroke-width="6" stroke-linecap="round"/>
        <circle cx="170" cy="122" r="6" fill="#fff"/>
      </svg>
    </div>

    <div class="brand-top">
      <div class="mark-row">
        <div class="mark">
          <svg viewBox="0 0 24 24" fill="none" stroke="#fff" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
            <path d="M22 10 12 5 2 10l10 5 10-5Z"></path>
            <path d="M6 12v5c0 1.5 2.7 3 6 3s6-1.5 6-3v-5"></path>
          </svg>
        </div>
        <div class="mark-wordmark">Edu<span>-PH</span></div>
      </div>
    </div>

    <div class="brand-mid">
      <div class="eyebrow">Instructor Portal</div>
      <h2>Attendance, performance, and grades — one record per student, always current.</h2>
      <p>
        Edu-PH is where instructors take attendance, encode performance, and submit
        grades for every class they handle — built around how a Philippine school
        actually runs a semester, from the first roster to the final release of grades.
      </p>

      <div class="access-note">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="11" width="18" height="10" rx="2"></rect><path d="M7 11V7a5 5 0 0 1 10 0v4"></path></svg>
        <p><b>Access is by invitation only.</b> The registrar's office creates and activates every instructor account — there is no self-registration on this portal.</p>
      </div>

      <div class="brand-stats">
        <div class="stat"><b>Attendance</b><span>Marked per session</span></div>
        <div class="stat"><b>Grades</b><span>Encoded &amp; released</span></div>
        <div class="stat"><b>Records</b><span>Always up to date</span></div>
      </div>
    </div>

    <div class="brand-bottom">
      <span>&copy; 2026 Edu-PH</span>
      <span>Instructor Portal v1.0</span>
    </div>
  </div>

  <div class="login-pane">
    <div class="login-box">

      <div class="mark-row">
        <div class="mark">
          <svg viewBox="0 0 24 24" fill="none" stroke="#fff" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
            <path d="M22 10 12 5 2 10l10 5 10-5Z"></path>
            <path d="M6 12v5c0 1.5 2.7 3 6 3s6-1.5 6-3v-5"></path>
          </svg>
        </div>
        <div class="mark-wordmark">Edu<span>-PH</span></div>
      </div>

      <h1>Instructor sign in</h1>
      <p class="lede">Access your classes, attendance, and gradebook.</p>

      <div class="alert" id="alertBox">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"></circle><line x1="12" y1="8" x2="12" y2="12"></line><line x1="12" y1="16" x2="12.01" y2="16"></line></svg>
        <span id="alertText"></span>
      </div>

      <form id="loginForm" autocomplete="off">
        <div class="field">
          <label for="login">Email or username</label>
          <div class="field-input">
            <input type="text" id="login" name="login" placeholder="you@edu-ph.edu.ph or username"
                   value="<?php echo htmlspecialchars($rememberedLogin); ?>" required>
          </div>
        </div>

        <div class="field">
          <label for="password">Password</label>
          <div class="field-input">
            <input type="password" id="password" name="password" placeholder="Enter your password" required>
            <button type="button" class="eye-btn" id="eyeBtn" aria-label="Show password">
              <svg class="eye-on" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8Z"></path><circle cx="12" cy="12" r="3"></circle></svg>
              <svg class="eye-off" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M17.94 17.94A10.94 10.94 0 0 1 12 20c-7 0-11-8-11-8a20.3 20.3 0 0 1 5.06-6.06M9.9 4.24A9.12 9.12 0 0 1 12 4c7 0 11 8 11 8a20.3 20.3 0 0 1-3.22 4.41M14.12 14.12a3 3 0 1 1-4.24-4.24"></path><line x1="1" y1="1" x2="23" y2="23"></line></svg>
            </button>
          </div>
        </div>

        <div class="row-between">
          <label class="remember"><input type="checkbox" name="remember" <?php echo $rememberedLogin ? 'checked' : ''; ?>> Keep me signed in</label>
          <a href="#">Forgot password?</a>
        </div>

        <button type="submit" class="btn-submit" id="submitBtn">
          <span class="spinner" id="spinner"></span>
          <span id="submitLabel">Sign in</span>
        </button>
      </form>

      <p class="foot-note">Don't have an account yet? <a href="mailto:registrar@edu-ph.edu.ph">Contact the registrar</a> for access.</p>
    </div>
  </div>

</div>

<script>
  const eyeBtn = document.getElementById('eyeBtn');
  const pwInput = document.getElementById('password');
  eyeBtn.addEventListener('click', () => {
    const showing = eyeBtn.classList.toggle('showing');
    pwInput.type = showing ? 'text' : 'password';
    eyeBtn.setAttribute('aria-label', showing ? 'Hide password' : 'Show password');
  });

  const form = document.getElementById('loginForm');
  const submitBtn = document.getElementById('submitBtn');
  const submitLabel = document.getElementById('submitLabel');
  const spinner = document.getElementById('spinner');
  const alertBox = document.getElementById('alertBox');
  const alertText = document.getElementById('alertText');

  function showAlert(msg, type){
    alertText.textContent = msg;
    alertBox.classList.remove('info');
    if (type === 'info') alertBox.classList.add('info');
    alertBox.classList.add('show');
  }
  function hideAlert(){
    alertBox.classList.remove('show');
  }

  form.addEventListener('submit', function(e){
    e.preventDefault();
    hideAlert();

    submitBtn.disabled = true;
    spinner.style.display = 'inline-block';
    submitLabel.textContent = 'Signing in…';

    const formData = new FormData(form);

    fetch('login.php', {
      method: 'POST',
      headers: { 'X-Requested-With': 'XMLHttpRequest' },
      body: formData
    })
      .then(res => res.json())
      .then(data => {
        if (data.success) {
          submitLabel.textContent = 'Success — redirecting…';
          window.location.href = data.redirect || '../main/dashboard.php';
        } else {
          showAlert(data.message || 'Unable to sign in. Please try again.');
          submitBtn.disabled = false;
          spinner.style.display = 'none';
          submitLabel.textContent = 'Sign in';
        }
      })
      .catch(() => {
        showAlert('Could not reach the server. Check that WampServer and MySQL are running.');
        submitBtn.disabled = false;
        spinner.style.display = 'none';
        submitLabel.textContent = 'Sign in';
      });
  });
</script>
</body>
</html>