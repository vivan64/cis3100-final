<?php
// Log out: mark the user offline, record the time, and end the session.
require __DIR__ . '/../../shared/bootstrap.php';
$pdo = db();

if (!empty($_SESSION['user_id'])) {
    $pdo->prepare('UPDATE users SET last_logout_at = NOW(), is_online = FALSE WHERE id = ?')
        ->execute([(int) $_SESSION['user_id']]);
}

$_SESSION = [];
session_destroy();

session_start();   // a fresh, empty session just to carry the message below
flash('success', 'You\'ve been logged out.');
redirect('index.php');
