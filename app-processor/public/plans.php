<?php
// Pricing page (public) and plan switching (logged in). This is the commercial side of ListingLab.
// Demo mode: switching plans is instant and free. A real launch would put Stripe Checkout here.
require __DIR__ . '/../../shared/bootstrap.php';
$pdo = db();
$user = current_user($pdo);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    if (!$user) {
        flash('warning', 'Log in first to choose a plan.');
        redirect('index.php');
    }
    $plan = (string) ($_POST['plan'] ?? '');
    if (!isset(plan_catalog()[$plan])) {
        flash('danger', 'Unknown plan.');
    } else {
        $pdo->prepare('UPDATE users SET plan = ? WHERE id = ?')->execute([$plan, $user['id']]);
        flash('success', 'You\'re now on the ' . plan_info($plan)['name'] . ' plan (demo: no charge).');
    }
    redirect('plans.php');
}

render_header('Plans', $user, 'wide');
?>
<div class="text-center mb-4">
    <h1 class="h2 fw-bold">Simple pricing for sellers</h1>
    <p class="text-muted mb-0">Every plan includes all four AI services, semantic search and two-factor login.</p>
    <p class="small text-muted">Demo: switching plans here is free and takes effect right away.</p>
</div>

<div class="row g-4 justify-content-center mb-5">
    <?php foreach (plan_catalog() as $key => $plan):
        $current = $user && $user['plan'] === $key; ?>
        <div class="col-md-6 col-lg-4">
            <div class="card h-100 shadow-sm <?= $key === 'pro' ? 'border-primary' : '' ?>">
                <?php if ($key === 'pro'): ?><div class="card-header text-bg-primary text-center small fw-semibold">Most popular</div><?php endif; ?>
                <div class="card-body d-flex flex-column">
                    <h2 class="h4"><?= e($plan['name']) ?></h2>
                    <div class="mb-3"><span class="display-6 fw-bold">$<?= (int) $plan['price'] ?></span><span class="text-muted"> / month</span></div>
                    <ul class="list-unstyled flex-grow-1">
                        <?php foreach ($plan['features'] as $feature): ?>
                            <li class="mb-2">&#10003; <?= e($feature) ?></li>
                        <?php endforeach; ?>
                    </ul>
                    <?php if ($current): ?>
                        <button class="btn btn-outline-secondary w-100" disabled>Your current plan</button>
                    <?php elseif ($user): ?>
                        <form method="post">
                            <?= csrf_field() ?>
                            <input type="hidden" name="plan" value="<?= e($key) ?>">
                            <button class="btn <?= $key === 'pro' ? 'btn-primary' : 'btn-outline-primary' ?> w-100" type="submit">Switch to <?= e($plan['name']) ?></button>
                        </form>
                    <?php else: ?>
                        <a class="btn <?= $key === 'pro' ? 'btn-primary' : 'btn-outline-primary' ?> w-100" href="register.php">Start free</a>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    <?php endforeach; ?>
</div>

<div class="row g-4">
    <div class="col-lg-6">
        <h2 class="h5">Who it's for</h2>
        <p class="text-muted">People who sell on eBay, Etsy, Amazon, Shopify or Facebook Marketplace and spend too long writing
            listings: resellers, small boutiques, makers and anyone clearing out a closet. Writing one good listing takes
            10-15 minutes by hand. ListingLab drafts it in about 10 seconds from whatever you already have.</p>
    </div>
    <div class="col-lg-6">
        <h2 class="h5">How it works</h2>
        <ol class="text-muted">
            <li>Upload a photo, spec-sheet PDF, voice note or short video and pick your marketplace.</li>
            <li>The file goes to private cloud storage and a background AI worker (Gemini on Google Vertex AI) reads it.</li>
            <li>You get a title, description, tags, category, specs and a price range you can edit, copy or export.</li>
        </ol>
    </div>
</div>
<?php render_footer(); ?>
