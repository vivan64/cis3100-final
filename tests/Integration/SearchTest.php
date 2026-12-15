<?php
// pgvector search: semantic (text) and cross-modal (text query vs. image vectors).
declare(strict_types=1);

final class SearchTest extends DatabaseTestCase
{
    public function testTextSearchRanksTheRightListingFirst(): void
    {
        $user = $this->makeUser();
        $sneakers = $this->makeAsset($user, 'red_canvas_sneakers.png');
        $this->makeAsset($user, 'blue_coffee_mug.png');
        $this->makeAsset($user, 'gold_necklace.png');
        $this->runWorker();

        $results = search_assets($this->pdo, $user, $this->ai(), 'sneakers');
        $this->assertSame($sneakers['id'], $results['text'][0]['id']);
        $this->assertSame($sneakers['id'], $results['visual'][0]['id'], 'cross-modal search finds the photo too');
        $this->assertGreaterThan(0, $results['text'][0]['score']);
    }

    public function testSearchNeverShowsSomeoneElsesListings(): void
    {
        $me = $this->makeUser('me@example.com');
        $them = $this->makeUser('them@example.com');
        $this->makeAsset($them, 'red_sneakers.png');
        $this->runWorker();
        $this->assertSame(['text' => [], 'visual' => []], search_assets($this->pdo, $me, $this->ai(), 'sneakers'));
    }

    public function testFindSimilarUsesTheImageVector(): void
    {
        $user = $this->makeUser();
        $red = $this->makeAsset($user, 'red_running_sneakers.png');
        $white = $this->makeAsset($user, 'white_running_sneakers.png');
        $this->makeAsset($user, 'ceramic_vase.png');
        $this->runWorker();

        $similar = similar_assets($this->pdo, $user, $red['id']);
        $this->assertSame($white['id'], $similar[0]['id']);
        $this->assertNotContains($red['id'], array_column($similar, 'id'), 'an item is not similar to itself');
    }

    public function testEmptyQueryReturnsNothing(): void
    {
        $this->assertSame(['text' => [], 'visual' => []], search_assets($this->pdo, $this->makeUser(), $this->ai(), '   '));
    }
}
