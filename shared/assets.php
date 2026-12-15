<?php
// Everything about assets (uploaded files): saving them, the status state machine the worker drives,
// and search. State machine:
//
//   PENDING -> PROCESSING -> COMPLETED
//                  |    \-> FAILED     (unreadable file, blocked content, or too many tries)
//                  \-> RETRYING -> PROCESSING ...   (rate limit / temporary error, with backoff)
declare(strict_types=1);

const MAX_PROCESSING_ATTEMPTS  = 5;
const STALE_PROCESSING_MINUTES = 10;   // a PROCESSING job older than this is assumed crashed and can be re-claimed

/** Columns sent to the browser. Embeddings are left out (they're 2,000+ numbers). */
const ASSET_COLUMNS = "id, user_id, filename, mime_type, size_bytes, storage_uri, service, marketplace, status, attempts,
    error, title, category, array_to_json(tags) AS tags, summary, price_low, price_high, extracted_metadata, ai_model,
    created_at, updated_at, completed_at, next_attempt_at,
    (text_embedding IS NOT NULL) AS has_text_embedding, (multimodal_embedding IS NOT NULL) AS has_image_embedding";

/** Turn a database row into clean PHP types. */
function hydrate_asset(array $row): array
{
    $row['tags'] = json_decode((string) ($row['tags'] ?? '[]'), true) ?: [];
    $row['extracted_metadata'] = isset($row['extracted_metadata']) ? json_decode((string) $row['extracted_metadata'], true) : null;
    $row['size_bytes'] = (int) $row['size_bytes'];
    $row['attempts'] = (int) $row['attempts'];
    $row['user_id'] = (int) $row['user_id'];
    $row['price_low'] = $row['price_low'] !== null ? (float) $row['price_low'] : null;
    $row['price_high'] = $row['price_high'] !== null ? (float) $row['price_high'] : null;
    if (isset($row['score'])) {
        $row['score'] = round((float) $row['score'], 4);
    }
    return $row;
}

/* ---------- Creating ---------- */

/**
 * Saves a PENDING row BEFORE the file is stored, so the cloud worker can always find it when the
 * storage event arrives. next_attempt_at starts in the future so the LOCAL poller waits until
 * mark_asset_uploaded() says the file is really there.
 */
function create_asset(PDO $pdo, string $id, int $userId, string $filename, string $mime, int $size,
                      string $service, string $marketplace, string $storageUri): array
{
    $stmt = $pdo->prepare(
        "INSERT INTO assets (id, user_id, filename, mime_type, size_bytes, service, marketplace, storage_uri, next_attempt_at)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, NOW() + INTERVAL '10 minutes') RETURNING " . ASSET_COLUMNS
    );
    $stmt->execute([$id, $userId, $filename, $mime, $size, $service, $marketplace, $storageUri]);
    return hydrate_asset($stmt->fetch());
}

function mark_asset_uploaded(PDO $pdo, string $id): void
{
    $pdo->prepare("UPDATE assets SET next_attempt_at = NOW() WHERE id = ? AND status = 'PENDING'")->execute([$id]);
}

/** An unsupported file is never stored, but we keep a FAILED row so the dashboard shows what happened. */
function record_rejected_upload(PDO $pdo, int $userId, string $filename, string $mime, int $size, string $reason): array
{
    $stmt = $pdo->prepare(
        "INSERT INTO assets (user_id, filename, mime_type, size_bytes, service, status, error)
         VALUES (?, ?, ?, ?, 'unsupported', 'FAILED', ?) RETURNING " . ASSET_COLUMNS
    );
    $stmt->execute([$userId, $filename, mb_substr($mime, 0, 100), $size, $reason]);
    return hydrate_asset($stmt->fetch());
}

/* ---------- Reading ---------- */

/** Pass $userId to make sure the asset belongs to that user (nobody can open someone else's files). */
function find_asset(PDO $pdo, string $id, ?int $userId = null): ?array
{
    if (!is_uuid($id)) {
        return null;
    }
    $sql = 'SELECT ' . ASSET_COLUMNS . ' FROM assets WHERE id = ?' . ($userId !== null ? ' AND user_id = ?' : '');
    $stmt = $pdo->prepare($sql);
    $stmt->execute($userId !== null ? [$id, $userId] : [$id]);
    $row = $stmt->fetch();
    return $row ? hydrate_asset($row) : null;
}

function list_assets(PDO $pdo, int $userId, int $limit = 50): array
{
    $stmt = $pdo->prepare('SELECT ' . ASSET_COLUMNS . ' FROM assets WHERE user_id = ? ORDER BY created_at DESC LIMIT ?');
    $stmt->bindValue(1, $userId, PDO::PARAM_INT);
    $stmt->bindValue(2, $limit, PDO::PARAM_INT);
    $stmt->execute();
    return array_map('hydrate_asset', $stmt->fetchAll());
}

