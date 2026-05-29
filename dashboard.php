<?php
require_once 'config/auth.php';
require_once 'config/db.php';
requireLogin();

// ── Session timeout: 30 minutes of inactivity ──────────────────
$timeout = 30 * 60;
if (isset($_SESSION['last_activity']) && (time() - $_SESSION['last_activity']) > $timeout) {
    session_unset(); session_destroy();
    header('Location: portal.php?timeout=1');
    exit();
}
$_SESSION['last_activity'] = time();

// ── CSRF token ──────────────────────────────────────────────────
if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}
$csrf = $_SESSION['csrf_token'];

$admin   = getCurrentAdmin();
$conn    = getDBConnection();
$message = '';
$msgType = '';

/* ═══════════════════════════════════════════════════════════
   HANDLE POST ACTIONS
═══════════════════════════════════════════════════════════ */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    // CSRF check
    if (!hash_equals($csrf, $_POST['csrf_token'] ?? '')) {
        die('Invalid request.');
    }

    $action = $_POST['action'] ?? '';

    /* ── SOFT DELETE (move to recycle bin) ── */
    if ($action === 'delete') {
        $pid  = (int)($_POST['product_id'] ?? 0);
        $stmt = $conn->prepare("UPDATE products SET deleted_at = NOW() WHERE product_id = ?");
        $stmt->bind_param('i', $pid);
        $stmt->execute() ? ($message = 'Product moved to recycle bin.') && ($msgType = 'success')
                         : ($message = 'Failed to delete product.')     && ($msgType = 'error');
        $stmt->close();
    }

    /* ── RESTORE from recycle bin ── */
    if ($action === 'restore') {
        $pid  = (int)($_POST['product_id'] ?? 0);
        $stmt = $conn->prepare("UPDATE products SET deleted_at = NULL WHERE product_id = ?");
        $stmt->bind_param('i', $pid);
        $stmt->execute() ? ($message = 'Product restored successfully.') && ($msgType = 'success')
                         : ($message = 'Failed to restore product.')      && ($msgType = 'error');
        $stmt->close();
    }

    /* ── PERMANENT DELETE ── */
    if ($action === 'permanent_delete') {
        $pid  = (int)($_POST['product_id'] ?? 0);
        $stmt = $conn->prepare("DELETE FROM products WHERE product_id = ? AND deleted_at IS NOT NULL");
        $stmt->bind_param('i', $pid);
        $stmt->execute() ? ($message = 'Product permanently deleted.') && ($msgType = 'success')
                         : ($message = 'Failed to permanently delete.') && ($msgType = 'error');
        $stmt->close();
    }

    /* ── ADD ── */
    if ($action === 'add') {
        $name        = trim($_POST['name']        ?? '');
        $unique_code = trim($_POST['unique_code'] ?? '');
        $batch       = trim($_POST['batch_number']?? '');
        $mfg         = $_POST['mfg_date']         ?? '';
        $exp         = $_POST['exp_date']          ?? '';
        $description = trim($_POST['description'] ?? '');
        $ingredients = trim($_POST['ingredients'] ?? '');

        if (empty($name) || empty($unique_code) || empty($mfg) || empty($exp)) {
            $message = 'Name, Unique Code, Mfg Date and Exp Date are required.';
            $msgType = 'error';
        } else {
            $stmt = $conn->prepare(
                "INSERT INTO products (name, unique_code, batch_number, mfg_date, exp_date, description, ingredients, added_by)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?)"
            );
            $stmt->bind_param('sssssssi', $name, $unique_code, $batch, $mfg, $exp, $description, $ingredients, $admin['admin_id']);
            if ($stmt->execute()) {
                $message = "Product \"$name\" added successfully!";
                $msgType = 'success';
            } else {
                $message = $conn->errno === 1062
                    ? 'That unique code already exists.'
                    : 'Failed to add product. Please try again.';
                $msgType = 'error';
            }
            $stmt->close();
        }
    }

    /* ── EDIT ── */
    if ($action === 'edit') {
        $pid         = (int)($_POST['product_id'] ?? 0);
        $name        = trim($_POST['name']        ?? '');
        $unique_code = trim($_POST['unique_code'] ?? '');
        $batch       = trim($_POST['batch_number']?? '');
        $mfg         = $_POST['mfg_date']         ?? '';
        $exp         = $_POST['exp_date']          ?? '';
        $description = trim($_POST['description'] ?? '');
        $ingredients = trim($_POST['ingredients'] ?? '');

        if (empty($name) || empty($unique_code) || empty($mfg) || empty($exp)) {
            $message = 'Name, Unique Code, Mfg Date and Exp Date are required.';
            $msgType = 'error';
        } else {
            $stmt = $conn->prepare(
                "UPDATE products SET name=?, unique_code=?, batch_number=?, mfg_date=?, exp_date=?,
                 description=?, ingredients=? WHERE product_id=?"
            );
            $stmt->bind_param('sssssssi', $name, $unique_code, $batch, $mfg, $exp, $description, $ingredients, $pid);
            $stmt->execute()
                ? ($message = 'Product updated successfully.') && ($msgType = 'success')
                : ($message = $conn->errno === 1062 ? 'Unique code already in use.' : 'Failed to update.') && ($msgType = 'error');
            $stmt->close();
        }
    }
}

