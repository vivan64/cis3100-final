<?php
// The CLOUD path: Cloud Storage OBJECT_FINALIZE -> Pub/Sub push -> ai-worker.
// 200 = ack (done or permanently failed), 503 = nack so Pub/Sub retries with backoff.
declare(strict_types=1);

final class PubSubPushTest extends DatabaseTestCase
{
    private function push(array $asset, array $attributes = []): string
    {
        $object = ['name' => substr($asset['storage_uri'], strlen('local://')), 'bucket' => 'test-bucket',
                   'contentType' => $asset['mime_type'], 'metadata' => ['assetId' => $asset['id']]];
        return json_encode([
            'message' => [
                'attributes' => $attributes + ['eventType' => 'OBJECT_FINALIZE', 'bucketId' => 'test-bucket', 'objectId' => $object['name']],
                'data' => base64_encode(json_encode($object)),
                'messageId' => '123',
            ],
            'subscription' => 'projects/demo/subscriptions/asset-uploads-push',
        ]);
    }

    private function handle(string $body): array
    {
        return handle_pubsub_push($this->pdo, $body, $this->storage(), $this->ai(), 'test-bucket');
    }

    public function testFinalizeEventProcessesTheAsset(): void
    {
        $asset = $this->makeAsset($this->makeUser(), 'leather_wallet.png');
        [$status, $body] = $this->handle($this->push($asset));
        $this->assertSame(200, $status);
        $this->assertSame('completed', $body['result']);
        $this->assertSame('COMPLETED', $this->asset($asset['id'])['status']);
    }

    public function testDuplicateDeliveryIsAcknowledgedWithoutReprocessing(): void
    {
        $asset = $this->makeAsset($this->makeUser(), 'leather_wallet.png');
        $this->handle($this->push($asset));
        [$status, $body] = $this->handle($this->push($asset));
        $this->assertSame(200, $status);
        $this->assertSame('skipped', $body['result']);
        $this->assertSame(1, $this->asset($asset['id'])['attempts']);
    }

    public function testRateLimitAsksPubSubToRetry(): void
    {
        $asset = $this->makeAsset($this->makeUser(), 'ratelimit_wallet.png');
        [$status] = $this->handle($this->push($asset));
        $this->assertSame(503, $status);
        $this->assertSame('RETRYING', $this->asset($asset['id'])['status']);

        $this->handle($this->push($asset));                // second delivery: still rate limited
        [$status] = $this->handle($this->push($asset));    // third: works
        $this->assertSame(200, $status);
        $this->assertSame('COMPLETED', $this->asset($asset['id'])['status']);
    }

    public function testPermanentFailureIsAcknowledgedSoItIsNotRetriedForever(): void
    {
        $asset = $this->makeAsset($this->makeUser(), 'corrupt_wallet.png');
        [$status, $body] = $this->handle($this->push($asset));
        $this->assertSame(200, $status);
        $this->assertSame('failed', $body['result']);
    }

    public function testDeliveryWhileAnotherWorkerIsBusyIsNacked(): void
    {
        $asset = $this->makeAsset($this->makeUser(), 'leather_wallet.png');
        claim_asset($this->pdo, $asset['id']);
        [$status, $body] = $this->handle($this->push($asset));
        $this->assertSame(503, $status);
        $this->assertSame('busy', $body['result']);
    }

    public function testOtherEventsBucketsAndGarbageAreIgnored(): void
    {
        $asset = $this->makeAsset($this->makeUser(), 'leather_wallet.png');
        $this->assertSame('ignored', $this->handle($this->push($asset, ['eventType' => 'OBJECT_DELETE']))[1]['result']);
        $this->assertSame('ignored', $this->handle($this->push($asset, ['bucketId' => 'evil-bucket']))[1]['result']);
        $this->assertSame([200, ['result' => 'ignored', 'reason' => 'not a Pub/Sub push message']], $this->handle('not json'));
        $this->assertSame('PENDING', $this->asset($asset['id'])['status']);
    }
}
