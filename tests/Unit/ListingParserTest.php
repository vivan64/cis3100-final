<?php
// Gemini's JSON answer is cleaned into one fixed shape before it goes into the database.
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

final class ListingParserTest extends TestCase
{
    public function testJsonInsideMarkdownFencesIsDecoded(): void
    {
        $this->assertSame(['title' => 'Mug'], decode_model_json("```json\n{\"title\": \"Mug\"}\n```"));
        $this->assertSame(['title' => 'Mug'], decode_model_json("Sure! Here you go: {\"title\": \"Mug\"} Hope that helps."));
        $this->assertNull(decode_model_json('I cannot help with that.'));
    }

    public function testTagsAreLowercasedDeduplicatedAndCappedAtThirteen(): void
    {
        $tags = array_merge(['Shoes', 'shoes', ' Red '], array_map(fn($i) => "tag{$i}", range(1, 20)));
        $listing = normalize_listing(['title' => 'x', 'tags' => $tags], 'photo_listing');
        $this->assertSame(['shoes', 'red', 'tag1'], array_slice($listing['tags'], 0, 3));
        $this->assertCount(13, $listing['tags']);
    }

    public function testTitleIsCutToTheMarketplaceLimit(): void
    {
        $long = str_repeat('Vintage Leather Jacket ', 20);
        $this->assertSame(80, mb_strlen(normalize_listing(['title' => $long], 'photo_listing', 'ebay')['title']));
        $this->assertSame(140, mb_strlen(normalize_listing(['title' => $long], 'photo_listing', 'etsy')['title']));
    }

    public function testMissingOrWrongTypedFieldsGetSafeDefaults(): void
    {
        $listing = normalize_listing(['title' => ['not', 'a', 'string'], 'tags' => 'red, shoes', 'condition' => 'mint!!', 'confidence' => 7], 'photo_listing');
        $this->assertSame('Untitled item', $listing['title']);
        $this->assertSame(['red', 'shoes'], $listing['tags']);
        $this->assertSame('unknown', $listing['condition']);
        $this->assertSame(1.0, $listing['confidence']);
        $this->assertSame([], $listing['specs']);
    }

    public function testPriceRangeIsSortedAndZeroMeansUnknown(): void
    {
        $swapped = normalize_listing(['suggested_price' => ['low' => 50, 'high' => 20, 'currency' => 'usd']], 'photo_listing');
        $this->assertSame(['low' => 20.0, 'high' => 50.0, 'currency' => 'USD'], $swapped['suggested_price']);
        $zero = normalize_listing(['suggested_price' => ['low' => 0, 'high' => 0]], 'photo_listing');
        $this->assertNull($zero['suggested_price']['low']);
    }

    public function testSpecsAcceptBothObjectAndListForms(): void
    {
        $object = normalize_listing(['specs' => ['Voltage' => '20V', 'Weight' => '3.5 lb']], 'spec_sheet');
        $list = normalize_listing(['specs' => [['name' => 'Voltage', 'value' => '20V']]], 'spec_sheet');
        $this->assertSame(['Voltage' => '20V', 'Weight' => '3.5 lb'], $object['specs']);
        $this->assertSame(['Voltage' => '20V'], $list['specs']);
    }

    public function testPromptAsksForJsonAndUsesTheMarketplaceStyle(): void
    {
        $prompt = listing_prompt(['service' => 'voice_listing', 'marketplace' => 'etsy', 'filename' => 'note.mp3']);
        $this->assertStringContainsString('Reply with ONLY one JSON object', $prompt);
        $this->assertStringContainsString('Etsy', $prompt);
        $this->assertStringContainsString('Transcribe it', $prompt);
    }

    public function testSearchTextIncludesTheImportantFields(): void
    {
        $text = listing_embedding_text(normalize_listing(['title' => 'Red Sneakers', 'category' => 'Shoes', 'tags' => ['canvas']], 'photo_listing'));
        $this->assertStringContainsString('Red Sneakers', $text);
        $this->assertStringContainsString('canvas', $text);
    }
}
