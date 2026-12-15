<?php
// Admin panel. Only approved admins get past require_admin(); everyone else sees a 403 page.
// Admins approve/reject/revoke admin applications (RBAC from Lab 4), change customer plans,
// and watch the AI pipeline across every account.
require __DIR__ . '/../../shared/bootstrap.php';
$pdo = db();
$admin = require_admin($pdo);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $action = (string) ($_POST['action'] ?? '');
    $targetId = (int) ($_POST['user_id'] ?? 0);
    try {
        if ($action === 'set_plan') {
            $plan = (string) ($_POST['plan'] ?? '');
            if (!isset(plan_catalog()[$plan]) || !find_user_by_id($pdo, $targetId)) {
                throw new DomainException('Unknown user or plan.');
            }
            $pdo->prepare('UPDATE users SET plan = ? WHERE id = ?')->execute([$plan, $targetId]);
            flash('success', 'Plan updated.');
        } else {
            change_admin_status($pdo, (int) $admin['id'], $targetId, $action);
            $done = ['approve' => 'approved', 'reject' => 'rejected', 'revoke' => 'revoked'][$action] ?? 'updated';
            flash('success', "Admin access {$done}.");
        }
    } catch (DomainException $ex) {
        flash('danger', $ex->getMessage());
    }
    redirect('admin.php');   // reload with GET so refreshing the page doesn't repeat the action
}

// No passwords, codes or authenticator secrets are ever selected for display.
$users = $pdo->query(
    "SELECT u.id, u.first_name, u.last_name, u.email, u.role, u.admin_status, u.plan, u.email_verified,
            (u.totp_secret IS NOT NULL) AS has_totp, u.is_online, u.created_at, u.last_login_at, u.last_logout_at,
            COUNT(a.id) FILTER (WHERE a.storage_uri IS NOT NULL AND a.created_at >= date_trunc('month', NOW())) AS used_this_month,
            COUNT(a.id) AS total_assets
     FROM users u LEFT JOIN assets a ON a.user_id = u.id
     GROUP BY u.id ORDER BY u.created_at DESC"
)->fetchAll();

$pending = array_filter($users, fn($u) => $u['role'] === 'admin' && $u['admin_status'] === 'pending');
$pipeline = asset_status_counts($pdo, null);
$failures = $pdo->query(
    "SELECT a.filename, a.error, a.attempts, a.updated_at, u.email
     FROM assets a JOIN users u ON u.id = a.user_id
     WHERE a.status IN ('FAILED', 'RETRYING') ORDER BY a.updated_at DESC LIMIT 10"
)->fetchAll();
$byService = $pdo->query("SELECT service, COUNT(*) AS n FROM assets GROUP BY service ORDER BY n DESC")->fetchAll();
$mrr = array_sum(array_map(fn($u) => plan_info($u['plan'])['price'], $users));

$stats = [
    'Accounts'       => count($users),
    'Online now'     => count(array_filter($users, fn($u) => $u['is_online'])),
    'Paid plans'     => count(array_filter($users, fn($u) => $u['plan'] !== 'free')),
    'Demo MRR'       => '$' . number_format($mrr),
];

function action_button(int $id, string $action, string $label, string $style): string
{
    return '<form method="post" class="d-inline">' . csrf_field()
         . '<input type="hidden" name="user_id" value="' . $id . '">'
         . '<input type="hidden" name="action" value="' . e($action) . '">'
         . '<button class="btn btn-sm btn-' . e($style) . '" type="submit">' . e($label) . '</button></form>';
}

function plan_select(int $id, string $current): string
{
    $options = '';
    foreach (plan_catalog() as $key => $plan) {
        $options .= '<option value="' . e($key) . '"' . ($key === $current ? ' selected' : '') . '>' . e($plan['name']) . '</option>';
    }
    return '<form method="post" class="d-flex gap-1">' . csrf_field()
         . '<input type="hidden" name="user_id" value="' . $id . '"><input type="hidden" name="action" value="set_plan">'
         . '<select class="form-select form-select-sm ll-plan-select" name="plan" aria-label="Plan">' . $options . '</select>'
         . '<button class="btn btn-sm btn-outline-primary" type="submit">Save</button></form>';
}

render_header('Admin panel', $admin, 'wide');
?>
<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
    <h1 class="h3 mb-0">Admin panel</h1>
    <a class="btn btn-outline-secondary btn-sm" href="admin.php">Refresh</a>
</div>

<div class="row g-3 mb-4">
    <?php foreach ($stats as $label => $value): ?>
        <div class="col-6 col-md-3">
            <div class="card text-center shadow-sm"><div class="card-body">
                <div class="fs-3 fw-semibold"><?= e((string) $value) ?></div><div class="text-muted small"><?= e($label) ?></div>
            </div></div>
        </div>
    <?php endforeach; ?>
</div>

