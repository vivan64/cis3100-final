<?php
// The whole upload -> worker -> database flow, using local storage and the simulated AI.
declare(strict_types=1);

final class AssetPipelineTest extends DatabaseTestCase
{
    public function testPhotoGoesFromPendingToCompletedWithParsedColumnsAndEmbeddings(): void
    {
        $user = $this->makeUser();
        $asset = $this->makeAsset($user, 'red_canvas_sneakers.png', null, 'image/png', 'ebay');
        $this->assertSame('PENDING', $asset['status']);

        $this->assertSame(1, $this->runWorker());

        $done = $this->asset($asset['id']);
        $this->assertSame('COMPLETED', $done['status']);
        $this->assertSame('Red Canvas Sneakers', $done['title']);
        $this->assertStringContainsString('Shoes', $done['category']);
        $this->assertContains('sneakers', $done['tags']);
        $this->assertSame(30.0, $done['price_low']);
        $this->assertSame('ebay', $done['extracted_metadata']['marketplace']);
        $this->assertNotEmpty($done['extracted_metadata']['description']);
        $this->assertTrue($done['has_text_embedding']);
        $this->assertTrue($done['has_image_embedding']);
        $this->assertSame(1, $done['attempts']);
    }

    public function testPdfSpecSheetIsProcessed(): void
    {
        $user = $this->makeUser();
        $pdf = "%PDF-1.4\n1 0 obj << /Type /Page >> endobj\n" . str_repeat('x', 200);
        $asset = $this->makeAsset($user, 'cordless_drill_specs.pdf', $pdf, 'application/pdf');
        $this->runWorker();
        $done = $this->asset($asset['id']);
        $this->assertSame('COMPLETED', $done['status']);
        $this->assertSame('1', $done['extracted_metadata']['specs']['Pages']);
        $this->assertFalse($done['has_image_embedding'], 'only photos get image vectors');
    }

    public function testPollerWaitsUntilTheFileIsReallyStored(): void
    {
        $user = $this->makeUser();
        $id = uuid_v4();
        create_asset($this->pdo, $id, $user, 'x.png', 'image/png', 10, 'photo_listing', 'general', 'local://uploads/1/' . $id . '/x.png');
        $this->assertNull(claim_next_asset($this->pdo), 'not until mark_asset_uploaded()');
        mark_asset_uploaded($this->pdo, $id);
        $this->assertSame($id, claim_next_asset($this->pdo)['id']);
    }

    public function testAJobCanOnlyBeClaimedOnce(): void
    {
        $asset = $this->makeAsset($this->makeUser(), 'mug.png');
        $this->assertNotNull(claim_asset($this->pdo, $asset['id']));
        $this->assertNull(claim_asset($this->pdo, $asset['id']), 'a duplicate Pub/Sub delivery gets nothing');
    }

    public function testACrashedJobCanBeReclaimedAfterTenMinutes(): void
    {
        $asset = $this->makeAsset($this->makeUser(), 'mug.png');
        claim_asset($this->pdo, $asset['id']);
        $this->pdo->prepare("UPDATE assets SET updated_at = NOW() - INTERVAL '11 minutes' WHERE id = ?")->execute([$asset['id']]);
        $this->assertSame(2, claim_asset($this->pdo, $asset['id'])['attempts']);
    }

    public function testRateLimitIsRetriedWithBackoffUntilItWorks(): void
    {
        $asset = $this->makeAsset($this->makeUser(), 'ratelimit_blue_mug.png');

        $this->runWorker(1);
        $first = $this->asset($asset['id']);
        $this->assertSame('RETRYING', $first['status']);
        $this->assertStringContainsString('RESOURCE_EXHAUSTED', $first['error']);
        $this->assertGreaterThan(time() + 5, strtotime($first['next_attempt_at']), 'waits before trying again');
        $this->assertSame(0, $this->runWorker(1), 'nothing is picked up during the backoff');

        $this->skipBackoff($asset['id']);
        $this->runWorker(1);
        $this->assertSame('RETRYING', $this->asset($asset['id'])['status']);

        $this->skipBackoff($asset['id']);
        $this->runWorker(1);
        $done = $this->asset($asset['id']);
        $this->assertSame('COMPLETED', $done['status']);
        $this->assertSame(3, $done['attempts']);
        $this->assertNull($done['error']);
    }

    public function testBackoffDoublesEachTryAndIsCapped(): void
    {
        $this->assertSame([10, 20, 40, 80, 160, 300], array_map('retry_delay_seconds', [1, 2, 3, 4, 5, 9]));
    }

