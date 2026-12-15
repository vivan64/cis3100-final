<?php
// Front page: what ListingLab does + the login form (step 1 of 2; the authenticator code is step 2).
require __DIR__ . '/../../shared/bootstrap.php';
$pdo = db();

if (current_user($pdo)) {
    redirect('dashboard.php');
}

// Used when the email isn't found, so a wrong email takes as long to check as a wrong password.
const DUMMY_HASH = '$2y$10$9ldQ.aXToUX0slcTNbI7/eaHHxYgwVTEV9UDQwQQLHncSJJ2tSuKO';

$error = '';
$unverifiedEmail = null;
$email = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $email = normalize_email($_POST['email'] ?? '');
    $user  = find_user_by_email($pdo, $email);

    // The password goes straight from the form into password_verify() and is never stored or logged.
    $passwordOk = password_verify((string) ($_POST['password'] ?? ''), $user['password_hash'] ?? DUMMY_HASH);

    if (!$user || !$passwordOk) {
        $error = 'Invalid email or password. Please try again.';
    } elseif (!$user['email_verified']) {
        $unverifiedEmail = $email;
    } else {
        session_regenerate_id(true);
        $_SESSION['2fa_pending_user_id'] = (int) $user['id'];
        redirect(empty($user['totp_secret']) ? 'setup_2fa.php' : 'verify_2fa.php');
    }
}

render_header('Log in', null, 'wide');
?>
<div class="row g-4 align-items-center py-lg-4">
    <div class="col-lg-7">
        <span class="badge rounded-pill text-bg-light border mb-3">AI listings for small online sellers</span>
        <h1 class="display-5 fw-bold mb-3">Snap it, upload it, <span class="ll-accent-text">list it.</span></h1>
        <p class="lead text-muted mb-4">
            ListingLab turns a product photo, a spec-sheet PDF, a voice note or a short video into a ready-to-post
            listing: title, description, tags, category and a price range, written for the marketplace you sell on.
        </p>
        <div class="row g-3">
            <?php foreach (asset_services() as $service): ?>
                <div class="col-sm-6">
                    <div class="ll-service h-100 p-3 rounded-3 bg-white border">
                        <div class="fw-semibold"><?= e($service['label']) ?></div>
                        <div class="small text-muted"><?= e($service['blurb']) ?></div>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>
        <p class="small text-muted mt-3 mb-0">Plans start free. <a href="plans.php">See pricing</a>.</p>
    </div>

    <div class="col-lg-5">
        <div class="card shadow-sm">
            <div class="card-body p-4">
                <h2 class="h4 mb-3">Log in</h2>

                <?php if ($error): ?>
                    <div class="alert alert-danger"><?= e($error) ?></div>
                <?php endif; ?>

                <?php if ($unverifiedEmail): ?>
                    <div class="alert alert-warning">
                        Your email isn't verified yet. Enter the 6-digit code we emailed you.
                        <a class="alert-link" href="verify_email.php?email=<?= urlencode($unverifiedEmail) ?>">Verify my email</a>
                    </div>
                <?php endif; ?>

                <form method="post" novalidate>
                    <?= csrf_field() ?>
                    <label class="form-label" for="email">Email</label>
                    <input class="form-control mb-3" type="email" name="email" id="email" value="<?= e($email) ?>" autocomplete="username" required autofocus>
                    <?= password_input('password', 'password', 'Password') ?>
                    <button class="btn btn-primary w-100" type="submit">Log in</button>
                </form>

                <hr>
                <div class="d-flex flex-wrap justify-content-between gap-2 small">
                    <a href="register.php">Create a free account</a>
                    <a href="reset.php">Forgot password?</a>
                </div>
                <div class="text-center small mt-3">
                    <a class="text-muted" href="adminRegister.php">Apply for admin access</a>
                </div>
            </div>
        </div>
    </div>
</div>
<?php render_footer(); ?>
