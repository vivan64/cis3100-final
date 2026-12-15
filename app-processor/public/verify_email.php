<?php
// The user types the 6-digit code from their email here. Only then is the account marked as verified.
require __DIR__ . '/../../shared/bootstrap.php';
$pdo = db();

$email = normalize_email($_POST['email'] ?? $_GET['email'] ?? '');
$error = '';
$info = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $action = $_POST['action'] ?? 'verify';

    if ($action === 'resend') {
        $user = find_user_by_email($pdo, $email);
        if ($user && !$user['email_verified']) {
            $code = issue_email_code($pdo, (int) $user['id']);
            send_code_email($email, $user['first_name'], 'Your new ListingLab verification code',
                'Here is your new verification code:', $code);
        }
        // Same message either way, so this page can't be used to find out which emails have accounts.
        $info = 'If that email has an unverified account, we sent a new code. Check your inbox.';
    } else {
        switch (verify_email_code($pdo, $email, $_POST['code'] ?? '')) {
            case 'ok':
                flash('success', 'Email verified. You can log in now.');
                redirect('index.php');
            case 'already':
                flash('info', 'That email is already verified. Please log in.');
                redirect('index.php');
            case 'expired':
                $error = 'That code has expired. Click "Send a new code" to get another one.';
                break;
            case 'locked':
                $error = 'Too many wrong tries. Click "Send a new code" to get a fresh one.';
                break;
            default:
                $error = 'That code isn\'t right. Check the email and try again.';
        }
    }
}

render_header('Verify your email');
?>
<div class="card shadow-sm">
    <div class="card-body p-4">
        <h1 class="h3 mb-1">Verify your email</h1>
        <p class="text-muted">Enter the 6-digit code we emailed you. Codes expire after <?= CODE_LIFETIME_MINUTES ?> minutes.</p>

        <?php if ($error): ?><div class="alert alert-danger"><?= e($error) ?></div><?php endif; ?>
        <?php if ($info): ?><div class="alert alert-info"><?= e($info) ?></div><?php endif; ?>

        <form method="post" novalidate>
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="verify">
            <label class="form-label" for="email">Email</label>
            <input class="form-control mb-3" type="email" name="email" id="email" value="<?= e($email) ?>" required>
            <label class="form-label" for="code">Verification code</label>
            <input class="form-control form-control-lg text-center mb-3" name="code" id="code" inputmode="numeric"
                   maxlength="6" placeholder="000000" autocomplete="one-time-code" style="letter-spacing:.4em" required>
            <button class="btn btn-primary w-100" type="submit">Verify email</button>
        </form>

        <form method="post" class="mt-3">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="resend">
            <input type="hidden" name="email" value="<?= e($email) ?>">
            <button class="btn btn-link w-100" type="submit">Send a new code</button>
        </form>
        <hr>
        <p class="small text-center mb-0"><a href="index.php">Back to log in</a></p>
    </div>
</div>
<?php render_footer(); ?>