    public function testGivesUpAfterTooManyTemporaryErrors(): void
    {
        $asset = $this->makeAsset($this->makeUser(), 'mug.png');
        $alwaysBusy = new class implements AiClient {
            public function analyze(array $asset, string $bytes): array { throw new TransientAiError('RESOURCE_EXHAUSTED'); }
            public function embedText(string $text, string $taskType = 'RETRIEVAL_DOCUMENT'): ?array { return null; }
            public function embedImage(string $bytes, string $mime, string $hint = ''): ?array { return null; }
            public function embedTextForImages(string $text): ?array { return null; }
        };
        for ($i = 1; $i <= MAX_PROCESSING_ATTEMPTS; $i++) {
            $this->skipBackoff($asset['id']);
            run_poller($this->pdo, $this->storage(), $alwaysBusy, 1);
        }
        $failed = $this->asset($asset['id']);
        $this->assertSame('FAILED', $failed['status']);
        $this->assertStringContainsString('Gave up after 5 tries', $failed['error']);
    }

    public function testPermanentAiErrorFailsImmediately(): void
    {
        $asset = $this->makeAsset($this->makeUser(), 'corrupt_lamp.png');
        $this->runWorker();
        $failed = $this->asset($asset['id']);
        $this->assertSame('FAILED', $failed['status']);
        $this->assertSame(1, $failed['attempts']);
    }

    public function testDamagedImageFailsWithoutPayingForAnAiCall(): void
    {
        $asset = $this->makeAsset($this->makeUser(), 'fake.png', 'this is not really a png', 'image/png');
        $spy = new class implements AiClient {
            public int $calls = 0;
            public function analyze(array $asset, string $bytes): array { $this->calls++; return ['data' => [], 'model' => 'spy']; }
            public function embedText(string $text, string $taskType = 'RETRIEVAL_DOCUMENT'): ?array { return null; }
            public function embedImage(string $bytes, string $mime, string $hint = ''): ?array { return null; }
            public function embedTextForImages(string $text): ?array { return null; }
        };
        run_poller($this->pdo, $this->storage(), $spy, 1);
        $this->assertSame('FAILED', $this->asset($asset['id'])['status']);
        $this->assertStringContainsString('damaged', $this->asset($asset['id'])['error']);
        $this->assertSame(0, $spy->calls);
    }

    public function testMissingFileFailsInsteadOfRetryingForever(): void
    {
        $asset = $this->makeAsset($this->makeUser(), 'mug.png');
        $this->storage()->delete($asset['storage_uri']);
        $this->runWorker();
        $this->assertSame('FAILED', $this->asset($asset['id'])['status']);
    }

    public function testUnsupportedUploadIsRecordedButNotStoredOrCounted(): void
    {
        $user = $this->makeUser();
        $row = record_rejected_upload($this->pdo, $user, 'notes.txt', 'text/plain', 12, 'Unsupported file type (text/plain).');
        $this->assertSame('FAILED', $row['status']);
        $this->assertNull($row['storage_uri']);
        $this->assertSame(0, monthly_usage($this->pdo, $user));
        $this->assertSame(0, $this->runWorker(), 'the worker never touches it');
    }

    public function testMonthlyUsageAndRateLimitCounting(): void
    {
        $user = $this->makeUser();
        $this->makeAsset($user, 'a.png');
        $this->makeAsset($user, 'b.png');
        $this->assertSame(2, monthly_usage($this->pdo, $user));
        $this->assertSame(2, recent_upload_count($this->pdo, $user, 60));
        $this->pdo->exec("UPDATE assets SET created_at = NOW() - INTERVAL '40 days'");
        $this->assertSame(0, monthly_usage($this->pdo, $user), 'last month does not count');
    }

    public function testStatusCountsPerUser(): void
    {
        $user = $this->makeUser();
        $this->makeAsset($user, 'a.png');
        $this->makeAsset($user, 'corrupt.png');
        $this->runWorker();
        $counts = asset_status_counts($this->pdo, $user);
        $this->assertSame(1, $counts['COMPLETED']);
        $this->assertSame(1, $counts['FAILED']);
        $this->assertSame(0, $counts['PENDING']);
    }

    public function testOnlyTheOwnerCanSeeOrDeleteAnAsset(): void
    {
        $owner = $this->makeUser('owner@example.com');
        $other = $this->makeUser('other@example.com');
        $asset = $this->makeAsset($owner, 'mug.png');

        $this->assertNull(find_asset($this->pdo, $asset['id'], $other));
        $this->assertFalse(delete_asset($this->pdo, $this->storage(), $asset['id'], $other));
        $this->assertTrue(delete_asset($this->pdo, $this->storage(), $asset['id'], $owner));
        $this->assertNull(find_asset($this->pdo, $asset['id']));
        $this->expectException(BlobNotFound::class);
        $this->storage()->get($asset['storage_uri']);
    }
}
