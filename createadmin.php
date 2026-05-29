<?php
/**
 * ============================================================
 *  BeautyVerify.ke — Developer Admin Creator
 *  HOW TO USE (command line only):
 *    php create_admin.php
 *
 *  SECURITY:
 *  - Block browser access with .htaccess or move this file
 *    outside the web root after use.
 *  - Delete or rename this file once you've created all admins.
 * ============================================================
 */

// ── Block browser access ──────────────────────────────────────
if (php_sapi_name() !== 'cli') {
    http_response_code(403);
    die('403 Forbidden — This script can only be run from the command line.');
}

require_once __DIR__ . '/config/db.php';

echo "\n";
echo "  ╔══════════════════════════════════════╗\n";
echo "  ║   BeautyVerify.ke  Admin Creator     ║\n";
echo "  ╚══════════════════════════════════════╝\n\n";

// ── Collect input ─────────────────────────────────────────────
function prompt(string $label): string {
    echo "  $label: ";
    return trim(fgets(STDIN));
}

$username = prompt('Username');
$email    = prompt('Email');
$password = prompt('Password (min 8 chars)');
$confirm  = prompt('Confirm Password');

echo "\n";

// ── Validate ──────────────────────────────────────────────────
$errors = [];

if (empty($username)) {
    $errors[] = 'Username is required.';
} elseif (!preg_match('/^[a-zA-Z0-9_]{3,50}$/', $username)) {
    $errors[] = 'Username must be 3–50 alphanumeric characters or underscores.';
}

if (empty($email) || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
    $errors[] = 'A valid email address is required.';
}

if (strlen($password) < 8) {
    $errors[] = 'Password must be at least 8 characters.';
}

if ($password !== $confirm) {
    $errors[] = 'Passwords do not match.';
}

if (!empty($errors)) {
    echo "  ✗ Validation failed:\n";
    foreach ($errors as $e) {
        echo "    - $e\n";
    }
    echo "\n";
    exit(1);
}

// ── Insert into DB ────────────────────────────────────────────
$conn = getDBConnection();

$check = $conn->prepare("SELECT admin_id FROM admins WHERE username = ? OR email = ?");
$check->bind_param('ss', $username, $email);
$check->execute();
$check->store_result();

if ($check->num_rows > 0) {
    echo "  ✗ An admin with that username or email already exists.\n\n";
    $check->close();
    $conn->close();
    exit(1);
}
$check->close();

$hash = password_hash($password, PASSWORD_BCRYPT);
$stmt = $conn->prepare("INSERT INTO admins (username, email, password_hash) VALUES (?, ?, ?)");
$stmt->bind_param('sss', $username, $email, $hash);

if ($stmt->execute()) {
    echo "  ✓ Admin account created successfully!\n";
    echo "    Username : $username\n";
    echo "    Email    : $email\n";
    echo "    Login at : /portal.php\n\n";
    echo "  ⚠  Remember to delete or move this file after use.\n\n";
} else {
    echo "  ✗ Database error: " . $conn->error . "\n\n";
    exit(1);
}

$stmt->close();
$conn->close();