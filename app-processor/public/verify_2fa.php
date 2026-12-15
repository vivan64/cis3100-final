<?php
// Every login after the first: ask for the current 6-digit code from the authenticator app.
require __DIR__ . '/../../shared/bootstrap.php';
$pdo = db();

$pendingId = $_SESSION['2fa_pending_user_id'] ?? null;
$user = $pendingId ? find_user_by_id($pdo, (int) $pendingId) : null;
if (!$user) {
    redirect('index.php');
}
if (empty($user['totp_secret'])) {
    redirect('setup_2fa.php');
}

$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    if (totp_verify($user['totp_secret'], $_POST['code'] ?? '')) {
        complete_login($pdo, $user);
        redirect('dashboard.php');
    }
    $error = 'That code didn\'t work. Codes change every 30 seconds, so try the newest one.';
}

render_header('Two-factor check');
?>
<div class="card shadow-sm">
    <div class="card-body p-4 text-center">
        <h1 class="h3 mb-1">Two-factor check</h1>
        <p class="text-muted">Open your authenticator app and enter the 6-digit code for <strong>ListingLab</strong>.</p>
        <?php if ($error): ?><div class="alert alert-danger text-start"><?= e($error) ?></div><?php endif; ?>
        <form method="post" novalidate>
            <?= csrf_field() ?>
            <input class="form-control form-control-lg text-center mb-3" name="code" inputmode="numeric" maxlength="6"
                   placeholder="000000" autocomplete="one-time-code" style="letter-spacing:.4em" required autofocus>
            <button class="btn btn-primary w-100" type="submit">Verify</button>
        </form>
        <p class="small mt-3 mb-0"><a href="logout.php">Use a different account</a></p>
    </div>
</div>
<?php render_footer(); ?>
