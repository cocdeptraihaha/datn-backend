<?php

namespace App\Services\Fashion;

use Aws\S3\S3Client;
use GuzzleHttp\Promise\Utils as PromiseUtils;
use RuntimeException;
use Throwable;

class FashionR2Uploader
{
    public const DEFAULT_CONCURRENCY = 8;

    private ?object $client = null;

    public function useClient(object $client): static
    {
        $this->client = $client;

        return $this;
    }

    public static function objectKey(string $tenantId, string $hash): string
    {
        return 'tenants/'.$tenantId.'/media/fashion/'.$hash.'.webp';
    }

    /**
     * Upload files with bounded concurrency and verify every result before returning.
     *
     * @param  array<string, array{path: string, hash: string, size: int}>  $files  keyed by hash
     * @return array{uploaded: int, keys: array<int, string>}
     */
    public function preupload(string $tenantId, array $files, int $concurrency = self::DEFAULT_CONCURRENCY): array
    {
        if ($files === []) {
            return ['uploaded' => 0, 'keys' => []];
        }

        $bucket = config('filesystems.disks.r2.bucket');

        if (! is_string($bucket) || trim($bucket) === '') {
            throw new RuntimeException('R2 upload requires the r2 disk bucket (R2_BUCKET) to be configured.');
        }

        $concurrency = max(1, min(32, $concurrency));
        $client = $this->client();
        $uploaded = [];
        $failures = [];

        foreach (array_chunk($files, $concurrency, true) as $chunk) {
            $promises = [];
            $batchKeys = [];

            foreach ($chunk as $hash => $file) {
                $key = self::objectKey($tenantId, (string) $hash);
                $contents = @file_get_contents($file['path']);

                if ($contents === false) {
                    $failures[$key] = 'could not read source file';

                    continue;
                }

                try {
                    $promises[] = $client->putObjectAsync([
                        'Bucket' => $bucket,
                        'Key' => $key,
                        'Body' => $contents,
                        'ContentType' => 'image/webp',
                        'CacheControl' => 'public, max-age=31536000, immutable',
                    ]);
                    $batchKeys[] = $key;
                } catch (Throwable $exception) {
                    $failures[$key] = $exception->getMessage();
                }
            }

            $results = $promises === [] ? [] : $this->settlePromises($promises);

            foreach ($results as $index => $outcome) {
                $key = $batchKeys[$index];
                $value = null;

                if (($outcome['state'] ?? null) === 'fulfilled') {
                    $value = $outcome['value'] ?? null;
                }

                if (! $this->isVerifiedResult($value)) {
                    $reason = $outcome['reason'] ?? null;
                    $failures[$key] = $reason instanceof Throwable
                        ? $reason->getMessage()
                        : 'upload result could not be verified';

                    continue;
                }

                $uploaded[] = $key;
            }

            if ($failures !== []) {
                $summary = array_slice($failures, 0, 5, true);
                $lines = [];

                foreach ($summary as $key => $message) {
                    $lines[] = $key.': '.$message;
                }

                throw new RuntimeException(
                    'Fashion R2 preupload failed for '.count($failures).' file(s): '.implode('; ', $lines)
                );
            }
        }

        return ['uploaded' => count($uploaded), 'keys' => $uploaded];
    }

    /**
     * @param  array<int, mixed>  $promises
     * @return array<int, array<string, mixed>>
     */
    protected function settlePromises(array $promises): array
    {
        return PromiseUtils::settle($promises)->wait();
    }

    private function client(): object
    {
        if ($this->client !== null) {
            return $this->client;
        }

        $config = (array) config('filesystems.disks.r2', []);
        $clientConfig = [
            'version' => 'latest',
            'region' => $config['region'] ?? 'auto',
        ];

        if (! empty($config['endpoint'])) {
            $clientConfig['endpoint'] = $config['endpoint'];
        }

        if (! empty($config['use_path_style_endpoint'])) {
            $clientConfig['use_path_style_endpoint'] = (bool) $config['use_path_style_endpoint'];
        }

        if (! empty($config['key']) && ! empty($config['secret'])) {
            $clientConfig['credentials'] = ['key' => $config['key'], 'secret' => $config['secret']];

            if (! empty($config['token'])) {
                $clientConfig['credentials']['token'] = $config['token'];
            }
        }

        $this->client = new S3Client($clientConfig);

        return $this->client;
    }

    private function isVerifiedResult(mixed $result): bool
    {
        if (is_object($result) && method_exists($result, 'get')) {
            $metadata = $result->get('@metadata');
            $statusCode = is_array($metadata) ? ($metadata['statusCode'] ?? null) : null;

            if (is_int($statusCode)) {
                return $statusCode >= 200 && $statusCode < 300;
            }

            return $result->get('ETag') !== null;
        }

        if (is_array($result)) {
            $metadata = $result['@metadata'] ?? null;
            $statusCode = is_array($metadata) ? ($metadata['statusCode'] ?? null) : null;

            if (is_int($statusCode)) {
                return $statusCode >= 200 && $statusCode < 300;
            }

            return isset($result['ETag']);
        }

        return false;
    }
}
