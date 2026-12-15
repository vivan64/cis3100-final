<?php
// Reading the asset id out of a Cloud Storage -> Pub/Sub notification.
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

final class PubSubEventTest extends TestCase
{
    private const ID = '0b6f3c1e-8f2a-4d6b-9c1e-2a3b4c5d6e7f';

    public function testIdComesFromTheObjectMetadata(): void
    {
        $this->assertSame(self::ID, asset_id_from_gcs_event([], ['metadata' => ['assetId' => self::ID]]));
    }

    public function testIdFallsBackToTheObjectPath(): void
    {
        $this->assertSame(self::ID, asset_id_from_gcs_event(['objectId' => 'uploads/12/' . self::ID . '/shoe.jpg'], []));
    }

    public function testJunkIsIgnored(): void
    {
        $this->assertNull(asset_id_from_gcs_event(['objectId' => 'something/else.jpg'], ['metadata' => ['assetId' => "x' OR 1=1"]]));
    }
}
