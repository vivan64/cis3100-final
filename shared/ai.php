<?php
// The AI layer.
//   VertexAi    - the real thing: Google's native Vertex AI PHP SDK (google/cloud-ai-platform).
//                 Gemini reads the file and answers in JSON; embedding models turn text and images into vectors.
//   SimulatedAi - a free, offline stand-in with the same interface, used locally and by the tests.
declare(strict_types=1);

use Google\ApiCore\ApiException;
use Google\Cloud\AIPlatform\V1\Blob;
use Google\Cloud\AIPlatform\V1\Client\PredictionServiceClient;
use Google\Cloud\AIPlatform\V1\Content;
use Google\Cloud\AIPlatform\V1\FileData;
use Google\Cloud\AIPlatform\V1\GenerateContentRequest;
use Google\Cloud\AIPlatform\V1\GenerateContentResponse;
use Google\Cloud\AIPlatform\V1\GenerationConfig;
use Google\Cloud\AIPlatform\V1\Part;
use Google\Cloud\AIPlatform\V1\PredictRequest;
use Google\Protobuf\Value;

const TEXT_EMBEDDING_DIMS       = 768;
const MULTIMODAL_EMBEDDING_DIMS = 1408;

/** Worth trying again later: rate limits (429 RESOURCE_EXHAUSTED), timeouts, Google having a bad minute. */
final class TransientAiError extends RuntimeException
{
}

/** Retrying won't help: unreadable file, blocked content, bad request. */
final class PermanentAiError extends RuntimeException
{
}

interface AiClient
{
    /** Analyze the file. Returns ['data' => decoded JSON array, 'model' => model id]. */
    public function analyze(array $asset, string $bytes): array;

    /** 768 numbers describing the meaning of $text, or null if unavailable. */
    public function embedText(string $text, string $taskType = 'RETRIEVAL_DOCUMENT'): ?array;

    /** 1408 numbers describing an image ($hint is only used by the simulator). */
    public function embedImage(string $bytes, string $mime, string $hint = ''): ?array;

    /** 1408 numbers for a text query in the SAME space as images (cross-modal search). */
    public function embedTextForImages(string $text): ?array;
}

/** The client for the current mode. */
function ai_client(): AiClient
{
    static $client = null;
    return $client ??= ai_mode() === 'vertex'
        ? VertexAi::fromEnv()
        : new SimulatedAi((int) cfg('SIMULATED_DELAY_MS', '2500'));
}

/* ======================================================================
 * Prompt + response handling (shared by the real and simulated AI)
 * ==================================================================== */

/** The instructions sent to Gemini along with the file. */
function listing_prompt(array $asset): string
{
    $market = marketplaces()[$asset['marketplace'] ?? 'general'] ?? marketplaces()['general'];
    $task = [
        'photo_listing' => 'Look at this product photo.',
        'spec_sheet'    => 'Read this product spec sheet / manual (PDF). Pull out the real specifications.',
        'voice_listing' => 'Listen to this voice note. A seller is describing an item they want to sell. Transcribe it word for word in "transcript", then write the listing from what they said.',
        'video_listing' => 'Watch this short product video. Describe only what is actually shown or said.',
    ][$asset['service']] ?? 'Look at this file.';

    return <<<PROMPT
You are ListingLab, an assistant that writes online marketplace listings for small sellers.
{$task}
Target marketplace: {$market['label']}. Writing style: {$market['style']}. Keep the title under {$market['title_max']} characters.
Never invent brand names, model numbers or measurements you cannot see or hear. If you are unsure, leave the field empty.
The original file name was "{$asset['filename']}" (it may or may not be meaningful).

Reply with ONLY one JSON object, no markdown, using exactly these keys:
{
  "is_sellable_item": true,
  "title": "marketplace-ready title",
  "summary": "one or two sentences",
  "description": "2-4 short paragraphs a buyer will read",
  "category": "Department > Category",
  "tags": ["up to 13 lowercase search keywords"],
  "colors": ["main colors"],
  "materials": ["materials if known"],
  "condition": "new | like new | good | fair | for parts | unknown",
  "key_features": ["short bullet points"],
  "specs": {"Spec name": "value"},
  "suggested_price": {"low": 0, "high": 0, "currency": "USD"},
  "transcript": "voice/video only: what was said, otherwise empty",
  "language": "ISO code such as en",
  "confidence": 0.0,
  "content_warnings": ["anything a marketplace might reject, otherwise empty"]
}
PROMPT;
}

