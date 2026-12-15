<?php
// Account logic carried over from Labs 3-4: registration, email codes, password reset,
// admin roles (RBAC), the authenticator app (TOTP) and login state. Ported from MySQL to PostgreSQL.
declare(strict_types=1);

const CODE_LIFETIME_MINUTES = 15;   // email verification and reset codes expire after this
const MAX_CODE_ATTEMPTS     = 5;    // wrong guesses allowed before a code is locked
const TOTP_ISSUER           = 'ListingLab';

/* ---------- Validation ---------- */

function normalize_email(string $email): string
{
    return strtolower(trim($email));
}

function password_is_strong(string $password): bool
{
    return strlen($password) >= 8
        && preg_match('/[A-Za-z]/', $password) === 1
        && preg_match('/[0-9]/', $password) === 1;
}

/** Check a registration form. Returns a list of error messages (empty list = OK). */
function validate_registration(array $in): array
{
    $errors = [];
    if (trim($in['first_name'] ?? '') === '' || trim($in['last_name'] ?? '') === '') {
        $errors[] = 'Enter your first and last name.';
    }
    if (!filter_var(normalize_email($in['email'] ?? ''), FILTER_VALIDATE_EMAIL)) {
        $errors[] = 'Enter a valid email address.';
    }
    $password = (string) ($in['password'] ?? '');
    if (!password_is_strong($password)) {
        $errors[] = 'Password must be at least 8 characters and include a letter and a number.';
    }
    if ($password !== (string) ($in['confirm_password'] ?? '')) {
        $errors[] = 'The two passwords don\'t match.';
    }
    return $errors;
}

/* ---------- Looking up users ---------- */

/** Also returns email_code_live / reset_code_live (true = not expired yet), worked out by the database clock. */
function find_user_by_email(PDO $pdo, string $email): ?array
{
    $stmt = $pdo->prepare(
        'SELECT *, COALESCE(email_code_expires > NOW(), FALSE) AS email_code_live,
                   COALESCE(reset_code_expires > NOW(), FALSE) AS reset_code_live
         FROM users WHERE email = ?'
    );
    $stmt->execute([normalize_email($email)]);
    return $stmt->fetch() ?: null;
}

function find_user_by_id(PDO $pdo, int $id): ?array
{
    $stmt = $pdo->prepare('SELECT * FROM users WHERE id = ?');
    $stmt->execute([$id]);
    return $stmt->fetch() ?: null;
}

/* ---------- Registration ---------- */

/**
 * Create an account. Only the name, email and password are read from $in.
 * The role and plan are decided here, never by the form (mass-assignment protection).
 */
function create_user(PDO $pdo, array $in, bool $adminApplicant = false): int
{
    $email = normalize_email($in['email'] ?? '');
    if (find_user_by_email($pdo, $email)) {
        throw new DomainException('That email is already registered.');
    }
    $stmt = $pdo->prepare(
        'INSERT INTO users (first_name, last_name, email, password_hash, role, admin_status)
         VALUES (?, ?, ?, ?, ?, ?) RETURNING id'
    );
    $stmt->execute([
        trim($in['first_name']),
        trim($in['last_name']),
        $email,
        password_hash((string) $in['password'], PASSWORD_DEFAULT),
        $adminApplicant ? 'admin' : 'user',
        $adminApplicant ? 'pending' : 'none',
    ]);
    return (int) $stmt->fetchColumn();
}

/* ---------- 6-digit email codes ---------- */

function generate_code(): string
{
    return str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
}

/** Make a new email verification code, store only its hash, and return the plain code to email. */
function issue_email_code(PDO $pdo, int $userId): string
{
    $code = generate_code();
    $pdo->prepare(
        "UPDATE users SET email_code_hash = ?, email_code_expires = NOW() + INTERVAL '" . CODE_LIFETIME_MINUTES . " minutes',
                email_code_attempts = 0 WHERE id = ?"
    )->execute([password_hash($code, PASSWORD_DEFAULT), $userId]);
    return $code;
}

