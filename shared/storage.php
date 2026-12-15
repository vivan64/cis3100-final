<?php
// Where uploaded files are kept.
//   LOCAL: a Docker volume shared by the app and worker containers (local://uploads/...)
//   CLOUD: a Google Cloud Storage bucket (gs://bucket/uploads/...). Each new object fires an
//          OBJECT_FINALIZE event into Pub/Sub, which is what wakes up the AI worker.
declare(strict_types=1);

/** Thrown when a stored file is gone for good (deleted), so retrying won't help. */
final class BlobNotFound extends RuntimeException
{
}

interface BlobStorage
{
    /** Save a local file under $key and return its URI. $metadata becomes custom object metadata. */
    public function put(string $key, string $localPath, string $mime, array $metadata = []): string;

    public function get(string $uri): string;

    public function delete(string $uri): void;
}

final class LocalBlobStorage implements BlobStorage
{
    public function __construct(private string $dir)
    {
    }

    public function put(string $key, string $localPath, string $mime, array $metadata = []): string
    {
        $path = $this->pathFor($key);
        if (!is_dir(dirname($path)) && !mkdir(dirname($path), 0775, true) && !is_dir(dirname($path))) {
            throw new RuntimeException('Could not create the upload folder.');
        }
        if (!copy($localPath, $path)) {
            throw new RuntimeException('Could not save the uploaded file.');
        }
        return 'local://' . $key;
    }

    public function get(string $uri): string
    {
        $path = $this->pathFor(self::keyFrom($uri));
        if (!is_file($path)) {
            throw new BlobNotFound('The uploaded file is missing from storage.');
        }
        return (string) file_get_contents($path);
    }

    public function delete(string $uri): void
    {
        $path = $this->pathFor(self::keyFrom($uri));
        if (is_file($path)) {
            unlink($path);
            @rmdir(dirname($path));   // remove the now-empty per-asset folder
        }
    }

    private static function keyFrom(string $uri): string
    {
        if (!str_starts_with($uri, 'local://')) {
            throw new InvalidArgumentException('Not a local storage URI.');
        }
        return substr($uri, strlen('local://'));
    }

    /** Refuse "../" tricks so a key can never point outside the upload folder. */
    private function pathFor(string $key): string
    {
        if ($key === '' || str_contains($key, '..') || str_starts_with($key, '/') || str_contains($key, "\0")) {
            throw new InvalidArgumentException('Bad storage key.');
        }
        return rtrim($this->dir, '/') . '/' . $key;
    }
}

final class GcsBlobStorage implements BlobStorage
{
    private ?object $bucketRef = null;

    public function __construct(private string $bucketName)
    {
        if ($bucketName === '') {
            throw new RuntimeException('GCS_BUCKET is not set.');
        }
    }

    /** Google's official Cloud Storage library. On Cloud Run it signs in with the service account automatically. */
    private function bucket(): object
    {
        if ($this->bucketRef === null) {
            $client = new \Google\Cloud\Storage\StorageClient(['projectId' => cfg('GCP_PROJECT')]);
            $this->bucketRef = $client->bucket($this->bucketName);
        }
        return $this->bucketRef;
    }

    public function put(string $key, string $localPath, string $mime, array $metadata = []): string
    {
        $handle = fopen($localPath, 'rb');
        if ($handle === false) {
            throw new RuntimeException('Could not read the uploaded file.');
        }
        $this->bucket()->upload($handle, [
            'name'     => $key,
            'metadata' => ['contentType' => $mime, 'metadata' => array_map('strval', $metadata)],
        ]);
        return 'gs://' . $this->bucketName . '/' . $key;
    }

    public function get(string $uri): string
    {
        $key = $this->keyFrom($uri);
        try {
            return $this->bucket()->object($key)->downloadAsString();
        } catch (\Google\Cloud\Core\Exception\NotFoundException $e) {
            throw new BlobNotFound('The uploaded file is missing from storage.', 0, $e);
        }
    }

    public function delete(string $uri): void
    {
        $key = $this->keyFrom($uri);
        try {
            $this->bucket()->object($key)->delete();
        } catch (\Google\Cloud\Core\Exception\NotFoundException $e) {
            // already gone
        }
    }

    private function keyFrom(string $uri): string
    {
        $prefix = 'gs://' . $this->bucketName . '/';
        if (!str_starts_with($uri, $prefix)) {
            throw new InvalidArgumentException('That file is not in this app\'s bucket.');
        }
        return substr($uri, strlen($prefix));
    }
}

/** The storage for the current mode. */
function blob_storage(): BlobStorage
{
    static $storage = null;
    return $storage ??= is_cloud()
        ? new GcsBlobStorage(cfg('GCS_BUCKET'))
        : new LocalBlobStorage(cfg('UPLOAD_DIR', APP_ROOT . '/storage/uploads'));
}

/** uploads/<user id>/<asset id>/<file name> */
function storage_key_for(int $userId, string $assetId, string $filename): string
{
    return 'uploads/' . $userId . '/' . $assetId . '/' . $filename;
}
