<?php
// First login only: show a QR code for the authenticator app. The secret is saved to the
// database only after the user proves their app works, so an unfinished setup can't lock them out.
require __DIR__ . '/../../shared/bootstrap.php';
$pdo = db();

$pendingId = $_SESSION['2fa_pending_user_id'] ?? null;
$user = $pendingId ? find_user_by_id($pdo, (int) $pendingId) : null;
if (!$user) {
    redirect('index.php');
}
if (!empty($user['totp_secret'])) {
    redirect('verify_2fa.php');
}

$_SESSION['totp_setup_secret'] ??= totp_new_secret();
$secret = $_SESSION['totp_setup_secret'];
$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    if (totp_verify($secret, $_POST['code'] ?? '')) {
        $pdo->prepare('UPDATE users SET totp_secret = ? WHERE id = ?')->execute([$secret, $user['id']]);
        complete_login($pdo, $user);
        flash('success', 'Authenticator app connected. You\'re logged in.');
        redirect('dashboard.php');
    }
    $error = 'That code didn\'t match. Make sure your phone\'s time is set automatically, then try the newest code.';
}

render_header('Set up your authenticator app');
?>
<div class="card shadow-sm">
    <div class="card-body p-4 text-center">
        <h1 class="h3 mb-1">Set up your authenticator app</h1>
        <p class="text-muted">Scan this with Google Authenticator or Microsoft Authenticator, then type the 6-digit code it shows.</p>

        <div class="d-flex justify-content-center my-3">
            <div id="qrcode" class="p-3 bg-white border rounded" data-otpauth="<?= e(totp_uri($user['email'], $secret)) ?>"></div>
        </div>
        <p class="small text-muted mb-4">Can't scan? Add it by hand with this key:<br>
            <code class="fs-6"><?= e(chunk_split($secret, 4, ' ')) ?></code></p>

        <?php if ($error): ?><div class="alert alert-danger text-start"><?= e($error) ?></div><?php endif; ?>

        <form method="post" novalidate>
            <?= csrf_field() ?>
            <input class="form-control form-control-lg text-center mb-3" name="code" inputmode="numeric" maxlength="6"
                   placeholder="000000" autocomplete="one-time-code" style="letter-spacing:.4em" required autofocus>
            <button class="btn btn-success w-100" type="submit">Verify and finish setup</button>
        </form>
        <p class="small mt-3 mb-0"><a href="logout.php">Cancel and log out</a></p>
    </div>
</div>
<script src="https://cdn.jsdelivr.net/npm/qrcodejs@1.0.0/qrcode.min.js"
        integrity="sha384-3zSEDfvllQohrq0PHL1fOXJuC/jSOO34H46t6UQfobFOmxE5BpjjaIJY5F2/bMnU" crossorigin="anonymous"></script>
<?php render_footer(); ?>
