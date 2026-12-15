<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

final class StorageTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/listinglab-storage-test-' . bin2hex(random_bytes(4));
    }

    public function testPutGetDeleteRoundTrip(): void
    {
        $storage = new LocalBlobStorage($this->dir);
        $tmp = tempnam(sys_get_temp_dir(), 't');
        file_put_contents($tmp, 'hello');
        $uri = $storage->put('uploads/1/abc/hello.txt', $tmp, 'text/plain');
        unlink($tmp);

        $this->assertSame('local://uploads/1/abc/hello.txt', $uri);
        $this->assertSame('hello', $storage->get($uri));
        $storage->delete($uri);
        $this->expectException(BlobNotFound::class);
        $storage->get($uri);
    }

    public function testKeysCannotClimbOutOfTheUploadFolder(): void
    {
        $this->expectException(InvalidArgumentException::class);
        (new LocalBlobStorage($this->dir))->get('local://../../etc/passwd');
    }

    public function testCloudStorageOnlyReadsItsOwnBucket(): void
    {
        $this->expectException(InvalidArgumentException::class);
        (new GcsBlobStorage('my-bucket'))->get('gs://someone-elses-bucket/secret.jpg');
    }
}
