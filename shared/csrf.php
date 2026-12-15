<?php
// CSRF protection: every form (and every AJAX POST) carries a secret token that only this site knows,
// so another website can't trick a logged-in user's browser into submitting our forms.
declare(strict_types=1);

function csrf_token(): string
{
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

function csrf_field(): string
{
    return '<input type="hidden" name="csrf_token" value="' . e(csrf_token()) . '">';
}

function csrf_valid(?string $submitted): bool
{
    $expected = $_SESSION['csrf_token'] ?? '';
    return $expected !== '' && is_string($submitted) && hash_equals($expected, $submitted);
}

/** Call at the top of every form POST handler. */
function csrf_check(): void
{
    if (!csrf_valid($_POST['csrf_token'] ?? null)) {
        http_response_code(400);
        exit('Your session expired or the form was changed. Go back, refresh the page and try again.');
    }
}

/** Same check for jQuery requests, which send the token in an X-CSRF-Token header. */
function csrf_check_json(): void
{
    $token = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? ($_POST['csrf_token'] ?? null);
    if (!csrf_valid(is_string($token) ? $token : null)) {
        json_response(400, ['error' => 'Your session expired. Refresh the page and try again.']);
    }
}
