<?php
// Offline check that Google's PHP SDKs are installed and that our Vertex AI requests are built the way the API expects.
// No network or credentials needed. CI runs it, and you can run it in the container:
//   docker compose exec ai-worker php bin/sdk_check.php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require __DIR__ . '/../shared/bootstrap.php';

use Google\Cloud\AIPlatform\V1\GenerateContentResponse;

$failed = false;
$check = function (string $label, callable $test) use (&$failed): void {
    try {
        $detail = (string) $test();
        fwrite(STDOUT, "[ok]   {$label}" . ($detail !== '' ? " -> {$detail}" : '') . "\n");
    } catch (Throwable $e) {
        $failed = true;
        fwrite(STDOUT, "[FAIL] {$label}: " . get_class($e) . ': ' . $e->getMessage() . "\n");
    }
};
$must = function (bool $condition, string $message): void {
    if (!$condition) {
        throw new RuntimeException($message);
    }
};
$model = 'projects/demo/locations/us-central1/publishers/google/models/gemini-test';

$check('Composer libraries installed', fn() => $must(is_file(APP_ROOT . '/vendor/autoload.php'), 'vendor/autoload.php is missing (run composer install)'));
$check('Cloud Storage SDK loads', fn() => $must(class_exists(\Google\Cloud\Storage\StorageClient::class), 'google/cloud-storage not found'));
$check('Vertex AI SDK loads', fn() => $must(class_exists(\Google\Cloud\AIPlatform\V1\Client\PredictionServiceClient::class), 'google/cloud-ai-platform not found'));

$check('Gemini request with a gs:// file', function () use ($model, $must) {
    $json = json_decode(VertexAi::generateRequest($model, VertexAi::filePart('gs://bucket/uploads/1/x/shoe.jpg', 'image/jpeg'), 'Describe it')
        ->serializeToJsonString(), true);
    $must(($json['contents'][0]['parts'][0]['fileData']['fileUri'] ?? '') === 'gs://bucket/uploads/1/x/shoe.jpg', 'fileUri missing');
    $must(($json['generationConfig']['responseMimeType'] ?? '') === 'application/json', 'JSON mode missing');
    return 'fileData + responseMimeType=application/json';
});

$check('Gemini request with inline bytes', function () use ($model, $must) {
    $json = json_decode(VertexAi::generateRequest($model, VertexAi::inlinePart('%PDF-1.4 test', 'application/pdf'), 'Read it')
        ->serializeToJsonString(), true);
    $must(base64_decode($json['contents'][0]['parts'][0]['inlineData']['data'] ?? '') === '%PDF-1.4 test', 'inline data wrong');
    return 'inlineData is base64';
});

$check('Embedding predict request', function () use ($model, $must) {
    $json = json_decode(VertexAi::predictRequest($model, [['content' => 'red sneakers', 'task_type' => 'RETRIEVAL_QUERY']],
        ['outputDimensionality' => 768])->serializeToJsonString(), true);
    $must(($json['instances'][0]['content'] ?? '') === 'red sneakers', 'instance not converted');
    $must((int) ($json['parameters']['outputDimensionality'] ?? 0) === 768, 'parameters not converted');
    return 'PHP arrays -> google.protobuf.Value';
});

$check('Parse a Gemini JSON answer', function () use ($must) {
    $response = new GenerateContentResponse();
    $response->mergeFromJsonString(json_encode(['candidates' => [[
        'content' => ['role' => 'model', 'parts' => [['text' => "```json\n{\"title\": \"Red Canvas Sneakers\", \"tags\": [\"Shoes\"]}\n```"]]],
        'finishReason' => 'STOP',
    ]]]));
    $listing = normalize_listing(VertexAi::parseGenerateResponse($response), 'photo_listing', 'ebay');
    $must($listing['title'] === 'Red Canvas Sneakers' && $listing['tags'] === ['shoes'], 'parsed wrong');
    return $listing['title'];
});

$check('Blocked answers become permanent failures', function () use ($must) {
    $response = new GenerateContentResponse();
    $response->mergeFromJsonString(json_encode(['candidates' => [['finishReason' => 'SAFETY']]]));
    try {
        VertexAi::parseGenerateResponse($response);
    } catch (PermanentAiError $e) {
        return 'PermanentAiError';
    }
    throw new RuntimeException('no exception thrown');
});

fwrite(STDOUT, $failed ? "\nSome checks failed.\n" : "\nAll SDK checks passed.\n");
exit($failed ? 1 : 0);