/**
 * Clean up whatever JSON came back so it always has the same shape and sane limits.
 * This is the "parse the AI's JSON into our schema" step; complete_asset() then stores it in real columns.
 */
function normalize_listing(array $raw, string $service, string $marketplace = 'general'): array
{
    $market = marketplaces()[$marketplace] ?? marketplaces()['general'];
    $str = static function ($value, int $max): string {
        $value = is_scalar($value) ? trim((string) $value) : '';
        return mb_substr(preg_replace('/\s+/u', ' ', $value) ?? '', 0, $max);
    };
    $longStr = static fn($value, int $max): string => is_scalar($value) ? mb_substr(trim((string) $value), 0, $max) : '';
    $list = static function ($value, int $maxItems, int $maxLen, bool $lower = false) use ($str): array {
        $items = is_array($value) ? $value : (is_string($value) && $value !== '' ? explode(',', $value) : []);
        $out = [];
        foreach ($items as $item) {
            $item = $str($item, $maxLen);
            if ($lower) {
                $item = mb_strtolower($item);
            }
            if ($item !== '' && !in_array($item, $out, true)) {
                $out[] = $item;
            }
        }
        return array_slice($out, 0, $maxItems);
    };

    $specs = [];
    if (is_array($raw['specs'] ?? null)) {
        foreach ($raw['specs'] as $key => $value) {
            if (is_array($value)) {   // some models answer [{"name":..,"value":..}]
                [$key, $value] = [$value['name'] ?? $value['key'] ?? $key, $value['value'] ?? ''];
            }
            $key = $str($key, 80);
            $value = $str($value, 200);
            if ($key !== '' && $value !== '' && !is_numeric($key) && count($specs) < 30) {
                $specs[$key] = $value;
            }
        }
    }

    $price = is_array($raw['suggested_price'] ?? null) ? $raw['suggested_price'] : [];
    $low = is_numeric($price['low'] ?? null) ? max(0.0, round((float) $price['low'], 2)) : null;
    $high = is_numeric($price['high'] ?? null) ? max(0.0, round((float) $price['high'], 2)) : null;
    if ($low !== null && $high !== null && $low > $high) {
        [$low, $high] = [$high, $low];
    }
    if ($low === 0.0 && $high === 0.0) {
        $low = $high = null;   // "0-0" means the model didn't know
    }
    $currency = strtoupper($str($price['currency'] ?? 'USD', 3));

    $condition = mb_strtolower($str($raw['condition'] ?? '', 20));
    $conditions = ['new', 'like new', 'good', 'fair', 'for parts', 'unknown'];

    $title = $str($raw['title'] ?? '', $market['title_max']);
    return [
        'service'          => $service,
        'marketplace'      => $marketplace,
        'is_sellable_item' => (bool) ($raw['is_sellable_item'] ?? true),
        'title'            => $title !== '' ? $title : 'Untitled item',
        'summary'          => $str($raw['summary'] ?? '', 600),
        'description'      => $longStr($raw['description'] ?? '', 5000),
        'category'         => $str($raw['category'] ?? '', 120),
        'tags'             => $list($raw['tags'] ?? [], 13, 40, true),
        'colors'           => $list($raw['colors'] ?? [], 8, 30, true),
        'materials'        => $list($raw['materials'] ?? [], 8, 40, true),
        'condition'        => in_array($condition, $conditions, true) ? $condition : 'unknown',
        'key_features'     => $list($raw['key_features'] ?? [], 10, 200),
        'specs'            => $specs,
        'suggested_price'  => ['low' => $low, 'high' => $high, 'currency' => preg_match('/^[A-Z]{3}$/', $currency) ? $currency : 'USD'],
        'transcript'       => $longStr($raw['transcript'] ?? '', 20000),
        'language'         => $str($raw['language'] ?? '', 10),
        'confidence'       => is_numeric($raw['confidence'] ?? null) ? min(1.0, max(0.0, (float) $raw['confidence'])) : null,
        'content_warnings' => $list($raw['content_warnings'] ?? [], 5, 200),
    ];
}