/* ═══════════════════════════════════════════════════════════
   CSV EXPORT
═══════════════════════════════════════════════════════════ */
if (isset($_GET['export']) && $_GET['export'] === 'csv') {
    $result = $conn->query("SELECT name, unique_code, batch_number, mfg_date, exp_date, description, ingredients, created_at FROM products WHERE deleted_at IS NULL ORDER BY created_at DESC");
    header('Content-Type: text/csv');
    header('Content-Disposition: attachment; filename="beautyverify_products_' . date('Y-m-d') . '.csv"');
    $out = fopen('php://output', 'w');
    fputcsv($out, ['Product Name','Unique Code','Batch Number','Mfg Date','Exp Date','Description','Ingredients','Added On']);
    while ($row = $result->fetch_assoc()) {
        fputcsv($out, $row);
    }
    fclose($out);
    $conn->close();
    exit();
}

/* ═══════════════════════════════════════════════════════════
   VIEW: recycle bin or active products
═══════════════════════════════════════════════════════════ */
$view    = $_GET['view']   ?? 'active';  // 'active' or 'trash'
$search  = trim($_GET['search'] ?? '');
$page    = max(1, (int)($_GET['page'] ?? 1));
$perPage = 10;
$offset  = ($page - 1) * $perPage;

$whereDeleted = $view === 'trash' ? 'p.deleted_at IS NOT NULL' : 'p.deleted_at IS NULL';

if ($search !== '') {
    $like = "%$search%";
    $countStmt = $conn->prepare("SELECT COUNT(*) FROM products p WHERE $whereDeleted AND (p.name LIKE ? OR p.unique_code LIKE ? OR p.batch_number LIKE ?)");
    $countStmt->bind_param('sss', $like, $like, $like);
    $countStmt->execute();
    $countStmt->bind_result($totalRows);
    $countStmt->fetch();
    $countStmt->close();

    $stmt = $conn->prepare(
        "SELECT p.*, a.username AS added_by_name FROM products p
         LEFT JOIN admins a ON p.added_by = a.admin_id
         WHERE $whereDeleted AND (p.name LIKE ? OR p.unique_code LIKE ? OR p.batch_number LIKE ?)
         ORDER BY p.created_at DESC LIMIT ? OFFSET ?"
    );
    $stmt->bind_param('sssii', $like, $like, $like, $perPage, $offset);
} else {
    $countStmt = $conn->prepare("SELECT COUNT(*) FROM products p WHERE $whereDeleted");
    $countStmt->execute();
    $countStmt->bind_result($totalRows);
    $countStmt->fetch();
    $countStmt->close();

    $stmt = $conn->prepare(
        "SELECT p.*, a.username AS added_by_name FROM products p
         LEFT JOIN admins a ON p.added_by = a.admin_id
         WHERE $whereDeleted ORDER BY p.created_at DESC LIMIT ? OFFSET ?"
    );
    $stmt->bind_param('ii', $perPage, $offset);
}

$stmt->execute();
$products  = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
$stmt->close();

$totalPages = max(1, ceil($totalRows / $perPage));

/* ── Stats (always from active products) ── */
$statsRes      = $conn->query("SELECT exp_date FROM products WHERE deleted_at IS NULL");
$allActive     = $statsRes->fetch_all(MYSQLI_ASSOC);
$today         = date('Y-m-d');
$totalActive   = count($allActive);
$expiredCount  = count(array_filter($allActive, fn($p) => $p['exp_date'] < $today));
$validCount    = $totalActive - $expiredCount;
$trashCount    = $conn->query("SELECT COUNT(*) AS c FROM products WHERE deleted_at IS NOT NULL")->fetch_assoc()['c'];