/** Returns one of: ok, already, invalid, expired, locked. */
function verify_email_code(PDO $pdo, string $email, string $code): string
{
    $user = find_user_by_email($pdo, $email);
    if (!$user) {
        return 'invalid';
    }
    if ($user['email_verified']) {
        return 'already';
    }
    if (empty($user['email_code_hash']) || !$user['email_code_live']) {
        return 'expired';
    }
    if ((int) $user['email_code_attempts'] >= MAX_CODE_ATTEMPTS) {
        return 'locked';
    }
    if (!password_verify(trim($code), $user['email_code_hash'])) {
        $pdo->prepare('UPDATE users SET email_code_attempts = email_code_attempts + 1 WHERE id = ?')->execute([$user['id']]);
        return ((int) $user['email_code_attempts'] + 1 >= MAX_CODE_ATTEMPTS) ? 'locked' : 'invalid';
    }
    $pdo->prepare('UPDATE users SET email_verified = TRUE, email_code_hash = NULL, email_code_expires = NULL,
                   email_code_attempts = 0 WHERE id = ?')->execute([$user['id']]);
    return 'ok';
}

/* ---------- Password reset ---------- */

/** Returns the plain reset code to email, or null if no account uses that email. */
function issue_reset_code(PDO $pdo, string $email): ?string
{
    $user = find_user_by_email($pdo, $email);
    if (!$user) {
        return null;
    }
    $code = generate_code();
    $pdo->prepare(
        "UPDATE users SET reset_code_hash = ?, reset_code_expires = NOW() + INTERVAL '" . CODE_LIFETIME_MINUTES . " minutes',
                reset_code_attempts = 0 WHERE id = ?"
    )->execute([password_hash($code, PASSWORD_DEFAULT), $user['id']]);
    return $code;
}

/** Returns one of: ok, weak, invalid, expired, locked. */
function reset_password_with_code(PDO $pdo, string $email, string $code, string $newPassword): string
{
    if (!password_is_strong($newPassword)) {
        return 'weak';
    }
    $user = find_user_by_email($pdo, $email);
    if (!$user) {
        return 'invalid';
    }
    if (empty($user['reset_code_hash']) || !$user['reset_code_live']) {
        return 'expired';
    }
    if ((int) $user['reset_code_attempts'] >= MAX_CODE_ATTEMPTS) {
        return 'locked';
    }
    if (!password_verify(trim($code), $user['reset_code_hash'])) {
        $pdo->prepare('UPDATE users SET reset_code_attempts = reset_code_attempts + 1 WHERE id = ?')->execute([$user['id']]);
        return ((int) $user['reset_code_attempts'] + 1 >= MAX_CODE_ATTEMPTS) ? 'locked' : 'invalid';
    }
    $pdo->prepare('UPDATE users SET password_hash = ?, reset_code_hash = NULL, reset_code_expires = NULL,
                   reset_code_attempts = 0 WHERE id = ?')
        ->execute([password_hash($newPassword, PASSWORD_DEFAULT), $user['id']]);
    return 'ok';
}

/* ---------- Admin roles (RBAC) ---------- */

/** Only approved admins may open admin.php. Pending and revoked admins are treated as normal users. */
function can_access_admin(?array $user): bool
{
    return $user !== null
        && ($user['role'] ?? '') === 'admin'
        && ($user['admin_status'] ?? '') === 'approved';
}

function count_approved_admins(PDO $pdo): int
{
    return (int) $pdo->query("SELECT COUNT(*) FROM users WHERE role = 'admin' AND admin_status = 'approved'")->fetchColumn();
}

/**
 * Approve, reject or revoke an admin. $actorId must be an approved admin.
 * Throws DomainException with a readable message when the change isn't allowed.
 */
function change_admin_status(PDO $pdo, int $actorId, int $targetId, string $action): void
{
    if (!can_access_admin(find_user_by_id($pdo, $actorId))) {
        throw new DomainException('Only an approved admin can change admin access.');
    }
    $target = find_user_by_id($pdo, $targetId);
    if (!$target || $target['role'] !== 'admin') {
        throw new DomainException('That account has not applied to be an admin.');
    }

    switch ($action) {
        case 'approve':
            if (!in_array($target['admin_status'], ['pending', 'revoked'], true)) {
                throw new DomainException('Only pending or revoked admins can be approved.');
            }
            [$newRole, $newStatus] = ['admin', 'approved'];
            break;
        case 'reject':
            if ($target['admin_status'] !== 'pending') {
                throw new DomainException('Only pending applications can be rejected.');
            }
            [$newRole, $newStatus] = ['user', 'none'];   // they keep a normal account
            break;
        case 'revoke':
            if ($target['admin_status'] !== 'approved') {
                throw new DomainException('Only approved admins can be revoked.');
            }
            if ($targetId === $actorId) {
                throw new DomainException('You can\'t revoke your own admin access.');
            }
            if (count_approved_admins($pdo) <= 1) {
                throw new DomainException('You can\'t revoke the last admin.');
            }
            [$newRole, $newStatus] = ['admin', 'revoked'];
            break;
        default:
            throw new DomainException('Unknown action.');
    }
    $pdo->prepare('UPDATE users SET role = ?, admin_status = ? WHERE id = ?')->execute([$newRole, $newStatus, $targetId]);
}

/* ---------- TOTP (authenticator app) ---------- */

function totp_new_secret(): string
{
    return (new PHPGangsta_GoogleAuthenticator())->createSecret();
}

/** Accepts the code for the current 30 seconds and one step before/after (clock drift). */
function totp_verify(string $secret, string $code, ?int $timeSlice = null): bool
{
    return (new PHPGangsta_GoogleAuthenticator())->verifyCode($secret, trim($code), 1, $timeSlice);
}

function totp_uri(string $email, string $secret, string $issuer = TOTP_ISSUER): string
{
    return 'otpauth://totp/' . rawurlencode($issuer . ':' . $email)
        . '?secret=' . $secret . '&issuer=' . rawurlencode($issuer);
}

/* ---------- Login state ---------- */

/** Called once the password AND the authenticator code are both correct. */
function complete_login(PDO $pdo, array $user): void
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_regenerate_id(true);   // new session ID after login stops session fixation attacks
    }
    unset($_SESSION['2fa_pending_user_id'], $_SESSION['totp_setup_secret']);
    $_SESSION['user_id'] = (int) $user['id'];
    $pdo->prepare('UPDATE users SET last_login_at = NOW(), is_online = TRUE WHERE id = ?')->execute([$user['id']]);
}