/** The text we turn into the 768-number "meaning" vector for semantic search. */
function listing_embedding_text(array $listing): string
{
    return trim(implode("\n", array_filter([
        $listing['title'] ?? '',
        $listing['category'] ?? '',
        implode(', ', $listing['tags'] ?? []),
        implode(', ', $listing['colors'] ?? []),
        $listing['summary'] ?? '',
        mb_substr($listing['description'] ?? '', 0, 1500),
        mb_substr($listing['transcript'] ?? '', 0, 800),
    ])));
}

/** Gemini sometimes wraps JSON in ```json fences even when asked not to. */
function decode_model_json(string $text): ?array
{
    $text = trim($text);
    if (preg_match('/^```(?:json)?\s*(.*?)\s*```$/s', $text, $m)) {
        $text = $m[1];
    }
    $data = json_decode($text, true);
    if (!is_array($data) && preg_match('/\{.*\}/s', $text, $m)) {
        $data = json_decode($m[0], true);   // salvage the object if there was text around it
    }
    return is_array($data) ? $data : null;
}

/* ======================================================================
 * Real Vertex AI (native PHP SDK)
 * ==================================================================== */

final class VertexAi implements AiClient
{
    /** gRPC status names that mean "try again later". */
    private const RETRYABLE = ['RESOURCE_EXHAUSTED', 'UNAVAILABLE', 'DEADLINE_EXCEEDED', 'INTERNAL', 'ABORTED', 'UNKNOWN'];

    /** Files up to this size can be sent inside the request if Vertex can't read the gs:// copy. */
    private const INLINE_LIMIT = 10 * 1024 * 1024;

    /** The multimodal embedding model accepts these image types. */
    private const EMBEDDABLE_IMAGES = ['image/jpeg', 'image/png', 'image/gif', 'image/bmp'];

    /** @var array<string, PredictionServiceClient> */
    private array $clients = [];

    public function __construct(
        private string $project,
        private string $geminiLocation,
        private array $geminiModels,
        private string $embedLocation,
        private array $textEmbedModels,
        private string $multimodalModel,
        private int $maxTries = 4,
        private int $baseDelayMs = 1000,
    ) {
        if ($project === '') {
            throw new RuntimeException('GCP_PROJECT is not set.');
        }
    }

    /** Model names come from env vars (deploy/setup_gcp.sh checks which ones your project can use). */
    public static function fromEnv(): self
    {
        return new self(
            cfg('GCP_PROJECT'),
            cfg('GEMINI_LOCATION', cfg('GCP_LOCATION', 'us-central1')),
            array_values(array_unique(array_merge(cfg_list('GEMINI_MODEL'), ['gemini-2.5-flash', 'gemini-2.0-flash-001']))),
            cfg('EMBED_LOCATION', cfg('GCP_LOCATION', 'us-central1')),
            array_values(array_unique(array_merge(cfg_list('TEXT_EMBED_MODEL'), ['text-embedding-005', 'text-embedding-004', 'gemini-embedding-001']))),
            cfg('MM_EMBED_MODEL', 'multimodalembedding@001'),
        );
    }

    private function client(string $location): PredictionServiceClient
    {
        // REST transport = no gRPC PHP extension needed. Credentials come from the Cloud Run service account.
        return $this->clients[$location] ??= new PredictionServiceClient([
            'apiEndpoint' => $location === 'global' ? 'aiplatform.googleapis.com' : "{$location}-aiplatform.googleapis.com",
            'transport'   => 'rest',
        ]);
    }

    private function modelPath(string $location, string $model): string
    {
        return "projects/{$this->project}/locations/{$location}/publishers/google/models/{$model}";
    }

    /* ---------- Gemini: file -> JSON listing ---------- */