/** e.g. ['PENDING' => 1, 'COMPLETED' => 7, ...]. Pass null for every user (admin view). */
function asset_status_counts(PDO $pdo, ?int $userId = null): array
{
    $counts = array_fill_keys(['PENDING', 'PROCESSING', 'RETRYING', 'COMPLETED', 'FAILED'], 0);
    $stmt = $pdo->prepare('SELECT status, COUNT(*) AS n FROM assets' . ($userId !== null ? ' WHERE user_id = ?' : '') . ' GROUP BY status');
    $stmt->execute($userId !== null ? [$userId] : []);
    foreach ($stmt->fetchAll() as $row) {
        $counts[$row['status']] = (int) $row['n'];
    }
    return $counts;
}

/** Files stored this calendar month (rejected uploads don't count against the plan). */
function monthly_usage(PDO $pdo, int $userId): int
{
    $stmt = $pdo->prepare("SELECT COUNT(*) FROM assets WHERE user_id = ? AND storage_uri IS NOT NULL
                           AND created_at >= date_trunc('month', NOW())");
    $stmt->execute([$userId]);
    return (int) $stmt->fetchColumn();
}

/** For the per-minute upload rate limit. */
function recent_upload_count(PDO $pdo, int $userId, int $seconds = 60): int
{
    $stmt = $pdo->prepare('SELECT COUNT(*) FROM assets WHERE user_id = ? AND created_at > NOW() - make_interval(secs => ?)');
    $stmt->execute([$userId, $seconds]);
    return (int) $stmt->fetchColumn();
}

/** The small version of an asset that the dashboard table polls every few seconds. */
function asset_summary(array $a): array
{
    $services = asset_services();
    return [
        'id'          => $a['id'],
        'filename'    => $a['filename'],
        'mime_type'   => $a['mime_type'],
        'size'        => human_size((int) $a['size_bytes']),
        'service'     => $services[$a['service']]['short'] ?? 'Unsupported',
        'marketplace' => marketplaces()[$a['marketplace']]['label'] ?? $a['marketplace'],
        'status'      => $a['status'],
        'attempts'    => (int) $a['attempts'],
        'error'       => $a['error'],
        'title'       => $a['title'],
        'category'    => $a['category'],
        'price'       => $a['price_low'] !== null ? ['low' => $a['price_low'], 'high' => $a['price_high']] : null,
        'has_file'    => $a['storage_uri'] !== null,
        'is_image'    => str_starts_with((string) $a['mime_type'], 'image/') && $a['storage_uri'] !== null,
        'created_at'  => short_time($a['created_at']),
        'score'       => $a['score'] ?? null,
    ];
}

/* ---------- The worker's state machine ---------- */

/**
 * Atomically take ownership of one asset. Returns null if it's already done, already being worked on,
 * or doesn't exist, so a duplicate Pub/Sub delivery can never process the same file twice at once.
 */
function claim_asset(PDO $pdo, string $id): ?array
{
    if (!is_uuid($id)) {
        return null;
    }
    $stmt = $pdo->prepare(
        "UPDATE assets SET status = 'PROCESSING', attempts = attempts + 1, updated_at = NOW()
         WHERE id = ? AND (status IN ('PENDING', 'RETRYING')
               OR (status = 'PROCESSING' AND updated_at < NOW() - INTERVAL '" . STALE_PROCESSING_MINUTES . " minutes'))
         RETURNING " . ASSET_COLUMNS
    );
    $stmt->execute([$id]);
    $row = $stmt->fetch();
    return $row ? hydrate_asset($row) : null;
}

/** LOCAL mode's queue: grab the oldest waiting job. SKIP LOCKED lets several pollers run side by side. */
function claim_next_asset(PDO $pdo): ?array
{
    $stmt = $pdo->query(
        "UPDATE assets SET status = 'PROCESSING', attempts = attempts + 1, updated_at = NOW()
         WHERE id = (
             SELECT id FROM assets
             WHERE (status IN ('PENDING', 'RETRYING') AND next_attempt_at <= NOW())
                OR (status = 'PROCESSING' AND updated_at < NOW() - INTERVAL '" . STALE_PROCESSING_MINUTES . " minutes')
             ORDER BY next_attempt_at, created_at
             LIMIT 1
             FOR UPDATE SKIP LOCKED
         )
         RETURNING " . ASSET_COLUMNS
    );
    $row = $stmt->fetch();
    return $row ? hydrate_asset($row) : null;
}

/** Save the parsed AI answer into real columns, plus the full cleaned JSON in extracted_metadata. */
function complete_asset(PDO $pdo, string $id, array $listing, string $model, ?array $textVector, ?array $imageVector): void
{
    $pdo->prepare(
        "UPDATE assets SET status = 'COMPLETED', title = ?, category = ?,
                tags = ARRAY(SELECT jsonb_array_elements_text(CAST(? AS jsonb))),
                summary = ?, price_low = ?, price_high = ?, extracted_metadata = CAST(? AS jsonb), ai_model = ?,
                text_embedding = CAST(? AS vector), multimodal_embedding = CAST(? AS vector),
                error = NULL, updated_at = NOW(), completed_at = NOW()
         WHERE id = ?"
    )->execute([
        mb_substr($listing['title'], 0, 200),
        $listing['category'] !== '' ? $listing['category'] : null,
        json_encode($listing['tags']),
        $listing['summary'] !== '' ? $listing['summary'] : null,
        $listing['suggested_price']['low'],
        $listing['suggested_price']['high'],
        json_encode($listing, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE),
        mb_substr($model, 0, 100),
        vector_literal($textVector),
        vector_literal($imageVector),
        $id,
    ]);
}

function fail_asset(PDO $pdo, string $id, string $reason): void
{
    $pdo->prepare("UPDATE assets SET status = 'FAILED', error = ?, updated_at = NOW() WHERE id = ?")
        ->execute([mb_substr($reason, 0, 500), $id]);
}

function retry_asset(PDO $pdo, string $id, string $reason, int $delaySeconds): void
{
    $pdo->prepare("UPDATE assets SET status = 'RETRYING', error = ?, updated_at = NOW(),
                   next_attempt_at = NOW() + make_interval(secs => ?) WHERE id = ?")
        ->execute([mb_substr($reason, 0, 500), $delaySeconds, $id]);
}

/** Exponential backoff between tries: base, 2x, 4x, 8x... capped at 5 minutes. */
function retry_delay_seconds(int $attempts): int
{
    $base = max(1, (int) cfg('RETRY_BASE_SECONDS', '10'));
    return min(300, $base * (2 ** max(0, $attempts - 1)));
}

/** Cheap checks before paying for an AI call. Returns a reason if the file is broken, else null. */
function media_problem(string $mime, string $bytes): ?string
{
    if ($bytes === '') {
        return 'The file is empty.';
    }
    $mime = normalize_mime($mime);
    if (in_array($mime, ['image/jpeg', 'image/png', 'image/webp'], true) && @getimagesizefromstring($bytes) === false) {
        return 'This image is damaged or isn\'t really an image.';
    }
    if ($mime === 'application/pdf' && !str_contains(substr($bytes, 0, 1024), '%PDF-')) {
        return 'This PDF is damaged (it has no PDF header).';
    }
    if ((str_starts_with($mime, 'audio/') || str_starts_with($mime, 'video/')) && strlen($bytes) < 1024) {
        return 'This recording is too short or damaged.';
    }
    return null;
}

/**
 * Do the actual work for one claimed asset. Returns:
 *   'completed' - saved the listing
 *   'failed'    - gave up for good (the caller should NOT ask for a redelivery)
 *   'retry'     - temporary problem; marked RETRYING with a backoff (Pub/Sub should redeliver)
 */
function process_asset(PDO $pdo, array $asset, BlobStorage $storage, AiClient $ai): string
{
    $id = $asset['id'];
    if (!isset(asset_services()[$asset['service']]) || !$asset['storage_uri']) {
        fail_asset($pdo, $id, 'Unsupported file type.');
        return 'failed';
    }

    try {
        $bytes = $storage->get((string) $asset['storage_uri']);
        if (($problem = media_problem((string) $asset['mime_type'], $bytes)) !== null) {
            fail_asset($pdo, $id, $problem);
            return 'failed';
        }

        $result = $ai->analyze($asset, $bytes);
        $listing = normalize_listing($result['data'], (string) $asset['service'], (string) $asset['marketplace']);
        $searchText = listing_embedding_text($listing);
        $textVector = $ai->embedText($searchText);
        $imageVector = str_starts_with((string) $asset['mime_type'], 'image/')
            ? $ai->embedImage($bytes, (string) $asset['mime_type'], $searchText)
            : null;

        complete_asset($pdo, $id, $listing, (string) $result['model'], $textVector, $imageVector);
        return 'completed';
    } catch (BlobNotFound | PermanentAiError | InvalidArgumentException $e) {
        fail_asset($pdo, $id, $e->getMessage());
        return 'failed';
    } catch (Throwable $e) {
        // TransientAiError (429 rate limit, timeouts) or anything unexpected: try again later, but not forever.
        error_log("[worker] asset {$id} attempt {$asset['attempts']}: " . get_class($e) . ': ' . $e->getMessage());
        $reason = $e instanceof TransientAiError ? $e->getMessage() : 'Temporary problem while processing.';
        if ((int) $asset['attempts'] >= MAX_PROCESSING_ATTEMPTS) {
            fail_asset($pdo, $id, 'Gave up after ' . (int) $asset['attempts'] . ' tries. Last error: ' . $reason);
            return 'failed';
        }
        retry_asset($pdo, $id, $reason, retry_delay_seconds((int) $asset['attempts']));
        return 'retry';
    }
}

function delete_asset(PDO $pdo, BlobStorage $storage, string $id, int $userId): bool
{
    $asset = find_asset($pdo, $id, $userId);
    if (!$asset) {
        return false;
    }
    if ($asset['storage_uri']) {
        try {
            $storage->delete($asset['storage_uri']);
        } catch (Throwable $e) {
            error_log('[delete] could not delete ' . $asset['storage_uri'] . ': ' . $e->getMessage());
        }
    }
    $pdo->prepare('DELETE FROM assets WHERE id = ? AND user_id = ?')->execute([$id, $userId]);
    return true;
}

/* ---------- Search (pgvector) ---------- */

/**
 * Two searches at once:
 *   text   - the query's meaning vs. each listing's meaning (768-dim text embeddings)
 *   visual - the query text vs. the actual pixels (1408-dim multimodal embeddings), i.e. cross-modal:
 *            typing "red sneakers" finds photos of red sneakers even if the title never says it.
 * <=> is pgvector's cosine distance, so 1 - distance = similarity. The HNSW indexes make it fast.
 */
function search_assets(PDO $pdo, int $userId, AiClient $ai, string $query, int $limit = 8): array
{
    $query = trim(mb_substr($query, 0, 200));
    $results = ['text' => [], 'visual' => []];
    if ($query === '') {
        return $results;
    }
    $pdo->exec('SET hnsw.ef_search = 100');

    if ($vector = vector_literal($ai->embedText($query, 'RETRIEVAL_QUERY'))) {
        $results['text'] = nearest_assets($pdo, 'text_embedding', $vector, $userId, $limit, null);
    }
    if ($vector = vector_literal($ai->embedTextForImages($query))) {
        $results['visual'] = nearest_assets($pdo, 'multimodal_embedding', $vector, $userId, $limit, null);
    }
    return $results;
}

/** "More like this": uses the image vector for photos, otherwise the text vector. */
function similar_assets(PDO $pdo, int $userId, string $assetId, int $limit = 6): array
{
    if (!is_uuid($assetId)) {
        return [];
    }
    $stmt = $pdo->prepare('SELECT multimodal_embedding::text AS mm, text_embedding::text AS txt FROM assets WHERE id = ? AND user_id = ?');
    $stmt->execute([$assetId, $userId]);
    $source = $stmt->fetch();
    if (!$source || (!$source['mm'] && !$source['txt'])) {
        return [];
    }
    $pdo->exec('SET hnsw.ef_search = 100');
    return $source['mm']
        ? nearest_assets($pdo, 'multimodal_embedding', $source['mm'], $userId, $limit, $assetId)
        : nearest_assets($pdo, 'text_embedding', $source['txt'], $userId, $limit, $assetId);
}

function nearest_assets(PDO $pdo, string $column, string $vector, int $userId, int $limit, ?string $excludeId): array
{
    if (!in_array($column, ['text_embedding', 'multimodal_embedding'], true)) {
        throw new InvalidArgumentException('Unknown vector column.');
    }
    $stmt = $pdo->prepare(
        'SELECT ' . ASSET_COLUMNS . ", 1 - ({$column} <=> CAST(? AS vector)) AS score
         FROM assets
         WHERE user_id = ? AND status = 'COMPLETED' AND {$column} IS NOT NULL AND id <> CAST(? AS uuid)
         ORDER BY {$column} <=> CAST(? AS vector)
         LIMIT ?"
    );
    $stmt->bindValue(1, $vector);
    $stmt->bindValue(2, $userId, PDO::PARAM_INT);
    $stmt->bindValue(3, $excludeId ?? '00000000-0000-0000-0000-000000000000');
    $stmt->bindValue(4, $vector);
    $stmt->bindValue(5, $limit, PDO::PARAM_INT);
    $stmt->execute();
    // Bag-of-words (simulated) vectors give exactly 0 for unrelated items; hide those.
    return array_values(array_filter(array_map('hydrate_asset', $stmt->fetchAll()), fn($a) => $a['score'] > 0.01));
}

/** Stops "CSV injection": a cell starting with = + - @ would run as a formula in Excel. */
function csv_safe(?string $value): string
{
    $value = (string) $value;
    return preg_match('/^[=+\-@\t\r]/', $value) ? "'" . $value : $value;
}
