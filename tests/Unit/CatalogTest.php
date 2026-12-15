<?php
// The service catalog: which file types we accept and which AI service handles them.
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

final class CatalogTest extends TestCase
{
    public function testEachSupportedTypeMapsToTheRightService(): void
    {
        $this->assertSame('photo_listing', service_for_mime('image/jpeg'));
        $this->assertSame('photo_listing', service_for_mime('image/png'));
        $this->assertSame('spec_sheet', service_for_mime('application/pdf'));
        $this->assertSame('voice_listing', service_for_mime('audio/mpeg'));
        $this->assertSame('video_listing', service_for_mime('video/mp4'));
    }

    public function testBrowserSpellingsAreNormalized(): void
    {
        $this->assertSame('audio/wav', normalize_mime('audio/x-wav'));
        $this->assertSame('audio/mp4', normalize_mime('audio/x-m4a'));
        $this->assertSame('image/jpeg', normalize_mime('IMAGE/JPG'));
        $this->assertSame('voice_listing', service_for_mime('audio/x-wav; codecs=1'));
    }

    public function testUnsupportedTypesAreRejected(): void
    {
        foreach (['text/plain', 'application/zip', 'application/x-msdownload', 'image/gif', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document'] as $mime) {
            $this->assertNull(service_for_mime($mime), $mime);
        }
    }

    public function testPlansGetBiggerAndOnlyPaidPlansExportCsv(): void
    {
        $plans = plan_catalog();
        $this->assertLessThan($plans['pro']['monthly_assets'], $plans['free']['monthly_assets']);
        $this->assertLessThan($plans['business']['monthly_assets'], $plans['pro']['monthly_assets']);
        $this->assertFalse($plans['free']['csv_export']);
        $this->assertTrue($plans['pro']['csv_export']);
        $this->assertSame('Starter', plan_info('not-a-plan')['name'], 'unknown plans fall back to the free one');
    }

    public function testEveryMarketplaceHasATitleLimitAndStyle(): void
    {
        foreach (marketplaces() as $key => $m) {
            $this->assertGreaterThan(0, $m['title_max'], $key);
            $this->assertNotSame('', $m['style'], $key);
        }
        $this->assertSame(80, marketplaces()['ebay']['title_max']);
    }
}
