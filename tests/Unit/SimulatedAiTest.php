<?php
// The offline stand-in for Vertex AI used in LOCAL mode and these tests.
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

final class SimulatedAiTest extends TestCase
{
    private function cosine(array $a, array $b): float
    {
        return array_sum(array_map(fn($x, $y) => $x * $y, $a, $b));
    }

    public function testEmbeddingsHaveTheRealModelSizes(): void
    {
        $ai = new SimulatedAi();
        $this->assertCount(768, $ai->embedText('red sneakers'));
        $this->assertCount(1408, $ai->embedTextForImages('red sneakers'));
        $this->assertNull($ai->embedImage('%PDF', 'application/pdf'), 'only images get image embeddings');
    }

    public function testSimilarTextScoresHigherThanUnrelatedText(): void
    {
        $ai = new SimulatedAi();
        $query = $ai->embedText('red sneakers');
        $close = $this->cosine($query, $ai->embedText('Red Canvas Sneakers, shoes'));
        $far = $this->cosine($query, $ai->embedText('Blue ceramic coffee mug'));
        $this->assertGreaterThan($far, $close);
        $this->assertEqualsWithDelta(1.0, $this->cosine($query, $query), 0.0001);
    }

    public function testFilenameHintsBecomeTheListing(): void
    {
        $result = (new SimulatedAi())->analyze(['filename' => 'red_nike_sneakers.jpg', 'service' => 'photo_listing',
            'mime_type' => 'image/jpeg', 'attempts' => 1, 'marketplace' => 'ebay'], 'bytes');
        $this->assertSame('Red Nike Sneakers', $result['data']['title']);
        $this->assertStringContainsString('Shoes', $result['data']['category']);
        $this->assertSame(['red'], $result['data']['colors']);
    }

    public function testRatelimitFilesFailTwiceThenWork(): void
    {
        $ai = new SimulatedAi();
        $asset = ['filename' => 'ratelimit_mug.png', 'service' => 'photo_listing', 'mime_type' => 'image/png', 'marketplace' => 'general'];
        foreach ([1, 2] as $attempt) {
            try {
                $ai->analyze($asset + ['attempts' => $attempt], 'x');
                $this->fail('expected a simulated 429');
            } catch (TransientAiError $e) {
                $this->assertStringContainsString('RESOURCE_EXHAUSTED', $e->getMessage());
            }
        }
        $this->assertArrayHasKey('title', $ai->analyze($asset + ['attempts' => 3], 'x')['data']);
    }

    public function testCorruptFilesFailPermanently(): void
    {
        $this->expectException(PermanentAiError::class);
        (new SimulatedAi())->analyze(['filename' => 'corrupt.png', 'service' => 'photo_listing', 'mime_type' => 'image/png',
            'attempts' => 1, 'marketplace' => 'general'], 'x');
    }
}
