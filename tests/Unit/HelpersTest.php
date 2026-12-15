<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

final class HelpersTest extends TestCase
{
    public function testUploadedFileNamesCannotEscapeTheirFolder(): void
    {
        $this->assertSame('passwd', safe_filename('../../etc/passwd'));
        $this->assertSame('evil.php.jpg', safe_filename('C:\\temp\\evil.php.jpg'));
        $this->assertSame('my_photo_.jpg', safe_filename('my<photo>.jpg'));
        $this->assertSame('file', safe_filename('...'));
        $this->assertLessThanOrEqual(120, strlen(safe_filename(str_repeat('a', 300) . '.jpeg')));
        $this->assertStringEndsWith('.jpeg', safe_filename(str_repeat('a', 300) . '.jpeg'));
    }

    public function testUuidsAreVersion4AndValidated(): void
    {
        $id = uuid_v4();
        $this->assertTrue(is_uuid($id));
        $this->assertSame('4', $id[14]);
        $this->assertFalse(is_uuid("1' OR '1'='1"));
        $this->assertNotSame($id, uuid_v4());
    }

    public function testVectorsAreFormattedForPgvector(): void
    {
        $this->assertSame('[0.5,-0.25,0,1]', vector_literal([0.5, -0.25, 0.0, 1]));
        $this->assertNull(vector_literal(null));
        $this->assertNull(vector_literal([]));
    }

    public function testCsvCellsCannotRunSpreadsheetFormulas(): void
    {
        $this->assertSame("'=HYPERLINK(\"x\")", csv_safe('=HYPERLINK("x")'));
        $this->assertSame("'+1", csv_safe('+1'));
        $this->assertSame('Red Shoes', csv_safe('Red Shoes'));
    }

    public function testStorageKeysAreGroupedByUserAndAsset(): void
    {
        $this->assertSame('uploads/7/abc/shoe.jpg', storage_key_for(7, 'abc', 'shoe.jpg'));
    }
}