    public function analyze(array $asset, string $bytes): array
    {
        $prompt = listing_prompt($asset);
        $mime = normalize_mime((string) $asset['mime_type']);
        $uri = (string) ($asset['storage_uri'] ?? '');
        $useUri = str_starts_with($uri, 'gs://');
        $models = $this->geminiModels;
        $missing = [];

        while ($models) {
            $model = $models[0];
            try {
                $part = $useUri ? self::filePart($uri, $mime) : self::inlinePart($bytes, $mime);
                $request = self::generateRequest($this->modelPath($this->geminiLocation, $model), $part, $prompt);
                $response = $this->withBackoff(fn() => $this->client($this->geminiLocation)->generateContent($request));
                return ['data' => self::parseGenerateResponse($response), 'model' => $model];
            } catch (ApiException $e) {
                $status = $e->getStatus();
                if ($status === 'NOT_FOUND' && stripos($e->getMessage(), 'model') !== false) {
                    $missing[] = $model;          // model retired or not enabled here: try the next one
                    array_shift($models);
                    continue;
                }
                if ($useUri && strlen($bytes) <= self::INLINE_LIMIT
                    && in_array($status, ['PERMISSION_DENIED', 'INVALID_ARGUMENT', 'FAILED_PRECONDITION', 'NOT_FOUND'], true)) {
                    error_log("[vertex] Gemini could not read {$uri} ({$status}); sending the bytes inline instead.");
                    $useUri = false;
                    continue;
                }
                throw self::classify($e);
            }
        }
        throw new PermanentAiError('No Gemini model is available in ' . $this->geminiLocation
            . ' (tried ' . implode(', ', $missing) . '). Set GEMINI_MODEL to one your project can use.');
    }

    public static function filePart(string $gcsUri, string $mime): Part
    {
        return (new Part())->setFileData((new FileData())->setFileUri($gcsUri)->setMimeType($mime));
    }

    public static function inlinePart(string $bytes, string $mime): Part
    {
        return (new Part())->setInlineData((new Blob())->setData($bytes)->setMimeType($mime));
    }

    /** Builds the generateContent call: [file, instructions] and "answer in JSON". */
    public static function generateRequest(string $modelPath, Part $filePart, string $prompt): GenerateContentRequest
    {
        $content = (new Content())
            ->setRole('user')
            ->setParts([$filePart, (new Part())->setText($prompt)]);

        return (new GenerateContentRequest())
            ->setModel($modelPath)
            ->setContents([$content])
            ->setGenerationConfig((new GenerationConfig())->setResponseMimeType('application/json'));
    }

    public static function parseGenerateResponse(GenerateContentResponse $response): array
    {
        $candidates = $response->getCandidates();
        if (count($candidates) === 0) {
            $feedback = $response->getPromptFeedback();
            $why = $feedback && method_exists($feedback, 'getBlockReasonMessage') ? $feedback->getBlockReasonMessage() : '';
            throw new PermanentAiError('Gemini declined to analyze this file' . ($why !== '' ? ": {$why}" : '.'));
        }
        $candidate = $candidates[0];
        $text = '';
        if ($candidate->getContent()) {
            foreach ($candidate->getContent()->getParts() as $part) {
                $text .= $part->getText();
            }
        }
        if (trim($text) === '') {
            // 3 SAFETY, 4 RECITATION, 6 BLOCKLIST, 7 PROHIBITED_CONTENT, 8 SPII, 10 MODEL_ARMOR
            if (in_array($candidate->getFinishReason(), [3, 4, 6, 7, 8, 10], true)) {
                throw new PermanentAiError('Gemini blocked this file (safety filters).');
            }
            throw new TransientAiError('Gemini returned an empty answer.');
        }
        $data = decode_model_json($text);
        if ($data === null) {
            throw new TransientAiError('Gemini\'s answer was not valid JSON.');
        }
        return $data;
    }

    /* ---------- Embeddings ---------- */

    public function embedText(string $text, string $taskType = 'RETRIEVAL_DOCUMENT'): ?array
    {
        $text = trim($text);
        if ($text === '') {
            return null;
        }
        while ($this->textEmbedModels) {
            $model = $this->textEmbedModels[0];
            try {
                $predictions = $this->predict($this->embedLocation, $model,
                    [['content' => mb_substr($text, 0, 6000), 'task_type' => $taskType]],
                    ['autoTruncate' => true, 'outputDimensionality' => TEXT_EMBEDDING_DIMS]);
                $values = $predictions[0]['embeddings']['values'] ?? null;
                if (is_array($values) && count($values) === TEXT_EMBEDDING_DIMS) {
                    return array_map('floatval', $values);
                }
                error_log("[vertex] {$model} returned an unexpected embedding shape.");
                return null;
            } catch (ApiException $e) {
                if (in_array($e->getStatus(), ['NOT_FOUND', 'INVALID_ARGUMENT', 'FAILED_PRECONDITION'], true) && count($this->textEmbedModels) > 1) {
                    array_shift($this->textEmbedModels);   // try the next model for the rest of this process
                    continue;
                }
                error_log("[vertex] text embedding failed: {$e->getStatus()} {$e->getMessage()}");
                return null;   // the listing is still useful; it just won't show up in semantic search
            }
        }
        return null;
    }

