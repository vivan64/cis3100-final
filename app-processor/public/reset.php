<?php
// Forgot password: step 1 emails a 6-digit code, step 2 checks it and sets the new password.
// (The Lab 3 version let anyone change anyone's password with just an email address.)
require __DIR__ . '/../../shared/bootstrap.php';
$pdo = db();

$email = normalize_email($_POST['email'] ?? $_GET['email'] ?? '');
$step = 1;
$error = '';
$info = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    if (($_POST['action'] ?? '') === 'request') {
        $code = issue_reset_code($pdo, $email);
        if ($code !== null) {
            $user = find_user_by_email($pdo, $email);
            send_code_email($email, $user['first_name'], 'Your ListingLab password reset code',
                'Use this code to choose a new password:', $code);
        }
        // Same message either way, so this page can't be used to find out which emails have accounts.
        $info = 'If that email has an account, we sent a 6-digit reset code. It expires in ' . CODE_LIFETIME_MINUTES . ' minutes.';
        $step = 2;
    } else {
        $step = 2;
        $newPassword = (string) ($_POST['new_password'] ?? '');
        if ($newPassword !== (string) ($_POST['confirm_password'] ?? '')) {
            $error = 'The two passwords don\'t match.';
        } else {
            switch (reset_password_with_code($pdo, $email, $_POST['code'] ?? '', $newPassword)) {
                case 'ok':
                    flash('success', 'Password changed. Log in with your new password.');
                    redirect('index.php');
                case 'weak':
                    $error = 'Password must be at least 8 characters and include a letter and a number.';
                    break;
                case 'expired':
                    $error = 'That code has expired. Request a new one.';
                    $step = 1;
                    break;
                case 'locked':
                    $error = 'Too many wrong tries. Request a new code.';
                    $step = 1;
                    break;
                default:
                    $error = 'That code isn\'t right. Check the email and try again.';
            }
        }
    }
}

render_header('Reset your password');
?>
<div class="card shadow-sm">
    <div class="card-body p-4">
        <h1 class="h3 mb-3">Reset your password</h1>
        <?php if ($error): ?><div class="alert alert-danger"><?= e($error) ?></div><?php endif; ?>
        <?php if ($info): ?><div class="alert alert-info"><?= e($info) ?></div><?php endif; ?>

        <?php if ($step === 1): ?>
            <p class="text-muted">Enter your email and we'll send you a code.</p>
            <form method="post" novalidate>
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="request">
                <label class="form-label" for="email">Email</label>
                <input class="form-control mb-3" type="email" name="email" id="email" value="<?= e($email) ?>" required autofocus>
                <button class="btn btn-primary w-100" type="submit">Email me a code</button>
            </form>
        <?php else: ?>
            <form method="post" novalidate>
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="reset">
                <label class="form-label" for="email">Email</label>
                <input class="form-control mb-3" type="email" name="email" id="email" value="<?= e($email) ?>" required>
                <label class="form-label" for="code">6-digit code</label>
                <input class="form-control text-center mb-3" name="code" id="code" inputmode="numeric" maxlength="6"
                       placeholder="000000" autocomplete="one-time-code" style="letter-spacing:.4em" required>
                <?= password_input('new_password', 'new_password', 'New password', 'new-password') ?>
                <?= password_input('confirm_password', 'confirm_password', 'Confirm new password', 'new-password') ?>
                <button class="btn btn-primary w-100" type="submit">Change password</button>
            </form>
        <?php endif; ?>
        <hr>
        <p class="small text-center mb-0"><a href="index.php">Back to log in</a></p>
    </div>
</div>
<?php render_footer(); ?>