$conn->close();
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Admin Dashboard | BeautyVerify.ke</title>
    <link rel="icon" href="data:image/svg+xml,<svg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 100 100'><text y='.9em' font-size='90'>🛡️</text></svg>">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link href="https://fonts.googleapis.com/css2?family=Cormorant+Garamond:wght@400;600;700&family=DM+Sans:wght@300;400;500&display=swap" rel="stylesheet">
    <style>
        :root {
            --rose:       #DC5064;
            --rose-dk:    #b83d52;
            --rose-lt:    #fbeaea;
            --cream:      #f9f8f4;
            --ink:        #1e1e1e;
            --muted:      #888;
            --border:     #e8e4df;
            --sidebar:    #1e1218;
            --sidebar-w:  240px;
            --success:    #2d7a3a;
            --success-bg: #e8f5e9;
            --error:      #b83d52;
            --error-bg:   #fbeaea;
            --card:       #ffffff;
        }
        * { margin:0; padding:0; box-sizing:border-box; }
        html { scroll-behavior:smooth; }
        body { font-family:'DM Sans',sans-serif; background:var(--cream); color:var(--ink); display:flex; min-height:100vh; }

        /* ─── SIDEBAR ─── */
        .sidebar {
            width: var(--sidebar-w);
            background: var(--sidebar);
            display: flex;
            flex-direction: column;
            padding: 0;
            position: fixed;
            height: 100vh;
            z-index: 100;
            transition: transform .3s;
        }
        .sidebar-logo {
            padding: 24px 24px 20px;
            font-family: 'Cormorant Garamond', serif;
            font-size: 1.3rem;
            color: #fff;
            border-bottom: 1px solid rgba(255,255,255,.08);
        }
        .sidebar-logo span { color: var(--rose); }
        .sidebar-admin {
            padding: 16px 24px;
            border-bottom: 1px solid rgba(255,255,255,.08);
        }
        .sidebar-admin p    { font-size:.72rem; color:rgba(255,255,255,.4); text-transform:uppercase; letter-spacing:.1em; margin-bottom:3px; }
        .sidebar-admin strong { color:#fff; font-size:.88rem; }
        .sidebar nav { padding: 12px 0; flex:1; overflow-y:auto; }
        .sidebar nav a {
            display: flex; align-items: center; gap: 12px;
            padding: 11px 24px;
            color: rgba(255,255,255,.55);
            text-decoration: none; font-size:.88rem;
            transition: .2s; border-left: 3px solid transparent;
        }
        .sidebar nav a:hover  { background:rgba(220,80,100,.1); color:#fff; }
        .sidebar nav a.active { background:rgba(220,80,100,.15); color:#fff; border-left-color:var(--rose); }
        .sidebar nav .nav-badge {
            margin-left:auto; background:var(--rose); color:#fff;
            font-size:.7rem; font-weight:700; padding:2px 7px; border-radius:10px;
        }
        .sidebar-footer {
            padding: 16px 24px;
            border-top: 1px solid rgba(255,255,255,.08);
        }
        .sidebar-footer a {
            color: rgba(255,255,255,.4); text-decoration:none;
            font-size:.82rem; display:flex; align-items:center; gap:8px; transition:.2s;
        }
        .sidebar-footer a:hover { color: var(--rose); }

        /* Mobile sidebar toggle */
        .sidebar-toggle {
            display: none;
            position: fixed; top:16px; left:16px; z-index:200;
            background:var(--sidebar); color:#fff; border:none;
            width:40px; height:40px; border-radius:10px;
            font-size:1.2rem; cursor:pointer; align-items:center; justify-content:center;
        }
        .sidebar-overlay {
            display:none; position:fixed; inset:0;
            background:rgba(0,0,0,.5); z-index:99;
        }

        /* ─── MAIN ─── */
        .main { margin-left:var(--sidebar-w); flex:1; padding:36px 40px; min-width:0; }

        .page-header { margin-bottom:28px; display:flex; justify-content:space-between; align-items:flex-start; flex-wrap:wrap; gap:12px; }
        .page-header h1 { font-family:'Cormorant Garamond',serif; font-size:2rem; }
        .page-header p  { color:var(--muted); font-size:.88rem; margin-top:3px; }

        /* ─── STATS ─── */
        .stats { display:grid; grid-template-columns:repeat(4,1fr); gap:16px; margin-bottom:28px; }
        .stat-card {
            background:var(--card); border:1px solid var(--border);
            border-radius:14px; padding:20px 24px;
        }
        .stat-card .label { font-size:.72rem; color:var(--muted); text-transform:uppercase; letter-spacing:.08em; margin-bottom:6px; }
        .stat-card .value { font-size:2rem; font-weight:700; font-family:'Cormorant Garamond',serif; }
        .stat-card.rose   .value { color:var(--rose); }
        .stat-card.green  .value { color:var(--success); }
        .stat-card.orange .value { color:#d97706; }
        .stat-card.gray   .value { color:#666; }

        /* ─── ALERT ─── */
        .alert { padding:13px 18px; border-radius:10px; font-size:.88rem; margin-bottom:20px; }
        .alert.success { background:var(--success-bg); color:var(--success); border-left:3px solid var(--success); }
        .alert.error   { background:var(--error-bg);   color:var(--error);   border-left:3px solid var(--error);   }

        /* ─── TOOLBAR ─── */
        .toolbar { display:flex; justify-content:space-between; align-items:center; gap:12px; margin-bottom:18px; flex-wrap:wrap; }
        .toolbar-left  { display:flex; gap:10px; align-items:center; flex:1; flex-wrap:wrap; }
        .toolbar-right { display:flex; gap:10px; align-items:center; flex-wrap:wrap; }

        .search-bar {
            display:flex; background:#fff; border:1.5px solid var(--border);
            border-radius:10px; overflow:hidden; min-width:220px; max-width:360px; flex:1;
        }
        .search-bar input  { flex:1; padding:10px 14px; border:none; outline:none; font-size:.88rem; font-family:'DM Sans',sans-serif; }
        .search-bar button { padding:0 14px; background:var(--rose); border:none; color:#fff; cursor:pointer; transition:.2s; }
        .search-bar button:hover { background:var(--rose-dk); }

        .btn { padding:10px 20px; border:none; border-radius:10px; font-size:.88rem; font-weight:600; cursor:pointer; font-family:'DM Sans',sans-serif; transition:.2s; text-decoration:none; display:inline-flex; align-items:center; gap:7px; }
        .btn-primary { background:var(--rose); color:#fff; }
        .btn-primary:hover { background:var(--rose-dk); }
        .btn-outline { background:#fff; color:var(--ink); border:1.5px solid var(--border); }
        .btn-outline:hover { border-color:var(--rose); color:var(--rose); }
        .btn-danger  { background:var(--error-bg); color:var(--error); border:1px solid #f5c6cb; }
        .btn-danger:hover { background:#f5c6cb; }
        .btn-success { background:var(--success-bg); color:var(--success); border:1px solid #c3e6cb; }
        .btn-success:hover { background:#c3e6cb; }

        /* ─── VIEW TABS ─── */
        .view-tabs { display:flex; gap:6px; margin-bottom:18px; }
        .view-tab { padding:8px 18px; border-radius:8px; font-size:.85rem; font-weight:500; cursor:pointer; text-decoration:none; border:1.5px solid var(--border); background:#fff; color:var(--muted); transition:.2s; }
        .view-tab.active { background:var(--rose); color:#fff; border-color:var(--rose); }

        /* ─── TABLE ─── */
        .table-wrap { background:var(--card); border:1px solid var(--border); border-radius:16px; overflow:hidden; overflow-x:auto; }
        table { width:100%; border-collapse:collapse; min-width:600px; }
        thead { background:var(--cream); }
        th { padding:13px 16px; text-align:left; font-size:.72rem; text-transform:uppercase; letter-spacing:.08em; color:var(--muted); font-weight:600; border-bottom:1px solid var(--border); white-space:nowrap; }
        td { padding:13px 16px; font-size:.86rem; border-bottom:1px solid var(--border); vertical-align:middle; }
        tr:last-child td { border-bottom:none; }
        tr:hover td { background:#fafafa; }

        .badge-valid   { background:#e8f5e9; color:var(--success); padding:3px 10px; border-radius:20px; font-size:.72rem; font-weight:600; white-space:nowrap; }
        .badge-expired { background:var(--error-bg); color:var(--error); padding:3px 10px; border-radius:20px; font-size:.72rem; font-weight:600; white-space:nowrap; }
        .code { font-family:monospace; background:var(--cream); padding:3px 8px; border-radius:6px; font-size:.8rem; }

        .action-btns { display:flex; gap:6px; flex-wrap:wrap; }
        .btn-edit, .btn-del, .btn-restore, .btn-perm-del {
            padding:5px 12px; border:none; border-radius:7px;
            font-size:.78rem; font-weight:600; cursor:pointer;
            font-family:'DM Sans',sans-serif; transition:.2s;
        }
        .btn-edit    { background:var(--cream); color:var(--ink); border:1px solid var(--border); }
        .btn-edit:hover { background:#e8e4df; }
        .btn-del     { background:var(--error-bg); color:var(--error); }
        .btn-del:hover { background:#f5c6cb; }
        .btn-restore { background:var(--success-bg); color:var(--success); }
        .btn-restore:hover { background:#c3e6cb; }
        .btn-perm-del { background:#fff0f0; color:#8b0000; border:1px solid #f5c6cb; }
        .btn-perm-del:hover { background:#ffd6d6; }

        .empty-state { text-align:center; padding:60px 20px; color:var(--muted); }
        .empty-state .icon { font-size:3rem; margin-bottom:12px; }

        /* ─── PAGINATION ─── */
        .pagination { display:flex; align-items:center; justify-content:space-between; padding:16px 20px; border-top:1px solid var(--border); background:var(--cream); flex-wrap:wrap; gap:12px; }
        .pagination-info { font-size:.82rem; color:var(--muted); }
        .pagination-btns { display:flex; gap:6px; }
        .pg-btn {
            padding:6px 12px; border:1.5px solid var(--border); border-radius:8px;
            background:#fff; font-size:.82rem; cursor:pointer; font-family:'DM Sans',sans-serif;
            text-decoration:none; color:var(--ink); transition:.2s;
        }
        .pg-btn:hover { border-color:var(--rose); color:var(--rose); }
        .pg-btn.active { background:var(--rose); color:#fff; border-color:var(--rose); }
        .pg-btn:disabled, .pg-btn.disabled { opacity:.4; cursor:not-allowed; pointer-events:none; }

        /* ─── MODAL ─── */
        .modal-overlay {
            position:fixed; inset:0; background:rgba(0,0,0,.55);
            display:flex; align-items:center; justify-content:center;
            z-index:200; opacity:0; visibility:hidden; transition:.25s;
        }
        .modal-overlay.open { opacity:1; visibility:visible; }
        .modal {
            background:#fff; border-radius:20px; padding:36px;
            width:90%; max-width:580px; max-height:90vh; overflow-y:auto;
            transform:translateY(20px); transition:.25s;
        }
        .modal-overlay.open .modal { transform:translateY(0); }
        .modal h2 { font-family:'Cormorant Garamond',serif; font-size:1.7rem; margin-bottom:20px; }
        .form-grid { display:grid; grid-template-columns:1fr 1fr; gap:14px; }
        .form-full  { grid-column:1/-1; }
        .field label { display:block; font-size:.78rem; font-weight:500; color:#555; margin-bottom:5px; }
        .field input, .field textarea {
            width:100%; padding:10px 13px; border:1.5px solid var(--border); border-radius:9px;
            font-size:.88rem; font-family:'DM Sans',sans-serif; outline:none; transition:.2s; resize:vertical;
        }
        .field input:focus, .field textarea:focus { border-color:var(--rose); box-shadow:0 0 0 3px rgba(220,80,100,.1); }
        .modal-footer { display:flex; gap:12px; margin-top:22px; justify-content:flex-end; }
        .btn-cancel { padding:10px 20px; background:var(--cream); color:var(--ink); border:1px solid var(--border); border-radius:9px; font-size:.88rem; font-weight:600; cursor:pointer; font-family:'DM Sans',sans-serif; }
        .btn-save   { padding:10px 20px; background:var(--rose); color:#fff; border:none; border-radius:9px; font-size:.88rem; font-weight:600; cursor:pointer; font-family:'DM Sans',sans-serif; transition:.2s; }
        .btn-save:hover { background:var(--rose-dk); }
        .req { color:var(--rose); }

        /* ─── SESSION TIMEOUT WARNING ─── */
        #timeout-warning {
            display:none; position:fixed; bottom:24px; right:24px;
            background:#1e1218; color:#fff; padding:16px 20px;
            border-radius:14px; font-size:.88rem; z-index:300;
            box-shadow:0 8px 30px rgba(0,0,0,.25); max-width:300px;
        }
        #timeout-warning strong { color:var(--rose); }
        #timeout-warning button { margin-top:10px; padding:7px 16px; background:var(--rose); color:#fff; border:none; border-radius:7px; cursor:pointer; font-size:.82rem; font-family:'DM Sans',sans-serif; }

        /* ─── RESPONSIVE ─── */
        @media (max-width:900px) {
            .sidebar { transform:translateX(-100%); }
            .sidebar.open { transform:translateX(0); }
            .sidebar-overlay.open { display:block; }
            .sidebar-toggle { display:flex; }
            .main { margin-left:0; padding:24px 16px; padding-top:70px; }
            .stats { grid-template-columns:repeat(2,1fr); }
        }
        @media (max-width:600px) {
            .stats { grid-template-columns:1fr 1fr; }
            .form-grid { grid-template-columns:1fr; }
            th:nth-child(3), td:nth-child(3),
            th:nth-child(4), td:nth-child(4) { display:none; }
        }
    </style>
</head>
<body>

<!-- Mobile toggle -->
<button class="sidebar-toggle" id="sidebarToggle">☰</button>
<div class="sidebar-overlay" id="sidebarOverlay"></div>

<!-- ═══ SIDEBAR ═══ -->
<aside class="sidebar" id="sidebar">
    <div class="sidebar-logo">🛡️ BeautyVerify<span>.ke</span></div>
    <div class="sidebar-admin">
        <p>Signed in as</p>
        <strong><?= htmlspecialchars($admin['username']) ?></strong>
    </div>
    <nav>
        <a href="dashboard.php" class="<?= $view === 'active' ? 'active' : '' ?>">
            <span>📦</span> <span>Products</span>
        </a>
        <a href="dashboard.php?view=trash" class="<?= $view === 'trash' ? 'active' : '' ?>">
            <span>🗑️</span> <span>Recycle Bin</span>
            <?php if ($trashCount > 0): ?>
                <span class="nav-badge"><?= $trashCount ?></span>
            <?php endif; ?>
        </a>
        <a href="index.html" target="_blank">
            <span>🌐</span> <span>Public Site</span>
        </a>
    </nav>
    <div class="sidebar-footer">
        <a href="logout.php">🚪 <span>Sign Out</span></a>
    </div>
</aside>

<!-- ═══ MAIN CONTENT ═══ -->
<main class="main">
    <div class="page-header">
        <div>
            <h1><?= $view === 'trash' ? '🗑️ Recycle Bin' : 'Product Management' ?></h1>
            <p><?= $view === 'trash' ? 'Deleted products — restore or permanently remove.' : 'Add, edit, and manage beauty products in the verification database.' ?></p>
        </div>
        <?php if ($view === 'active'): ?>
        <a href="dashboard.php?export=csv" class="btn btn-outline">⬇ Export CSV</a>
        <?php endif; ?>
    </div>

    <!-- Stats -->
    <div class="stats">
        <div class="stat-card rose">
            <div class="label">Total Products</div>
            <div class="value"><?= $totalActive ?></div>
        </div>
        <div class="stat-card green">
            <div class="label">Valid</div>
            <div class="value"><?= $validCount ?></div>
        </div>
        <div class="stat-card orange">
            <div class="label">Expired</div>
            <div class="value"><?= $expiredCount ?></div>
        </div>
        <div class="stat-card gray">
            <div class="label">In Bin</div>
            <div class="value"><?= $trashCount ?></div>
        </div>
    </div>

    <!-- Alert -->
    <?php if ($message): ?>
        <div class="alert <?= $msgType ?>"><?= htmlspecialchars($message) ?></div>
    <?php endif; ?>

    <!-- Toolbar -->
    <div class="toolbar">
        <div class="toolbar-left">
            <form method="GET" action="dashboard.php" class="search-bar">
                <?php if ($view === 'trash'): ?><input type="hidden" name="view" value="trash"><?php endif; ?>
                <input type="text" name="search" placeholder="Search name, code or batch…" value="<?= htmlspecialchars($search) ?>">
                <button type="submit">🔍</button>
            </form>
            <?php if ($search): ?>
                <a href="dashboard.php<?= $view === 'trash' ? '?view=trash' : '' ?>" class="btn btn-outline" style="font-size:.82rem;">✕ Clear</a>
            <?php endif; ?>
        </div>
        <div class="toolbar-right">
            <?php if ($view === 'active'): ?>
                <button class="btn btn-primary" onclick="openAddModal()">+ Add Product</button>
            <?php endif; ?>
        </div>
    </div>

    <!-- Table -->
    <div class="table-wrap">
        <?php if (empty($products)): ?>
            <div class="empty-state">
                <div class="icon"><?= $view === 'trash' ? '🗑️' : '📦' ?></div>
                <p><?= $view === 'trash' ? 'Recycle bin is empty.' : ($search ? 'No products match your search.' : 'No products yet. Add your first one!') ?></p>
            </div>
        <?php else: ?>
        <table>
            <thead>
                <tr>
                    <th>Product Name</th>
                    <th>Unique Code</th>
                    <th>Batch #</th>
                    <th>Mfg Date</th>
                    <th>Exp Date</th>
                    <th>Status</th>
                    <th>Actions</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($products as $p):
                    $isExpired = $p['exp_date'] < $today;
                ?>
                <tr>
                    <td><strong><?= htmlspecialchars($p['name']) ?></strong></td>
                    <td><span class="code"><?= htmlspecialchars($p['unique_code']) ?></span></td>
                    <td><?= htmlspecialchars($p['batch_number'] ?: '—') ?></td>
                    <td><?= htmlspecialchars($p['mfg_date']) ?></td>
                    <td><?= htmlspecialchars($p['exp_date']) ?></td>
                    <td>
                        <?php if ($view === 'trash'): ?>
                            <span style="background:#f0f0f0; color:#666; padding:3px 10px; border-radius:20px; font-size:.72rem; font-weight:600;">Deleted</span>
                        <?php elseif ($isExpired): ?>
                            <span class="badge-expired">Expired</span>
                        <?php else: ?>
                            <span class="badge-valid">Valid</span>
                        <?php endif; ?>
                    </td>
                    <td>
                        <div class="action-btns">
                            <?php if ($view === 'trash'): ?>
                                <form method="POST" action="dashboard.php?view=trash" style="display:inline">
                                    <input type="hidden" name="csrf_token" value="<?= $csrf ?>">
                                    <input type="hidden" name="action" value="restore">
                                    <input type="hidden" name="product_id" value="<?= $p['product_id'] ?>">
                                    <button type="submit" class="btn-restore">♻️ Restore</button>
                                </form>
                                <form method="POST" action="dashboard.php?view=trash" style="display:inline"
                                      onsubmit="return confirm('Permanently delete «<?= htmlspecialchars($p['name'], ENT_QUOTES) ?>»? This CANNOT be undone.')">
                                    <input type="hidden" name="csrf_token" value="<?= $csrf ?>">
                                    <input type="hidden" name="action" value="permanent_delete">
                                    <input type="hidden" name="product_id" value="<?= $p['product_id'] ?>">
                                    <button type="submit" class="btn-perm-del">🗑 Delete Forever</button>
                                </form>
                            <?php else: ?>
                                <button class="btn-edit" onclick="openEditModal(<?= htmlspecialchars(json_encode($p), ENT_QUOTES) ?>)">✏️ Edit</button>
                                <form method="POST" action="dashboard.php" style="display:inline"
                                      onsubmit="return confirm('Move «<?= htmlspecialchars($p['name'], ENT_QUOTES) ?>» to recycle bin?')">
                                    <input type="hidden" name="csrf_token" value="<?= $csrf ?>">
                                    <input type="hidden" name="action" value="delete">
                                    <input type="hidden" name="product_id" value="<?= $p['product_id'] ?>">
                                    <button type="submit" class="btn-del">🗑 Delete</button>
                                </form>
                            <?php endif; ?>
                        </div>
                    </td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>

        <!-- Pagination -->
        <?php if ($totalPages > 1): ?>
        <div class="pagination">
            <div class="pagination-info">
                Showing <?= $offset + 1 ?>–<?= min($offset + $perPage, $totalRows) ?> of <?= $totalRows ?> products
            </div>
            <div class="pagination-btns">
                <?php
                $base = "dashboard.php?view=$view" . ($search ? "&search=" . urlencode($search) : "");
                ?>
                <a href="<?= $base ?>&page=<?= max(1,$page-1) ?>" class="pg-btn <?= $page <= 1 ? 'disabled' : '' ?>">← Prev</a>
                <?php for ($i = max(1,$page-2); $i <= min($totalPages,$page+2); $i++): ?>
                    <a href="<?= $base ?>&page=<?= $i ?>" class="pg-btn <?= $i === $page ? 'active' : '' ?>"><?= $i ?></a>
                <?php endfor; ?>
                <a href="<?= $base ?>&page=<?= min($totalPages,$page+1) ?>" class="pg-btn <?= $page >= $totalPages ? 'disabled' : '' ?>">Next →</a>
            </div>
        </div>
        <?php endif; ?>
        <?php endif; ?>
    </div>
</main>

<!-- ═══ ADD MODAL ═══ -->
<div class="modal-overlay" id="addModal">
    <div class="modal">
        <h2>Add New Product</h2>
        <form method="POST" action="dashboard.php">
            <input type="hidden" name="csrf_token" value="<?= $csrf ?>">
            <input type="hidden" name="action" value="add">
            <div class="form-grid">
                <div class="field form-full">
                    <label>Product Name <span class="req">*</span></label>
                    <input type="text" name="name" placeholder="e.g. GlowUp Serum" required>
                </div>
                <div class="field form-full">
                    <label>Unique Code <span class="req">*</span></label>
                    <input type="text" name="unique_code" placeholder="e.g. BV-2024-GLOW-8821" required>
                </div>
                <div class="field">
                    <label>Batch Number</label>
                    <input type="text" name="batch_number" placeholder="e.g. BATCH-001">
                </div>
                <div class="field"><label>&nbsp;</label></div>
                <div class="field">
                    <label>Manufacturing Date <span class="req">*</span></label>
                    <input type="date" name="mfg_date" required>
                </div>
                <div class="field">
                    <label>Expiry Date <span class="req">*</span></label>
                    <input type="date" name="exp_date" required>
                </div>
               
                <div class="field form-full">
                    <label>Ingredients</label>
                    <textarea name="ingredients" rows="3" placeholder="List of ingredients…"></textarea>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn-cancel" onclick="closeModal('addModal')">Cancel</button>
                <button type="submit" class="btn-save">Add Product</button>
            </div>
        </form>
    </div>
</div>

<!-- ═══ EDIT MODAL ═══ -->
<div class="modal-overlay" id="editModal">
    <div class="modal">
        <h2>Edit Product</h2>
        <form method="POST" action="dashboard.php">
            <input type="hidden" name="csrf_token" value="<?= $csrf ?>">
            <input type="hidden" name="action" value="edit">
            <input type="hidden" name="product_id" id="edit_product_id">
            <div class="form-grid">
                <div class="field form-full">
                    <label>Product Name <span class="req">*</span></label>
                    <input type="text" name="name" id="edit_name" required>
                </div>
                <div class="field form-full">
                    <label>Unique Code <span class="req">*</span></label>
                    <input type="text" name="unique_code" id="edit_unique_code" required>
                </div>
                <div class="field">
                    <label>Batch Number</label>
                    <input type="text" name="batch_number" id="edit_batch_number">
                </div>
                <div class="field"><label>&nbsp;</label></div>
                <div class="field">
                    <label>Manufacturing Date <span class="req">*</span></label>
                    <input type="date" name="mfg_date" id="edit_mfg_date" required>
                </div>
                <div class="field">
                    <label>Expiry Date <span class="req">*</span></label>
                    <input type="date" name="exp_date" id="edit_exp_date" required>
                </div>
                <div class="field form-full">
                    <label>Description</label>
                    <textarea name="description" id="edit_description" rows="3"></textarea>
                </div>
                <div class="field form-full">
                    <label>Ingredients</label>
                    <textarea name="ingredients" id="edit_ingredients" rows="3"></textarea>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn-cancel" onclick="closeModal('editModal')">Cancel</button>
                <button type="submit" class="btn-save">Save Changes</button>
            </div>
        </form>
    </div>
</div>

<!-- Session timeout warning -->
<div id="timeout-warning">
    ⏱ Your session will expire in <strong id="timeout-countdown">5:00</strong>.<br>
    <button onclick="resetTimeout()">Stay Logged In</button>
</div>

<script>
// ── Modal logic ──
function openAddModal()  { document.getElementById('addModal').classList.add('open'); }
function closeModal(id)  { document.getElementById(id).classList.remove('open'); }

function openEditModal(p) {
    document.getElementById('edit_product_id').value   = p.product_id;
    document.getElementById('edit_name').value         = p.name;
    document.getElementById('edit_unique_code').value  = p.unique_code;
    document.getElementById('edit_batch_number').value = p.batch_number || '';
    document.getElementById('edit_mfg_date').value     = p.mfg_date;
    document.getElementById('edit_exp_date').value     = p.exp_date;
    document.getElementById('edit_description').value  = p.description || '';
    document.getElementById('edit_ingredients').value  = p.ingredients || '';
    document.getElementById('editModal').classList.add('open');
}

document.querySelectorAll('.modal-overlay').forEach(o => {
    o.addEventListener('click', e => { if (e.target === o) o.classList.remove('open'); });
});

// ── Mobile sidebar ──
const sidebar        = document.getElementById('sidebar');
const sidebarToggle  = document.getElementById('sidebarToggle');
const sidebarOverlay = document.getElementById('sidebarOverlay');

sidebarToggle.addEventListener('click', () => {
    sidebar.classList.toggle('open');
    sidebarOverlay.classList.toggle('open');
});
sidebarOverlay.addEventListener('click', () => {
    sidebar.classList.remove('open');
    sidebarOverlay.classList.remove('open');
});

// ── Session timeout warning (warn at 5 min remaining) ──
const SESSION_MINUTES = 30;
const WARN_AT_SECONDS = 5 * 60;
let lastActivity = Date.now();
let warningShown = false;
let countdownInterval;

function resetTimeout() {
    lastActivity = Date.now();
    warningShown = false;
    document.getElementById('timeout-warning').style.display = 'none';
    clearInterval(countdownInterval);
    // Ping server to reset session
    fetch('dashboard.php?ping=1', { credentials: 'same-origin' });
}

['mousemove','keydown','click','scroll'].forEach(e => {
    document.addEventListener(e, () => { lastActivity = Date.now(); });
});

setInterval(() => {
    const idleSeconds = (Date.now() - lastActivity) / 1000;
    const remaining   = SESSION_MINUTES * 60 - idleSeconds;

    if (remaining <= 0) {
        window.location.href = 'portal.php?timeout=1';
        return;
    }

    if (remaining <= WARN_AT_SECONDS && !warningShown) {
        warningShown = true;
        document.getElementById('timeout-warning').style.display = 'block';

        countdownInterval = setInterval(() => {
            const secs = Math.max(0, Math.round(SESSION_MINUTES * 60 - (Date.now() - lastActivity) / 1000));
            const m = Math.floor(secs / 60).toString().padStart(2,'0');
            const s = (secs % 60).toString().padStart(2,'0');
            document.getElementById('timeout-countdown').textContent = `${m}:${s}`;
            if (secs <= 0) clearInterval(countdownInterval);
        }, 1000);
    }
}, 10000);
</script>
</body>
</html>