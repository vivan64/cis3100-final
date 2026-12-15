<?php
// The seller's workspace: upload files, watch the AI pipeline work in real time, search, and open results.
// The page itself is static; jQuery (assets/app.js) talks to upload.php, status.php, asset.php and search.php.
require __DIR__ . '/../../shared/bootstrap.php';
$pdo = db();
$user = require_login($pdo);

$plan = plan_info($user['plan']);
$used = monthly_usage($pdo, (int) $user['id']);
$percent = min(100, (int) round($used / max(1, $plan['monthly_assets']) * 100));

render_header('Dashboard', $user, 'wide');
?>
<div id="dashboard" data-max-bytes="<?= max_upload_bytes() ?>">

<div class="d-flex flex-wrap align-items-end justify-content-between gap-3 mb-3">
    <div>
        <h1 class="h3 mb-1">Hi, <?= e($user['first_name']) ?></h1>
        <div class="text-muted small">
            Signed in with your password and authenticator app.
            <?php if ($user['admin_status'] === 'pending'): ?>
                <span class="badge text-bg-warning ms-1">Admin request pending</span>
            <?php elseif (can_access_admin($user)): ?>
                <span class="badge text-bg-success ms-1">Admin</span>
            <?php endif; ?>
        </div>
    </div>
    <div class="ll-usage">
        <div class="d-flex justify-content-between small mb-1">
            <span><strong><?= e($plan['name']) ?></strong> plan</span>
            <span><span id="usageUsed"><?= $used ?></span> / <?= number_format($plan['monthly_assets']) ?> this month</span>
        </div>
        <div class="progress" role="progressbar" aria-label="Monthly usage" style="height: 8px">
            <div class="progress-bar" id="usageBar" style="width: <?= $percent ?>%"></div>
        </div>
        <div class="small text-end mt-1"><a href="plans.php">Change plan</a></div>
    </div>
</div>

<div class="row g-2 mb-4" id="statusCounts">
    <?php foreach (['PENDING' => 'Pending', 'PROCESSING' => 'Processing', 'RETRYING' => 'Retrying', 'COMPLETED' => 'Completed', 'FAILED' => 'Failed'] as $key => $label): ?>
        <div class="col">
            <div class="ll-stat ll-stat-<?= strtolower($key) ?> rounded-3 p-2 text-center">
                <div class="fs-4 fw-semibold" data-count="<?= $key ?>">0</div>
                <div class="small"><?= $label ?></div>
            </div>
        </div>
    <?php endforeach; ?>
</div>

<div class="row g-4">
    <div class="col-lg-4">
        <div class="card shadow-sm mb-4">
            <div class="card-body">
                <h2 class="h5 mb-3">New listing</h2>
                <form id="uploadForm" novalidate>
                    <label for="fileInput" class="ll-drop rounded-3 p-4 text-center w-100 mb-3" id="dropZone">
                        <span class="d-block fw-semibold">Drop a file here or click to choose</span>
                        <span class="d-block small text-muted" id="fileName">Photo, PDF spec sheet, voice note or short video</span>
                    </label>
                    <input class="d-none" type="file" id="fileInput" name="file" accept="<?= e(accepted_mime_list()) ?>">

                    <label class="form-label small" for="marketplace">Where will you sell it?</label>
                    <select class="form-select mb-3" id="marketplace" name="marketplace">
                        <?php foreach (marketplaces() as $key => $m): ?>
                            <option value="<?= e($key) ?>"><?= e($m['label']) ?></option>
                        <?php endforeach; ?>
                    </select>

                    <div class="progress mb-3 d-none" id="uploadProgress" style="height: 6px">
                        <div class="progress-bar progress-bar-striped progress-bar-animated" style="width: 0%"></div>
                    </div>
                    <div id="uploadAlert"></div>
                    <button class="btn btn-primary w-100" type="submit" id="uploadButton">Upload and generate listing</button>
                </form>
                <p class="small text-muted mt-3 mb-0">
                    Max <?= (int) (max_upload_bytes() / 1048576) ?> MB. The upload returns right away; the AI worker
                    picks the file up in the background and this page updates by itself.
                </p>
            </div>
        </div>

        <div class="card shadow-sm">
            <div class="card-body small">
                <h2 class="h6">Services</h2>
                <ul class="list-unstyled mb-0">
                    <?php foreach (asset_services() as $service): ?>
                        <li class="mb-2"><strong><?= e($service['label']) ?></strong><br><span class="text-muted"><?= e($service['blurb']) ?></span></li>
                    <?php endforeach; ?>
                </ul>
                <?php if (!is_cloud()): ?>
                    <hr>
                    <p class="mb-0 text-muted"><strong>Local demo tips:</strong> a file name containing <code>ratelimit</code> fakes two
                        429 errors before succeeding, and <code>corrupt</code> fakes a permanent failure.</p>
                <?php endif; ?>
            </div>
        </div>
    </div>

    <div class="col-lg-8">
        <div class="card shadow-sm mb-4">
            <div class="card-body">
                <form id="searchForm" class="d-flex gap-2" role="search">
                    <input class="form-control" type="search" id="searchInput" maxlength="200"
                           placeholder="Search your listings by meaning, e.g. &quot;red running shoes&quot;" aria-label="Search">
                    <button class="btn btn-outline-primary" type="submit">Search</button>
                </form>
                <div id="searchResults" class="mt-3 d-none"></div>
            </div>
        </div>

        <div class="card shadow-sm">
            <div class="card-header bg-white d-flex flex-wrap justify-content-between align-items-center gap-2">
                <span class="fw-semibold">Your assets</span>
                <span class="d-flex gap-2 align-items-center">
                    <span class="small text-muted" id="liveIndicator">Live</span>
                    <?php if ($plan['csv_export']): ?>
                        <a class="btn btn-sm btn-outline-secondary" href="export.php">Export CSV</a>
                    <?php else: ?>
                        <a class="btn btn-sm btn-outline-secondary" href="plans.php" title="Seller Pro and Business plans">Export CSV (Pro)</a>
                    <?php endif; ?>
                </span>
            </div>
            <div class="table-responsive">
                <table class="table table-hover align-middle mb-0" id="assetsTable">
                    <thead class="table-light small">
                        <tr><th></th><th>File</th><th>Service</th><th>Status</th><th>Listing</th></tr>
                    </thead>
                    <tbody id="assetRows">
                        <tr><td colspan="5" class="text-center text-muted py-4">Loading…</td></tr>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</div>
</div>

<div class="modal fade" id="assetModal" tabindex="-1" aria-labelledby="assetModalTitle" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-scrollable">
        <div class="modal-content">
            <div class="modal-header">
                <h2 class="modal-title fs-5" id="assetModalTitle">Asset</h2>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body" id="assetModalBody"></div>
            <div class="modal-footer justify-content-between">
                <button type="button" class="btn btn-outline-danger btn-sm" id="deleteAsset">Delete</button>
                <span class="d-flex gap-2">
                    <button type="button" class="btn btn-outline-primary btn-sm" id="findSimilar">Find similar</button>
                    <button type="button" class="btn btn-primary btn-sm" id="copyListing">Copy listing text</button>
                </span>
            </div>
        </div>
    </div>
</div>
<?php render_footer(); ?>
