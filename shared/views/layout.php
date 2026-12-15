<?php
// Shared Bootstrap 5 page layout: every page calls render_header() at the top and render_footer() at the bottom.
declare(strict_types=1);

function send_security_headers(): void
{
    if (headers_sent()) {
        return;
    }
    // Only our own scripts plus the two CDNs (each file is also pinned with an SRI hash below).
    header("Content-Security-Policy: default-src 'self'; script-src 'self' https://cdn.jsdelivr.net https://code.jquery.com; "
        . "style-src 'self' 'unsafe-inline' https://cdn.jsdelivr.net; img-src 'self' data: blob:; media-src 'self'; "
        . "connect-src 'self'; object-src 'none'; base-uri 'self'; form-action 'self'; frame-ancestors 'none'");
    header('X-Content-Type-Options: nosniff');
    header('X-Frame-Options: DENY');
    header('Referrer-Policy: same-origin');
}

/** $width: 'narrow' for forms, 'wide' for full pages. */
function render_header(string $title, ?array $user = null, string $width = 'narrow'): void
{
    send_security_headers();
    $col = $width === 'wide' ? 'col-12' : 'col-12 col-sm-10 col-md-8 col-lg-6 col-xl-5';
    ?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="<?= e(session_status() === PHP_SESSION_ACTIVE ? csrf_token() : '') ?>">
    <title><?= e($title) ?> · ListingLab</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet"
          integrity="sha384-QWTKZyjpPEjISv5WaRU9OFeRpok6YctnYmDr5pNlyT2bRjXh0JMhjY6hW+ALEwIH" crossorigin="anonymous">
    <link href="assets/app.css" rel="stylesheet">
</head>
<body class="bg-body-tertiary">
<nav class="navbar navbar-expand-md navbar-dark ll-nav mb-4">
    <div class="container">
        <a class="navbar-brand fw-bold" href="<?= $user ? 'dashboard.php' : 'index.php' ?>">Listing<span class="ll-accent">Lab</span></a>
        <button class="navbar-toggler" type="button" data-bs-toggle="collapse" data-bs-target="#mainNav"
                aria-controls="mainNav" aria-expanded="false" aria-label="Toggle navigation">
            <span class="navbar-toggler-icon"></span>
        </button>
        <div class="collapse navbar-collapse" id="mainNav">
            <ul class="navbar-nav ms-auto">
            <?php if ($user): ?>
                <li class="nav-item"><a class="nav-link" href="dashboard.php">Dashboard</a></li>
                <li class="nav-item"><a class="nav-link" href="plans.php">Plans</a></li>
                <?php if (can_access_admin($user)): ?>
                    <li class="nav-item"><a class="nav-link" href="admin.php">Admin</a></li>
                <?php endif; ?>
                <li class="nav-item"><a class="nav-link" href="logout.php">Log out</a></li>
            <?php else: ?>
                <li class="nav-item"><a class="nav-link" href="plans.php">Pricing</a></li>
                <li class="nav-item"><a class="nav-link" href="index.php">Log in</a></li>
                <li class="nav-item"><a class="nav-link" href="register.php">Sign up</a></li>
            <?php endif; ?>
            </ul>
        </div>
    </div>
</nav>
<main class="container pb-5">
    <div class="row justify-content-center">
        <div class="<?= $col ?>">
    <?php foreach (take_flashes() as $f): ?>
            <div class="alert alert-<?= e($f['type']) ?> alert-dismissible fade show" role="alert">
                <?= e($f['message']) ?>
                <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
            </div>
    <?php endforeach;
}

function render_footer(): void
{
    ?>
        </div>
    </div>
</main>
<footer class="container small text-muted text-center pb-4">
    ListingLab · CIS 3100 final project · <?= e(env_mode()) ?> mode
</footer>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"
        integrity="sha384-YvpcrYf0tY3lHB60NNkmXc5s9fDVZLESaAA55NDzOxhy9GkcIdslK1eN7N6jIeHz" crossorigin="anonymous"></script>
<script src="https://code.jquery.com/jquery-3.7.1.min.js"
        integrity="sha256-/JqT3SQfawRcv/BIHPThkBvs0OEvtFFmqPF/lYI/Cxo=" crossorigin="anonymous"></script>
<script src="assets/app.js"></script>
</body>
</html>
    <?php
}

/** A password box with a Show/Hide button. */
function password_input(string $name, string $id, string $label, string $autocomplete = 'current-password'): string
{
    return '<label class="form-label" for="' . e($id) . '">' . e($label) . '</label>'
         . '<div class="input-group mb-3">'
         . '<input class="form-control" type="password" name="' . e($name) . '" id="' . e($id) . '" autocomplete="' . e($autocomplete) . '" required>'
         . '<button class="btn btn-outline-secondary" type="button" data-toggle-password="' . e($id) . '">Show</button>'
         . '</div>';
}

/** Show a list of error messages in a red box. */
function render_errors(array $errors): void
{
    if (!$errors) {
        return;
    }
    echo '<div class="alert alert-danger"><ul class="mb-0">';
    foreach ($errors as $err) {
        echo '<li>' . e($err) . '</li>';
    }
    echo '</ul></div>';
}

/** Colored badge for an asset status. */
function status_badge(string $status): string
{
    $style = [
        'PENDING' => 'secondary', 'PROCESSING' => 'primary', 'RETRYING' => 'warning',
        'COMPLETED' => 'success', 'FAILED' => 'danger',
    ][$status] ?? 'secondary';
    return '<span class="badge text-bg-' . $style . '">' . e($status) . '</span>';
}