function current_user(PDO $pdo): ?array
{
    $id = $_SESSION['user_id'] ?? null;
    return $id ? find_user_by_id($pdo, (int) $id) : null;
}

/** Page guard: send visitors who aren't fully logged in (password + 2FA) to the login page. */
function require_login(PDO $pdo): array
{
    $user = current_user($pdo);
    if (!$user) {
        flash('warning', 'Please log in first.');
        redirect('index.php');
    }
    return $user;
}

/** Same guard for the AJAX endpoints: answers 401 JSON instead of redirecting. */
function require_login_json(PDO $pdo): array
{
    $user = current_user($pdo);
    if (!$user) {
        json_response(401, ['error' => 'Your session ended. Please log in again.']);
    }
    return $user;
}

/** Page guard for admin.php. Checks the database on every request, so a revoke works instantly. */
function require_admin(PDO $pdo): array
{
    $user = require_login($pdo);
    if (!can_access_admin($user)) {
        http_response_code(403);
        render_header('Access denied', $user);
        echo '<div class="alert alert-danger"><h4 class="alert-heading">403: Admins only</h4>'
           . '<p class="mb-0">Your account doesn\'t have admin access. If you applied to be an admin, an existing admin has to approve you first.</p></div>'
           . '<a class="btn btn-primary" href="dashboard.php">Back to dashboard</a>';
        render_footer();
        exit;
    }
    return $user;
}