<div class="row g-4 mb-4">
    <div class="col-lg-5">
        <div class="card shadow-sm h-100">
            <div class="card-header fw-semibold">AI pipeline (all accounts)</div>
            <div class="card-body">
                <div class="d-flex flex-wrap gap-2 mb-3">
                    <?php foreach ($pipeline as $status => $n): ?>
                        <span><?= status_badge($status) ?> <?= (int) $n ?></span>
                    <?php endforeach; ?>
                </div>
                <div class="small text-muted mb-1">Assets by service</div>
                <ul class="small mb-0">
                    <?php foreach ($byService as $row): ?>
                        <li><?= e(asset_services()[$row['service']]['label'] ?? 'Rejected (unsupported type)') ?>: <?= (int) $row['n'] ?></li>
                    <?php endforeach; ?>
                    <?php if (!$byService): ?><li>No uploads yet.</li><?php endif; ?>
                </ul>
            </div>
        </div>
    </div>
    <div class="col-lg-7">
        <div class="card shadow-sm h-100">
            <div class="card-header fw-semibold">Recent failures and retries</div>
            <div class="table-responsive">
                <table class="table table-sm small mb-0">
                    <thead class="table-light"><tr><th>File</th><th>User</th><th>Tries</th><th>Reason</th></tr></thead>
                    <tbody>
                    <?php foreach ($failures as $f): ?>
                        <tr><td class="text-break"><?= e($f['filename']) ?></td><td class="text-break"><?= e($f['email']) ?></td>
                            <td><?= (int) $f['attempts'] ?></td><td><?= e($f['error']) ?></td></tr>
                    <?php endforeach; ?>
                    <?php if (!$failures): ?><tr><td colspan="4" class="text-muted">Nothing has failed.</td></tr><?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</div>

<div class="card shadow-sm mb-4">
    <div class="card-header fw-semibold">Admin applications waiting for approval (<?= count($pending) ?>)</div>
    <div class="card-body">
    <?php if (!$pending): ?>
        <p class="text-muted mb-0">No pending applications.</p>
    <?php else: ?>
        <div class="table-responsive"><table class="table align-middle mb-0">
            <thead><tr><th>Name</th><th>Email</th><th>Email verified</th><th>Applied</th><th></th></tr></thead>
            <tbody>
            <?php foreach ($pending as $u): ?>
                <tr>
                    <td><?= e($u['first_name'] . ' ' . $u['last_name']) ?></td>
                    <td class="text-break"><?= e($u['email']) ?></td>
                    <td><?= $u['email_verified'] ? 'Yes' : 'Not yet' ?></td>
                    <td><?= e(short_time($u['created_at'])) ?></td>
                    <td class="text-end text-nowrap">
                        <?= action_button((int) $u['id'], 'approve', 'Approve', 'success') ?>
                        <?= action_button((int) $u['id'], 'reject', 'Reject', 'outline-danger') ?>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table></div>
    <?php endif; ?>
    </div>
</div>

<div class="card shadow-sm">
    <div class="card-header fw-semibold">All accounts</div>
    <div class="table-responsive">
        <table class="table table-hover align-middle mb-0 small">
            <thead class="table-light">
                <tr><th>#</th><th>Name</th><th>Email</th><th>Role</th><th>Verified</th><th>2FA</th><th>Session</th>
                    <th>Plan</th><th>Usage</th><th>Last login</th><th></th></tr>
            </thead>
            <tbody>
            <?php foreach ($users as $u):
                $roleBadge = $u['role'] === 'admin'
                    ? ['approved' => 'text-bg-success', 'pending' => 'text-bg-warning', 'revoked' => 'text-bg-secondary'][$u['admin_status']] ?? 'text-bg-secondary'
                    : 'text-bg-primary';
                $roleText = $u['role'] === 'admin' ? 'admin (' . $u['admin_status'] . ')' : 'user';
            ?>
                <tr>
                    <td><?= (int) $u['id'] ?></td>
                    <td><?= e($u['first_name'] . ' ' . $u['last_name']) ?></td>
                    <td class="text-break"><?= e($u['email']) ?></td>
                    <td><span class="badge <?= $roleBadge ?>"><?= e($roleText) ?></span></td>
                    <td><?= $u['email_verified'] ? '&#10003;' : '-' ?></td>
                    <td><?= $u['has_totp'] ? 'On' : 'Not set up' ?></td>
                    <td><?= $u['is_online'] ? '<span class="badge text-bg-success">Online</span>' : '<span class="badge text-bg-light border">Offline</span>' ?></td>
                    <td><?= plan_select((int) $u['id'], $u['plan']) ?></td>
                    <td class="text-nowrap"><?= (int) $u['used_this_month'] ?> / <?= number_format(plan_info($u['plan'])['monthly_assets']) ?></td>
                    <td class="text-nowrap"><?= e(short_time($u['last_login_at']) ?: 'Never') ?></td>
                    <td class="text-end text-nowrap">
                        <?php if ($u['role'] === 'admin' && $u['admin_status'] === 'approved' && (int) $u['id'] !== (int) $admin['id']): ?>
                            <?= action_button((int) $u['id'], 'revoke', 'Revoke admin', 'outline-danger') ?>
                        <?php elseif ($u['role'] === 'admin' && $u['admin_status'] === 'revoked'): ?>
                            <?= action_button((int) $u['id'], 'approve', 'Restore admin', 'outline-success') ?>
                        <?php endif; ?>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>
<?php render_footer(); ?>
