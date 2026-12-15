<?php
// How the AI worker receives jobs.
//   CLOUD: GCS OBJECT_FINALIZE -> Pub/Sub topic -> push subscription -> POST to the ai-worker service.
//          handle_pubsub_push() answers 200 to acknowledge, or 503 to make Pub/Sub retry with backoff.
//   LOCAL: there's no Pub/Sub on your laptop, so run_poller() pulls jobs straight from Postgres
//          (FOR UPDATE SKIP LOCKED makes that table behave like a queue).
declare(strict_types=1);

/** Pull the asset id out of a Cloud Storage notification (object metadata first, then the object path). */
function asset_id_from_gcs_event(array $attributes, array $object): ?string
{
    $id = $object['metadata']['assetId'] ?? null;
    if (is_string($id) && is_uuid($id)) {
        return strtolower($id);
    }
    $name = (string) ($attributes['objectId'] ?? $object['name'] ?? '');
    if (preg_match('#^uploads/\d+/([0-9a-fA-F-]{36})/#', $name, $m) && is_uuid($m[1])) {
        return strtolower($m[1]);
    }
    if (is_string($object['assetId'] ?? null) && is_uuid($object['assetId'])) {
        return strtolower($object['assetId']);   // a hand-published {"assetId": "..."} message
    }
    return null;
}

/**
 * Handle one Pub/Sub push request. Returns [HTTP status, JSON body].
 * Any 2xx = ack (Pub/Sub forgets the message). Anything else = nack (Pub/Sub redelivers later).
 * Permanent problems are acked on purpose so a broken file can't be retried forever.
 */
function handle_pubsub_push(PDO $pdo, string $body, BlobStorage $storage, AiClient $ai, string $expectedBucket = ''): array
{
    $envelope = json_decode($body, true);
    $message = is_array($envelope) ? ($envelope['message'] ?? null) : null;
    if (!is_array($message)) {
        return [200, ['result' => 'ignored', 'reason' => 'not a Pub/Sub push message']];
    }
    $attributes = is_array($message['attributes'] ?? null) ? $message['attributes'] : [];
    $eventType = (string) ($attributes['eventType'] ?? '');
    if ($eventType !== '' && $eventType !== 'OBJECT_FINALIZE') {
        return [200, ['result' => 'ignored', 'reason' => "event type {$eventType}"]];
    }
    if ($expectedBucket !== '' && isset($attributes['bucketId']) && $attributes['bucketId'] !== $expectedBucket) {
        return [200, ['result' => 'ignored', 'reason' => 'object is in a different bucket']];
    }

    $object = json_decode((string) base64_decode((string) ($message['data'] ?? ''), true), true);
    $assetId = asset_id_from_gcs_event($attributes, is_array($object) ? $object : []);
    if ($assetId === null) {
        return [200, ['result' => 'ignored', 'reason' => 'no asset id in the event']];
    }

    $asset = claim_asset($pdo, $assetId);
    if ($asset === null) {
        $current = find_asset($pdo, $assetId);
        if ($current && $current['status'] === 'PROCESSING') {
            // Another worker copy is on it right now. Nack so Pub/Sub checks back later, in case that copy crashes.
            return [503, ['result' => 'busy', 'asset' => $assetId]];
        }
        return [200, ['result' => 'skipped', 'asset' => $assetId, 'status' => $current['status'] ?? 'deleted']];
    }

    $outcome = process_asset($pdo, $asset, $storage, $ai);
    error_log("[worker] asset {$assetId}: {$outcome} (attempt {$asset['attempts']})");
    return $outcome === 'retry'
        ? [503, ['result' => 'retry', 'asset' => $assetId]]
        : [200, ['result' => $outcome, 'asset' => $assetId]];
}

/**
 * LOCAL mode: keep taking the next waiting job and processing it.
 * $maxJobs = null runs forever (the container's main loop); tests pass a number.
 */
function run_poller(PDO $pdo, BlobStorage $storage, AiClient $ai, ?int $maxJobs = null, int $idleMs = 1000): int
{
    $stop = false;
    if (function_exists('pcntl_async_signals')) {
        pcntl_async_signals(true);
        $handler = function () use (&$stop) {
            $stop = true;   // finish the current job, then exit (docker compose stop)
        };
        pcntl_signal(SIGTERM, $handler);
        pcntl_signal(SIGINT, $handler);
    }

    $done = 0;
    while (!$stop) {
        $asset = claim_next_asset($pdo);
        if ($asset === null) {
            if ($maxJobs !== null) {
                break;
            }
            usleep($idleMs * 1000);
            continue;
        }
        $outcome = process_asset($pdo, $asset, $storage, $ai);
        if ($maxJobs === null) {
            fwrite(STDOUT, sprintf("[poller] %s %s -> %s (attempt %d)\n", $asset['id'], $asset['filename'], $outcome, $asset['attempts']));
        }
        $done++;
        if ($maxJobs !== null && $done >= $maxJobs) {
            break;
        }
    }
    return $done;
}