    public function embedImage(string $bytes, string $mime, string $hint = ''): ?array
    {
        if (!in_array(normalize_mime($mime), self::EMBEDDABLE_IMAGES, true) || strlen($bytes) > 20 * 1024 * 1024) {
            return null;
        }
        return $this->multimodal(['image' => ['bytesBase64Encoded' => base64_encode($bytes)]], 'imageEmbedding');
    }

    public function embedTextForImages(string $text): ?array
    {
        $text = trim($text);
        return $text === '' ? null : $this->multimodal(['text' => mb_substr($text, 0, 100)], 'textEmbedding');
    }

    private function multimodal(array $instance, string $field): ?array
    {
        try {
            $predictions = $this->predict($this->embedLocation, $this->multimodalModel, [$instance], ['dimension' => MULTIMODAL_EMBEDDING_DIMS]);
            $values = $predictions[0][$field] ?? null;
            return is_array($values) && count($values) === MULTIMODAL_EMBEDDING_DIMS ? array_map('floatval', $values) : null;
        } catch (ApiException $e) {
            error_log("[vertex] multimodal embedding failed: {$e->getStatus()} {$e->getMessage()}");
            return null;
        }
    }

    /** Calls a publisher model's :predict endpoint. Instances/parameters are plain PHP arrays. */
    private function predict(string $location, string $model, array $instances, array $parameters): array
    {
        $request = self::predictRequest($this->modelPath($location, $model), $instances, $parameters);
        $response = $this->withBackoff(fn() => $this->client($location)->predict($request));
        $out = [];
        foreach ($response->getPredictions() as $prediction) {
            $out[] = json_decode($prediction->serializeToJsonString(), true);
        }
        return $out;
    }

    public static function predictRequest(string $modelPath, array $instances, array $parameters): PredictRequest
    {
        return (new PredictRequest())
            ->setEndpoint($modelPath)
            ->setInstances(array_map([self::class, 'toValue'], $instances))
            ->setParameters(self::toValue($parameters));
    }

    /** PHP array -> google.protobuf.Value (the "any JSON" type the predict API expects). */
    public static function toValue(array $data): Value
    {
        $value = new Value();
        $value->mergeFromJsonString(json_encode($data, JSON_THROW_ON_ERROR));
        return $value;
    }

    /* ---------- Rate limits ---------- */

    /**
     * Retry 429 RESOURCE_EXHAUSTED (and other temporary errors) with exponential backoff + jitter:
     * about 1s, 2s, 4s. If it's still failing, throw TransientAiError so the job is retried later
     * (Pub/Sub redelivers it with its own backoff) instead of failing for good.
     */
    private function withBackoff(callable $call): mixed
    {
        $delayMs = $this->baseDelayMs;
        for ($try = 1; ; $try++) {
            try {
                return $call();
            } catch (ApiException $e) {
                if (!in_array($e->getStatus(), self::RETRYABLE, true)) {
                    throw $e;
                }
                if ($try >= $this->maxTries) {
                    throw new TransientAiError("Vertex AI is busy ({$e->getStatus()}). Will try again shortly.", 0, $e);
                }
                usleep(($delayMs + random_int(0, 250)) * 1000);
                $delayMs *= 2;
            }
        }
    }

    private static function classify(ApiException $e): RuntimeException
    {
        $message = method_exists($e, 'getBasicMessage') && $e->getBasicMessage() ? $e->getBasicMessage() : $e->getMessage();
        $message = 'Vertex AI: ' . $e->getStatus() . ' - ' . mb_substr((string) $message, 0, 300);
        return in_array($e->getStatus(), self::RETRYABLE, true)
            ? new TransientAiError($message, 0, $e)
            : new PermanentAiError($message, 0, $e);
    }
}

