<?php
session_start();

function isLoggedIn(): bool {
    return isset($_SESSION['admin_id']);
}

function requireLogin(): void {
    if (!isLoggedIn()) {
        // Correct path to reach login.php from the config folder
        header('Location: ../portal.php');
        exit();
    }
}

function getCurrentAdmin(): array {
    return [
        'admin_id' => $_SESSION['admin_id'] ?? null,
        'username' => $_SESSION['username'] ?? null,
        'email'    => $_SESSION['email']    ?? null,
    ];
}

function logout(): void {
    session_unset();
    session_destroy();
    header('Location: ../portal.php');
    exit();
}
?>