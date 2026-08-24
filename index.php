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
    --mint:#5EEAD4;
    --ink:#151A33;
    --paper:#FFFFFF;
    --bg:#F5FAF9;
    --line:#DDEAE8;
    --sub:#5B6866;
  }
  *{box-sizing:border-box;margin:0;padding:0;}
  body{
    font-family:'Inter',sans-serif;
    color:var(--ink);
    background:var(--paper);
    line-height:1.6;
  }
  a{color:inherit;text-decoration:none;}
  .wrap{max-width:1180px;margin:0 auto;padding:0 32px;}

  /* ---------------- HERO / BRAND PANE ---------------- */
  .hero{
    position:relative;
    background:var(--teal-deep);
    color:#fff;
    overflow:hidden;
  }
  .hero-shape{
    position:absolute;
    right:-90px;top:-90px;
    width:480px;height:480px;
    opacity:.14;
    pointer-events:none;
  }
  .hero-shape svg{width:100%;height:100%;}

  .hero-inner{position:relative;z-index:1;padding:44px 32px 72px;max-width:1180px;margin:0 auto;}

  .mark-row{display:flex;align-items:center;gap:10px;}
  .mark{
    width:34px;height:34px;border-radius:8px;background:var(--teal);
    display:flex;align-items:center;justify-content:center;flex-shrink:0;
  }
  .mark svg{width:18px;height:18px;}
  .mark-wordmark{
    font-family:'Space Grotesk',sans-serif;font-weight:700;font-size:17px;
    letter-spacing:-0.01em;color:#fff;
  }
  .mark-wordmark span{color:var(--mint);}

  .hero-content{max-width:640px;margin-top:64px;}
  .eyebrow{
    display:inline-flex;align-items:center;gap:8px;
    font-size:12.5px;font-weight:600;letter-spacing:.06em;text-transform:uppercase;
    color:var(--mint);margin-bottom:20px;
  }
  .eyebrow::before{content:"";width:22px;height:1.5px;background:var(--mint);}
  .hero h1{
    font-family:'Space Grotesk',sans-serif;
    font-size:42px;line-height:1.18;font-weight:700;letter-spacing:-0.01em;
    margin-bottom:20px;
  }
  .hero p{
    font-size:16px;line-height:1.75;color:rgba(255,255,255,.76);
    margin-bottom:32px;
    max-width:540px;
  }
  .hero-actions{display:flex;align-items:center;gap:18px;flex-wrap:wrap;margin-bottom:36px;}
  .btn-primary{
    display:inline-flex;align-items:center;gap:9px;
    padding:14px 26px;border-radius:9px;background:#fff;color:var(--teal-deep);
    font-weight:700;font-size:15px;text-decoration:none;
    transition:transform .12s ease, box-shadow .12s ease;
    box-shadow:0 10px 30px -12px rgba(0,0,0,.4);
  }
  .btn-primary:hover{transform:translateY(-1px);box-shadow:0 14px 34px -12px rgba(0,0,0,.5);}
  .btn-primary svg{width:17px;height:17px;}
  .hero-note{font-size:13px;color:rgba(255,255,255,.55);}

  .access-note{
    display:flex;gap:12px;
    background:rgba(255,255,255,.07);
    border:1px solid rgba(255,255,255,.14);
    border-radius:10px;
    padding:14px 16px;
    max-width:460px;
    margin-bottom:30px;
  }
  .access-note svg{width:18px;height:18px;flex-shrink:0;margin-top:1px;color:var(--mint);}
  .access-note p{margin:0;font-size:13px;line-height:1.6;color:rgba(255,255,255,.75);}
  .access-note b{color:#fff;}

  .hero-stats{display:flex;gap:34px;}
  .stat b{
    display:block;font-family:'Space Grotesk',sans-serif;
    font-size:21px;font-weight:700;
  }
  .stat span{font-size:12px;color:rgba(255,255,255,.6);}

  /* ---------------- INFO ---------------- */
  .info{
    padding:80px 0 20px;
    display:grid;
    grid-template-columns:1fr 1fr;
    gap:64px;
    align-items:start;
  }
  .info h2{
    font-family:'Space Grotesk',sans-serif;
    font-size:26px;font-weight:700;letter-spacing:-0.01em;
    margin-bottom:16px;
  }
  .info p{color:var(--sub);font-size:15px;line-height:1.75;margin-bottom:16px;}
  .info-card{
    background:var(--bg);
    border:1px solid var(--line);
    border-radius:14px;
    padding:26px 28px;
  }
  .info-card .tag{
    display:inline-block;
    font-size:11.5px;font-weight:700;letter-spacing:.05em;text-transform:uppercase;
    color:var(--teal);
    background:#E4F3F1;
    padding:5px 10px;border-radius:6px;
    margin-bottom:14px;
  }
  .info-card p{color:var(--ink);font-size:14.5px;line-height:1.7;margin:0;}
  .info-card p + p{margin-top:12px;color:var(--sub);}

  /* ---------------- FEATURES ---------------- */
  .features{padding:76px 0;}
  .features-head{max-width:560px;margin-bottom:44px;}
  .features-head h2{
    font-family:'Space Grotesk',sans-serif;
    font-size:26px;font-weight:700;letter-spacing:-0.01em;margin-bottom:14px;
  }
  .features-head p{color:var(--sub);font-size:15px;line-height:1.7;}
  .feature-grid{
    display:grid;
    grid-template-columns:repeat(4, 1fr);
    gap:24px;
  }
  .feature-card{
    border:1px solid var(--line);
    border-radius:14px;
    padding:26px 24px;
    transition:border-color .15s ease, transform .15s ease;
  }
  .feature-card:hover{border-color:var(--teal);transform:translateY(-2px);}
  .feature-icon{
    width:40px;height:40px;border-radius:10px;
    background:#E4F3F1;color:var(--teal);
    display:flex;align-items:center;justify-content:center;
    margin-bottom:16px;
  }
  .feature-icon svg{width:20px;height:20px;}
  .feature-card h3{
    font-family:'Space Grotesk',sans-serif;
    font-size:16px;font-weight:700;margin-bottom:8px;
  }
  .feature-card p{color:var(--sub);font-size:13.5px;line-height:1.6;}

  /* ---------------- ACCESS BAND ---------------- */
  .access-band{
    background:var(--teal-deep);
    color:#fff;
    border-radius:16px;
    padding:40px 44px;
    display:flex;
    align-items:center;
    justify-content:space-between;
    gap:32px;
    margin:20px 0 80px;
  }
  .access-band-text h3{
    font-family:'Space Grotesk',sans-serif;
    font-size:19px;font-weight:700;margin-bottom:8px;
  }
  .access-band-text p{color:rgba(255,255,255,.72);font-size:14.5px;line-height:1.65;max-width:520px;}
  .access-band-text a{color:var(--mint);font-weight:600;text-decoration:none;}
  .access-band-text a:hover{text-decoration:underline;}
  .band-icon{
    flex-shrink:0;
    width:56px;height:56px;border-radius:50%;
    border:1.5px solid rgba(94,234,212,.5);
    display:flex;align-items:center;justify-content:center;
    color:var(--mint);
  }
  .band-icon svg{width:24px;height:24px;}

  footer{
    border-top:1px solid var(--line);
    padding:28px 0 40px;
    display:flex;align-items:center;justify-content:space-between;
    font-size:13px;color:var(--sub);
  }

  @media (max-width: 860px){
    .info{grid-template-columns:1fr;gap:32px;}
    .feature-grid{grid-template-columns:1fr 1fr;}
    .hero h1{font-size:32px;}
    .hero-content{margin-top:40px;}
    .access-band{flex-direction:column;align-items:flex-start;}
  }
  @media (max-width: 500px){
    .feature-grid{grid-template-columns:1fr;}
  }
</style>
</head>
<body>

<section class="hero">
  <div class="hero-shape">
    <svg viewBox="0 0 200 200" fill="none" xmlns="http://www.w3.org/2000/svg">
      <path d="M100 20 190 62 100 104 10 62 100 20Z" fill="#fff"/>
      <path d="M55 82v40c0 14 20 26 45 26s45-12 45-26V82" stroke="#fff" stroke-width="6" fill="none"/>
      <path d="M170 68v46" stroke="#fff" stroke-width="6" stroke-linecap="round"/>
      <circle cx="170" cy="122" r="6" fill="#fff"/>
    </svg>
  </div>

  <div class="hero-inner">
    <div class="mark-row">
      <div class="mark">
        <svg viewBox="0 0 24 24" fill="none" stroke="#fff" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
          <path d="M22 10 12 5 2 10l10 5 10-5Z"></path>
          <path d="M6 12v5c0 1.5 2.7 3 6 3s6-1.5 6-3v-5"></path>
        </svg>
      </div>
      <div class="mark-wordmark">Edu<span>-PH</span></div>
    </div>

    <div class="hero-content">
      <div class="eyebrow">Instructor Portal</div>
      <h1>Attendance, performance, and grades — one record per student, always current.</h1>
      <p>
        Edu-PH is where instructors take attendance, encode performance, and submit
        grades for every class they handle — built around how a Philippine school
        actually runs a semester, from the first roster to the final release of grades.
      </p>

      <div class="hero-actions">
        <a href="auth/login.php" class="btn-primary">
          Instructor Sign In
          <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M5 12h14"></path><path d="m13 6 6 6-6 6"></path></svg>
        </a>
        <span class="hero-note">Access is granted only by the registrar's office.</span>
      </div>

      <div class="access-note">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="11" width="18" height="10" rx="2"></rect><path d="M7 11V7a5 5 0 0 1 10 0v4"></path></svg>
        <p><b>Access is by invitation only.</b> The registrar's office creates and activates every instructor account — there is no self-registration on this portal.</p>
      </div>

      <div class="hero-stats">
        <div class="stat"><b>Attendance</b><span>Marked per session</span></div>
        <div class="stat"><b>Grades</b><span>Encoded &amp; released</span></div>
        <div class="stat"><b>Records</b><span>Always up to date</span></div>
      </div>
    </div>
  </div>
</section>

<div class="wrap">
  <section class="info" id="about">
    <div>
      <h2>Built for instructors, one class at a time</h2>
      <p>
        Every section, on every school day, needs an instructor who's recorded who
        showed up, what was covered, and how each student is doing. Edu-PH turns that
        routine into a single, dependable login — instead of scattered spreadsheets,
        paper logs, and separate grade sheets.
      </p>
      <p>
        Once signed in, an instructor sees only their own classes, their own students,
        and their own gradebooks — nothing more, nothing that belongs to another
        instructor or department.
      </p>
    </div>
    <div class="info-card">
      <span class="tag">Instructor access only</span>
      <p>This portal is not open for public sign-up. Every instructor account is created directly by the registrar's office once teaching credentials are confirmed.</p>
      <p>If you're an instructor without an account yet, reach out to the registrar to have your access granted before you try signing in.</p>
    </div>
  </section>
</div>

<div class="wrap">
  <section class="features" id="features">
    <div class="features-head">
      <h2>What instructors manage here</h2>
      <p>Four things a class actually needs tracked, kept in one dashboard instead of four different tools.</p>
    </div>
    <div class="feature-grid">
      <div class="feature-card">
        <div class="feature-icon">
          <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M9 11l3 3L22 4"></path><path d="M21 12v7a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h11"></path></svg>
        </div>
        <h3>Attendance</h3>
        <p>Mark who's present, late, or absent for every session, tied to the exact class and date.</p>
      </div>
      <div class="feature-card">
        <div class="feature-icon">
          <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"></path><path d="M14 2v6h6"></path><path d="M16 13H8"></path><path d="M16 17H8"></path></svg>
        </div>
        <h3>Activities</h3>
        <p>Log classroom activities and requirements as they happen, so nothing depends on memory.</p>
      </div>
      <div class="feature-card">
        <div class="feature-icon">
          <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="4" width="18" height="18" rx="2"></rect><path d="M16 2v4"></path><path d="M8 2v4"></path><path d="M3 10h18"></path></svg>
        </div>
        <h3>Grades</h3>
        <p>Encode and release grades per class, using the same records instructors already keep.</p>
      </div>
      <div class="feature-card">
        <div class="feature-icon">
          <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"></path><circle cx="9" cy="7" r="4"></circle><path d="M23 21v-2a4 4 0 0 0-3-3.87"></path><path d="M16 3.13a4 4 0 0 1 0 7.75"></path></svg>
        </div>
        <h3>Class Rosters</h3>
        <p>Every class an instructor handles, and every student in it, kept current.</p>
      </div>
    </div>
  </section>
</div>

<div class="wrap">
  <section class="access-band" id="access">
    <div class="access-band-text">
      <h3>Every account is provisioned by the registrar.</h3>
      <p>
        There's no public sign-up here. Instructor accounts are created directly by
        the registrar's office once teaching credentials are confirmed, so only
        verified instructors ever reach a class's records.
        <a href="mailto:registrar@edu-ph.edu.ph">Contact the registrar's office &rarr;</a>
      </p>
    </div>
    <div class="band-icon">
      <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="11" width="18" height="10" rx="2"></rect><path d="M7 11V7a5 5 0 0 1 10 0v4"></path></svg>
    </div>
  </section>
</div>

<div class="wrap">
  <footer>
    <span>&copy; 2026 Edu-PH</span>
    <span>Instructor Portal v1.0</span>
  </footer>
</div>

</body>
</html>