/* ======================================================================
 * Simulated AI (LOCAL mode and tests)
 * ==================================================================== */

/**
 * Pretends to be Gemini so you can test the whole pipeline on your laptop for free.
 * It reads the file name for hints and makes "embeddings" by hashing words, so searching
 * "red sneakers" really does find red_sneakers.jpg. Special file names for demos:
 *   ...ratelimit...  -> fails twice with a fake 429, then succeeds (shows the retry logic)
 *   ...corrupt...    -> fails for good (shows a permanent failure)
 */
final class SimulatedAi implements AiClient
{
    private const CATEGORIES = [
        'Clothing, Shoes & Accessories > Shoes' => ['shoe', 'sneaker', 'boot', 'sandal', 'heel', 'loafer', 'trainer', 'nike', 'adidas'],
        'Clothing, Shoes & Accessories > Clothing' => ['shirt', 'tshirt', 'tee', 'hoodie', 'jacket', 'dress', 'jean', 'sweater', 'coat', 'pant', 'skirt', 'sweatshirt'],
        'Clothing, Shoes & Accessories > Bags' => ['bag', 'backpack', 'purse', 'wallet', 'tote'],
        'Electronics' => ['phone', 'iphone', 'laptop', 'headphone', 'earbud', 'camera', 'speaker', 'keyboard', 'mouse', 'monitor', 'tablet', 'charger', 'console', 'controller', 'airpod'],
        'Home & Kitchen' => ['mug', 'cup', 'lamp', 'chair', 'table', 'vase', 'plate', 'bowl', 'pan', 'pot', 'kettle', 'blender', 'candle', 'pillow', 'rug'],
        'Toys & Games' => ['toy', 'lego', 'puzzle', 'game', 'doll', 'figure', 'plush', 'card'],
        'Sports & Outdoors' => ['bike', 'bicycle', 'ball', 'racket', 'tent', 'yoga', 'dumbbell', 'skateboard', 'helmet'],
        'Jewelry & Watches' => ['ring', 'necklace', 'bracelet', 'earring', 'pendant', 'watch'],
        'Books, Movies & Music' => ['book', 'vinyl', 'record', 'cd', 'dvd', 'comic', 'guitar'],
    ];
    private const PRICES = [
        'Electronics' => [40, 180], 'Jewelry & Watches' => [25, 120], 'Sports & Outdoors' => [20, 90],
        'Clothing, Shoes & Accessories > Shoes' => [30, 75],
    ];
    private const COLORS = ['red', 'blue', 'green', 'black', 'white', 'gray', 'grey', 'brown', 'pink', 'purple',
        'yellow', 'orange', 'beige', 'navy', 'silver', 'gold', 'tan', 'cream'];
    private const STOP_WORDS = ['the', 'and', 'for', 'with', 'img', 'image', 'photo', 'pic', 'jpg', 'jpeg', 'png', 'pdf', 'mp3',
        'wav', 'mp4', 'webp', 'mov', 'file', 'scan', 'final', 'copy', 'new', 'item', 'a', 'an', 'of', 'to', 'in', 'on', 'my',
        'ratelimit', 'corrupt', 'voice', 'note', 'memo', 'recording', 'clip', 'video', 'spec', 'specs', 'sheet'];

    public function __construct(private int $delayMs = 0)
    {
    }

