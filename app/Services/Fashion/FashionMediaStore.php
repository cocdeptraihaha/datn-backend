<?php

namespace App\Services\Fashion;

use App\Models\Media;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;

class FashionMediaStore
{
    public const LOCAL_DIRECTORY = 'fashion-demo-media';

    /**
     * @var array<string, Media>
     */
    private array $cache = [];

    /**
     * @var array<string, true>
     */
    private array $preuploaded = [];

    public function flush(): void
    {
        $this->cache = [];
        $this->preuploaded = [];
    }

    /**
     * @param  array<int, string>  $keys
     */
    public function markPreuploaded(array $keys): void
    {
        foreach ($keys as $key) {
            $this->preuploaded[$key] = true;
        }
    }

    /**
     * Store one validated WebP file for a tenant, deduplicating by file content.
     *
     * @param  array{path: string, hash: string, size: int}  $file
     * @return array{media: Media, created: bool}
     */
    public function store(string $tenantId, bool $r2, array $file, string $altText): array
    {
        $key = $tenantId.'|'.($r2 ? 'r2' : 'public').'|'.$file['hash'];

        if (isset($this->cache[$key])) {
            return ['media' => $this->cache[$key], 'created' => false];
        }

        $media = $r2
            ? $this->storeR2($tenantId, $file, $altText)
            : $this->storeLocal($tenantId, $file, $altText);

        $this->cache[$key] = $media;

        return ['media' => $media, 'created' => (bool) $media->wasRecentlyCreated];
    }

    /**
     * @param  array{path: string, hash: string, size: int}  $file
     */
    private function storeLocal(string $tenantId, array $file, string $altText): Media
    {
        $relative = self::LOCAL_DIRECTORY.'/'.$tenantId.'/'.$file['hash'].'.webp';
        $root = $this->localRoot();
        $target = $root.'/'.$tenantId.'/'.$file['hash'].'.webp';

        File::ensureDirectoryExists(dirname($target));

        if (! File::isFile($target) && ! File::copy($file['path'], $target)) {
            throw new RuntimeException("Could not copy fashion media to {$target}.");
        }

        $size = (int) (File::size($target) ?: $file['size']);

        return Media::query()->firstOrCreate(
            ['disk' => 'public', 'path' => $relative],
            [
                'url' => url('/'.$relative),
                'mime_type' => 'image/webp',
                'size_bytes' => $size,
                'alt_text' => $this->altText($altText),
            ],
        );
    }

    /**
     * @param  array{path: string, hash: string, size: int}  $file
     */
    private function storeR2(string $tenantId, array $file, string $altText): Media
    {
        $bucket = config('filesystems.disks.r2.bucket');

        if (! is_string($bucket) || trim($bucket) === '') {
            throw new RuntimeException('R2 media upload requires the r2 disk bucket (R2_BUCKET) to be configured.');
        }

        $path = FashionR2Uploader::objectKey($tenantId, $file['hash']);
        $existing = Media::query()->where('disk', 'r2')->where('path', $path)->first();

        if ($existing !== null) {
            return $existing;
        }

        $disk = Storage::disk('r2');

        if (! isset($this->preuploaded[$path]) && ! $disk->exists($path)) {
            $contents = File::get($file['path']);

            if ($disk->put($path, $contents) === false) {
                throw new RuntimeException("Could not upload fashion media to r2 path {$path}.");
            }
        }

        return Media::query()->firstOrCreate(
            ['disk' => 'r2', 'path' => $path],
            [
                'url' => $disk->url($path),
                'mime_type' => 'image/webp',
                'size_bytes' => (int) $file['size'],
                'alt_text' => $this->altText($altText),
            ],
        );
    }

    private function localRoot(): string
    {
        $configured = config('fashion.public_media_root');

        $root = is_string($configured) && trim($configured) !== ''
            ? $configured
            : public_path(self::LOCAL_DIRECTORY);

        return rtrim(str_replace('\\', '/', $root), '/');
    }

    private function altText(string $altText): string
    {
        $trimmed = trim($altText);

        return $trimmed === '' ? 'Fashion demo' : Str::limit($trimmed, 250, '');
    }
}
