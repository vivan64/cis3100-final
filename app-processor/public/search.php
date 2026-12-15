<?php
// Semantic + cross-modal search over the logged-in user's listings (pgvector).
//   search.php?q=red+running+shoes   -> text matches and visual (image) matches
//   search.php?similar=<asset id>    -> "find similar" for one asset
require __DIR__ . '/../../shared/bootstrap.php';
$pdo = db();
$user = require_login_json($pdo);
session_write_close();
$userId = (int) $user['id'];

try {
    if (isset($_GET['similar'])) {
        $similar = similar_assets($pdo, $userId, (string) $_GET['similar']);
        json_response(200, ['similar' => array_map('asset_summary', $similar)]);
    }

    $query = trim((string) ($_GET['q'] ?? ''));
    if ($query === '') {
        json_response(400, ['error' => 'Type something to search for.']);
    }
    $results = search_assets($pdo, $userId, ai_client(), $query);
    json_response(200, [
        'query'  => $query,
        'text'   => array_map('asset_summary', $results['text']),
        'visual' => array_map('asset_summary', $results['visual']),
    ]);
} catch (TransientAiError $e) {
    json_response(503, ['error' => 'Search is busy right now (AI rate limit). Try again in a few seconds.'], ['Retry-After' => '5']);
} catch (Throwable $e) {
    error_log('[search] ' . $e->getMessage());
    json_response(500, ['error' => 'Search failed. Please try again.']);
}
