<?php
session_start();
require_once __DIR__ . '/config/db.php';

// ── Rate limiting ──────────────────────────────────────────────
$ip         = $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0';
$connRl     = getDBConnection();
$lockWindow = 15 * 60; // 15 minutes
$maxAttempts = 5;

// Clean old attempts
$connRl->query("DELETE FROM login_attempts WHERE attempted_at < NOW() - INTERVAL 15 MINUTE");

// Count recent attempts
$rlStmt = $connRl->prepare("SELECT COUNT(*) FROM login_attempts WHERE ip_address = ? AND attempted_at > NOW() - INTERVAL 15 MINUTE");
$rlStmt->bind_param('s', $ip);
$rlStmt->execute();
$rlStmt->bind_result($attemptCount);
$rlStmt->fetch();
$rlStmt->close();

$isLocked = $attemptCount >= $maxAttempts;
$connRl->close();

// Already logged in → redirect
if (isset($_SESSION['admin_id'])) {
    header('Location: dashboard.php');
    exit();
}

$error = '';

// Show timeout message
if (isset($_GET['timeout'])) {
    $error = 'Your session expired due to inactivity. Please sign in again.';
}

if ($isLocked) {
    $error = "Too many failed login attempts. Please wait 15 minutes before trying again.";
}

if (!$isLocked && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $username = trim($_POST['username'] ?? '');
    $password = $_POST['password']      ?? '';

    if (empty($username) || empty($password)) {
        $error = 'Please fill in all fields.';
    } else {
        $conn = getDBConnection();
        $stmt = $conn->prepare("SELECT admin_id, username, email, password_hash FROM admins WHERE username = ? OR email = ?");
        $stmt->bind_param('ss', $username, $username);
        $stmt->execute();
        $result = $stmt->get_result();

        if ($row = $result->fetch_assoc()) {
            if (password_verify($password, $row['password_hash'])) {
                $_SESSION['admin_id'] = $row['admin_id'];
                $_SESSION['username'] = $row['username'];
                $_SESSION['email']    = $row['email'];

                $stmt->close();
                $conn->close();
                header('Location: dashboard.php');
                exit();
            }
        }
        // Record failed attempt
        $rlConn = getDBConnection();
        $rlIns  = $rlConn->prepare("INSERT INTO login_attempts (ip_address) VALUES (?)");
        $rlIns->bind_param('s', $ip);
        $rlIns->execute();
        $rlIns->close();
        $rlConn->close();

        // Generic message — do not reveal whether username/password was wrong
        $error = 'Invalid credentials. Please try again.';
        $stmt->close();
        $conn->close();
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Portal | BeautyVerify.ke</title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link href="https://fonts.googleapis.com/css2?family=Cormorant+Garamond:wght@400;600;700&family=DM+Sans:wght@300;400;500&display=swap" rel="stylesheet">
    <style>
        :root {
            --rose:    #DC5064;
            --rose-dk: #b83d52;
            --cream:   #f9f8f4;
            --ink:     #1e1e1e;
            --muted:   #888;
            --border:  #e8e4df;
            --error:   #b83d52;
        }
        * { margin:0; padding:0; box-sizing:border-box; }
        body {
            background: var(--cream);
            font-family: 'DM Sans', sans-serif;
            min-height: 100vh;
            display: flex;
            flex-direction: column;
        }
        nav {
            padding: 20px 40px;
            display: flex;
            justify-content: space-between;
            align-items: center;
            border-bottom: 1px solid var(--border);
        }
        .logo { font-family:'Cormorant Garamond',serif; font-size:1.5rem; font-weight:700; }
        .logo span { color: var(--rose); }
        nav a { color:var(--muted); font-size:.85rem; text-decoration:none; }
        nav a:hover { color: var(--rose); }

        .page-wrap {
            flex:1;
            display: grid;
            grid-template-columns: 1fr 1fr;
            min-height: calc(100vh - 65px);
        }
        .panel-left {
            background: linear-gradient(145deg, #2d1b24 0%, #4a2335 50%, #DC5064 100%);
            display: flex;
            flex-direction: column;
            justify-content: center;
            padding: 60px;
            gap: 24px;
        }
        .panel-left h2 { font-family:'Cormorant Garamond',serif; font-size:2.8rem; color:#fff; line-height:1.15; }
        .panel-left p  { color:rgba(255,255,255,.65); font-size:.95rem; line-height:1.7; }

        .panel-right {
            display: flex;
            align-items: center;
            justify-content: center;
            padding: 60px 40px;
        }
        .form-card { width:100%; max-width:420px; }
        .form-card h1 { font-family:'Cormorant Garamond',serif; font-size:2.2rem; margin-bottom:6px; }
        .form-card .sub { color:var(--muted); font-size:.88rem; margin-bottom:32px; }
        .form-card .sub a { color:var(--rose); text-decoration:none; font-weight:500; }

        .alert.error { background:#fbeaea; color:var(--error); border-left:3px solid var(--error); padding:12px 16px; border-radius:10px; font-size:.88rem; margin-bottom:20px; }

        .field { margin-bottom:18px; }
        label { display:block; font-size:.82rem; font-weight:500; margin-bottom:6px; color:#555; }
        input[type=text], input[type=password] {
            width:100%; padding:13px 16px;
            border:1.5px solid var(--border);
            border-radius:10px; font-size:.95rem;
            font-family:'DM Sans',sans-serif;
            background:#fff; color:var(--ink);
            outline:none; transition:border-color .2s, box-shadow .2s;
        }
        input:focus { border-color:var(--rose); box-shadow:0 0 0 3px rgba(220,80,100,.1); }

        .btn-primary {
            width:100%; padding:14px; background:var(--rose);
            color:#fff; border:none; border-radius:10px;
            font-size:1rem; font-weight:600; cursor:pointer;
            transition:background .2s,transform .1s; margin-top:6px;
            font-family:'DM Sans',sans-serif;
        }
        .btn-primary:hover  { background:var(--rose-dk); }
        .btn-primary:active { transform:scale(.98); }

        .forgot { text-align:right; margin-top:-10px; margin-bottom:16px; }
        .forgot a { font-size:.82rem; color:var(--muted); text-decoration:none; }
        .forgot a:hover { color:var(--rose); }

        @media (max-width:768px) {
            .page-wrap { grid-template-columns:1fr; }
            .panel-left { display:none; }
            nav { padding:16px 20px; }
        }
    </style>
</head>
<body>
    <nav>
        <div class="logo">🛡️ BeautyVerify<span>.ke</span></div>
        <a href="index.html">← Back to site</a>
    </nav>

    <div class="page-wrap">
        <div class="panel-left">
            <p style="color:rgba(255,255,255,.5);font-size:.8rem;letter-spacing:.12em;text-transform:uppercase;">Admin Portal</p>
            <h2>Welcome Back, Guardian</h2>
            <p>Sign in to manage the product verification database and protect Kenyan consumers from counterfeit beauty products.</p>
        </div>

        <div class="panel-right">
            <div class="form-card">
                <h1>Sign In</h1>
                <p class="sub">Authorized personnel only.</p>

                <?php if ($error): ?>
                    <div class="alert error"><?= htmlspecialchars($error) ?></div>
                <?php endif; ?>

                <form method="POST" action="portal.php" autocomplete="off">
                    <div class="field">
                        <label for="username">Username or Email</label>
                        <input type="text" id="username" name="username"
                               value="<?= htmlspecialchars($_POST['username'] ?? '') ?>"
                               placeholder="Enter your username or email" autocomplete="off" required>
                    </div>
                    <div class="field">
                        <label for="password">Password</label>
                        <input type="password" id="password" name="password" placeholder="Enter your password" autocomplete="new-password" required>
                    </div>
                    <div class="forgot"><a href="#">Forgot password?</a></div>
                    <button type="submit" class="btn-primary">Sign In →</button>
                </form>
            </div>
        </div>
    </div>
</body>
</html>