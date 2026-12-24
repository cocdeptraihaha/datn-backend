<?php

namespace App\Services\Ai;

use App\Models\Media;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * Produces small sanitized raster thumbnails from the tenant media library
 * without ever reading remote URLs. Files are read through the trusted
 * disk/path pair stored on the Media row, bounded in size and pixels, then
 * decoded and re-encoded as a fresh JPEG to strip metadata and payloads.
 */
class AiLayoutThumbnailer
{
    public const MAX_EDGE = 256;

    public const MAX_SOURCE_BYTES = 6 * 1024 * 1024;

    public const MAX_SOURCE_PIXELS = 12_000_000;

    public const MAX_OUTPUT_BYTES = 96 * 1024;

    public const MAX_PARTS = 8;

    public const MAX_TOTAL_BYTES = 384 * 1024;

    public const TIME_BUDGET_SECONDS = 2.0;

    /** @var array<int, string> */
    private const TRUSTED_DISKS = ['public', 'r2'];

    /** @var array<int, string> */
    private const ALLOWED_MIMES = ['image/jpeg', 'image/png', 'image/webp', 'image/gif'];

    /**
     * @return array{mime_type: string, data: string, width: int, height: int}|null
     */
    public function make(Media $media, ?float $deadline = null): ?array
    {
        foreach (['getimagesizefromstring', 'imagecreatefromstring', 'imagecreatetruecolor', 'imagecopyresampled', 'imagejpeg'] as $function) {
            if (! function_exists($function)) {
                return null;
            }
        }

        if ($deadline !== null && microtime(true) >= $deadline) {
            return null;
        }

        $diskName = $media->disk;
        $path = $media->path;

        if (! is_string($diskName) || ! in_array($diskName, self::TRUSTED_DISKS, true)) {
            return null;
        }

        if (! $this->isSafePath($path)) {
            return null;
        }

        $diskConfig = config('filesystems.disks.'.$diskName);

        if (! is_array($diskConfig)) {
            return null;
        }

        try {
            $disk = Storage::disk($diskName);

            if (! $disk->exists($path)) {
                return null;
            }

            $size = $disk->size($path);

            if (! is_int($size) || $size <= 0 || $size > self::MAX_SOURCE_BYTES) {
                return null;
            }

            $bytes = $disk->get($path);
        } catch (Throwable) {
            return null;
        }

        if (! is_string($bytes) || $bytes === '' || strlen($bytes) > self::MAX_SOURCE_BYTES) {
            return null;
        }

        $info = @getimagesizefromstring($bytes);

        if (! is_array($info)) {
            return null;
        }

        $width = (int) ($info[0] ?? 0);
        $height = (int) ($info[1] ?? 0);
        $mime = is_string($info['mime'] ?? null) ? strtolower($info['mime']) : '';

        if (
            $width <= 0
            || $height <= 0
            || $width * $height > self::MAX_SOURCE_PIXELS
            || ! in_array($mime, self::ALLOWED_MIMES, true)
        ) {
            return null;
        }

        $source = @imagecreatefromstring($bytes);

        if ($source === false) {
            return null;
        }

        $target = null;

        try {
            $scale = min(1.0, self::MAX_EDGE / max($width, $height));
            $targetWidth = max(1, (int) round($width * $scale));
            $targetHeight = max(1, (int) round($height * $scale));
            $target = imagecreatetruecolor($targetWidth, $targetHeight);

            if ($target === false) {
                return null;
            }

            $white = imagecolorallocate($target, 255, 255, 255);

            if ($white !== false) {
                imagefill($target, 0, 0, $white);
            }

            if (! imagecopyresampled($target, $source, 0, 0, 0, 0, $targetWidth, $targetHeight, $width, $height)) {
                return null;
            }

            ob_start();
            $encoded = @imagejpeg($target, null, 70);
            $output = (string) ob_get_clean();

            if (! $encoded || $output === '' || strlen($output) > self::MAX_OUTPUT_BYTES) {
                return null;
            }

            return [
                'mime_type' => 'image/jpeg',
                'data' => $output,
                'width' => $width,
                'height' => $height,
            ];
        } catch (Throwable) {
            if (ob_get_level() > 0) {
                ob_end_clean();
            }

            return null;
        } finally {
            if ($target instanceof \GdImage) {
                imagedestroy($target);
            }

            if ($source instanceof \GdImage) {
                imagedestroy($source);
            }
        }
    }

    public function isSafePath(mixed $path): bool
    {
        if (! is_string($path) || $path === '' || strlen($path) > 500) {
            return false;
        }

        if (preg_match('/[\x00-\x1F\x7F]/', $path) === 1) {
            return false;
        }

        if (str_starts_with($path, '/') || str_contains($path, '\\') || str_contains($path, '://') || str_contains($path, ':')) {
            return false;
        }

        if (str_contains($path, '?') || str_contains($path, '#')) {
            return false;
        }

        foreach (explode('/', $path) as $segment) {
            if ($segment === '' || $segment === '.' || $segment === '..') {
                return false;
            }
        }

        return true;
    }
}