    public function analyze(array $asset, string $bytes): array
    {
        if ($this->delayMs > 0) {
            usleep($this->delayMs * 1000);   // so you can watch PROCESSING on the dashboard
        }
        $name = strtolower((string) $asset['filename']);
        if (str_contains($name, 'ratelimit') && (int) ($asset['attempts'] ?? 1) < 3) {
            throw new TransientAiError('RESOURCE_EXHAUSTED (429): simulated Vertex AI rate limit. Will retry.');
        }
        if (str_contains($name, 'corrupt')) {
            throw new PermanentAiError('INVALID_ARGUMENT: the AI could not read this file (simulated).');
        }

        $words = self::words(pathinfo($name, PATHINFO_FILENAME), false);   // as written, for the title and tags
        $stems = self::words(pathinfo($name, PATHINFO_FILENAME));          // "sneakers" -> "sneaker", for matching
        $category = 'Everything Else';
        foreach (self::CATEGORIES as $cat => $keys) {
            foreach ($stems as $w) {
                if (in_array($w, $keys, true)) {
                    $category = $cat;
                    break 2;
                }
            }
        }
        $colors = array_values(array_intersect($words, self::COLORS));
        $nouns = array_values(array_diff($words, self::COLORS)) ?: ['item'];
        $title = ucwords(implode(' ', array_slice($words ?: ['Item'], 0, 8)));
        [$low, $high] = self::PRICES[$category] ?? [10, 45];
        $service = (string) $asset['service'];

        $data = [
            'is_sellable_item' => true,
            'title'            => $title . ($service === 'spec_sheet' ? ' - Full Specifications' : ''),
            'summary'          => "A {$title} listed by ListingLab's simulated AI (LOCAL mode).",
            'description'      => "This is simulated output so you can test the pipeline without Google Cloud.\n\n"
                                . "When ENV_MODE=CLOUD, Gemini on Vertex AI looks at the real file and writes this description.",
            'category'         => $category,
            'tags'             => array_slice(array_values(array_unique(array_merge($words, [strtolower(trim((string) strrchr('>' . $category, '>'), '> '))]))), 0, 13),
            'colors'           => $colors,
            'materials'        => [],
            'condition'        => 'good',
            'key_features'     => array_map(fn($w) => 'Feature related to ' . $w, array_slice($nouns, 0, 3)),
            'specs'            => ['File type' => (string) $asset['mime_type'], 'File size' => human_size(strlen($bytes))],
            'suggested_price'  => ['low' => $low, 'high' => $high, 'currency' => 'USD'],
            'transcript'       => in_array($service, ['voice_listing', 'video_listing'], true)
                                ? "(simulated transcript) I'm selling a {$title}, it's in good condition." : '',
            'language'         => 'en',
            'confidence'       => 0.5,
            'content_warnings' => [],
        ];
        if ($service === 'spec_sheet') {
            $data['specs']['Pages'] = (string) max(1, preg_match_all('/\/Type\s*\/Page[^s]/', $bytes));
        }
        if ($service === 'photo_listing' && ($size = @getimagesizefromstring($bytes))) {
            $data['specs']['Image size'] = $size[0] . ' x ' . $size[1] . ' px';
        }
        return ['data' => $data, 'model' => 'simulated'];
    }

    public function embedText(string $text, string $taskType = 'RETRIEVAL_DOCUMENT'): ?array
    {
        return self::hashEmbedding($text, TEXT_EMBEDDING_DIMS);
    }

    public function embedImage(string $bytes, string $mime, string $hint = ''): ?array
    {
        return str_starts_with($mime, 'image/') ? self::hashEmbedding($hint, MULTIMODAL_EMBEDDING_DIMS) : null;
    }

    public function embedTextForImages(string $text): ?array
    {
        return self::hashEmbedding($text, MULTIMODAL_EMBEDDING_DIMS);
    }

    /** Lowercase words without filler words, plus a tiny bit of stemming (sneakers -> sneaker) when $stem is true. */
    public static function words(string $text, bool $stem = true): array
    {
        preg_match_all('/[a-z0-9]+/', strtolower($text), $m);
        $out = [];
        foreach ($m[0] as $w) {
            if (strlen($w) < 2 || ctype_digit($w) || in_array($w, self::STOP_WORDS, true)) {
                continue;
            }
            if ($stem && strlen($w) > 3 && str_ends_with($w, 's') && !preg_match('/(ss|us|is|as)$/', $w)) {
                $w = substr($w, 0, -1);
            }
            if (!in_array($w, $out, true)) {
                $out[] = $w;
            }
        }
        return $out;
    }

    /** "Bag of words" vector: each word adds 1 to a slot picked by its hash, then scale to length 1. */
    public static function hashEmbedding(string $text, int $dims): ?array
    {
        $words = self::words($text);
        if (!$words) {
            return null;
        }
        $vector = array_fill(0, $dims, 0.0);
        foreach ($words as $w) {
            $vector[crc32($w) % $dims] += 1.0;
        }
        $norm = sqrt(array_sum(array_map(fn($v) => $v * $v, $vector)));
        return array_map(fn($v) => $v / $norm, $vector);
    }
}
