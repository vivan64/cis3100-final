<?php
// Shared by register.php (sellers) and adminRegister.php (admin applicants).
declare(strict_types=1);

function registration_page(bool $adminApplicant): void
{
    $pdo = db();
    if (current_user($pdo)) {
        redirect('dashboard.php');
    }

    $errors = [];
    $old = ['first_name' => '', 'last_name' => '', 'email' => ''];

    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        csrf_check();
        // Only these fields are read from the form. A "role" or "plan" field sent by the browser is ignored.
        $in = [
            'first_name'       => (string) ($_POST['first_name'] ?? ''),
            'last_name'        => (string) ($_POST['last_name'] ?? ''),
            'email'            => (string) ($_POST['email'] ?? ''),
            'password'         => (string) ($_POST['password'] ?? ''),
            'confirm_password' => (string) ($_POST['confirm_password'] ?? ''),
        ];
        $old = ['first_name' => $in['first_name'], 'last_name' => $in['last_name'], 'email' => $in['email']];
        $errors = validate_registration($in);

        if (!$errors) {
            try {
                $userId = create_user($pdo, $in, $adminApplicant);
                $code = issue_email_code($pdo, $userId);
                $sent = send_code_email(normalize_email($in['email']), trim($in['first_name']),
                    'Your ListingLab verification code', 'Use this code to verify your email address:', $code);
                flash($sent ? 'success' : 'warning', $sent
                    ? 'Account created. We emailed you a 6-digit code. Enter it below to verify your email.'
                    : 'Account created, but the email didn\'t send. Click "Send a new code" below to try again.');
                if ($adminApplicant) {
                    flash('info', 'Your admin request is pending. An existing admin has to approve it before you can open the admin panel.');
                }
                redirect('verify_email.php?email=' . urlencode(normalize_email($in['email'])));
            } catch (DomainException $ex) {
                $errors[] = $ex->getMessage();
            }
        }
    }

    render_header($adminApplicant ? 'Apply for admin access' : 'Create your seller account');
    ?>
    <div class="card shadow-sm">
        <div class="card-body p-4">
            <h1 class="h3 mb-1"><?= $adminApplicant ? 'Apply for admin access' : 'Create your seller account' ?></h1>
            <p class="text-muted mb-4">
                <?= $adminApplicant
                    ? 'Admins can see every account and the AI pipeline. After you verify your email, an existing admin has to approve you.'
                    : 'Free Starter plan: 25 AI listings a month. We\'ll email you a code to verify your address.' ?>
            </p>
            <?php render_errors($errors); ?>
            <form method="post" novalidate>
                <?= csrf_field() ?>
                <div class="row g-3 mb-3">
                    <div class="col-sm-6">
                        <label class="form-label" for="first_name">First name</label>
                        <input class="form-control" name="first_name" id="first_name" value="<?= e($old['first_name']) ?>" autocomplete="given-name" required>
                    </div>
                    <div class="col-sm-6">
                        <label class="form-label" for="last_name">Last name</label>
                        <input class="form-control" name="last_name" id="last_name" value="<?= e($old['last_name']) ?>" autocomplete="family-name" required>
                    </div>
                </div>
                <label class="form-label" for="email">Email</label>
                <input class="form-control mb-3" type="email" name="email" id="email" value="<?= e($old['email']) ?>" autocomplete="email" required>
                <?= password_input('password', 'password', 'Password', 'new-password') ?>
                <div class="form-text mt-n2 mb-3">At least 8 characters, with a letter and a number.</div>
                <?= password_input('confirm_password', 'confirm_password', 'Confirm password', 'new-password') ?>
                <button class="btn btn-primary w-100" type="submit"><?= $adminApplicant ? 'Submit admin application' : 'Create account' ?></button>
            </form>
            <hr>
            <p class="small mb-0 text-center">Already have an account? <a href="index.php">Log in</a></p>
        </div>
    </div>
    <?php
    render_footer();
}
