<?php

namespace App\Services;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;

class AvatarService
{
    private const MAX_DIMENSION = 8000;

    private const TARGET_SIZE = 256;

    /**
     * Validate, center-crop, resize, and store a user avatar under avatars/.
     *
     * @return array{avatar_path: string, avatar_storage_root: string|null}
     */
    public function processAndStore(UploadedFile $file, HubStorageService $storage): array
    {
        $realPath = $file->getRealPath();
        if ($realPath === false || ! is_file($realPath)) {
            throw new \RuntimeException('Could not read the uploaded image file.');
        }

        $root = $storage->currentRoot();
        $targetDir = rtrim($root, '/').'/avatars';
        if (! is_dir($targetDir) && ! @mkdir($targetDir, 0700, true) && ! is_dir($targetDir)) {
            throw new \RuntimeException('Could not create the avatars storage directory.');
        }

        $disk = $storage->diskForRoot($root);
        $storageRootValue = $storage->isDefaultPath($root) ? null : $root;

        // Guard against unsupported or oversized decompression-bomb images
        $info = @getimagesize($realPath);
        if (! is_array($info) || ($info[0] ?? 0) <= 0 || ($info[1] ?? 0) <= 0) {
            throw new \RuntimeException('Invalid image file. Upload a JPG, PNG, WebP, or GIF image.');
        }
        if ($info[0] > self::MAX_DIMENSION || $info[1] > self::MAX_DIMENSION) {
            throw new \RuntimeException('Image dimensions are too large (max '.self::MAX_DIMENSION.'×'.self::MAX_DIMENSION.' px).');
        }

        $detectedMime = strtolower((string) ($info['mime'] ?? $file->getMimeType() ?? ''));
        $allowedMimes = [
            'image/jpeg' => 'jpg',
            'image/jpg' => 'jpg',
            'image/png' => 'png',
            'image/webp' => 'webp',
            'image/gif' => 'gif',
        ];

        if (! isset($allowedMimes[$detectedMime])) {
            throw new \RuntimeException('Unsupported image type. Upload a JPG, PNG, WebP, or GIF image.');
        }

        // Fallback if GD is unavailable
        if (! function_exists('imagecreatefromstring') || ! function_exists('imagecreatetruecolor')) {
            $ext = $allowedMimes[$detectedMime];
            $filename = (string) Str::uuid().'.'.$ext;
            $stored = $storage->store('avatars', $file, $filename);
            if ($stored === false) {
                throw new \RuntimeException('Failed to store profile picture on disk.');
            }

            return [
                'avatar_path' => $stored['stored_path'],
                'avatar_storage_root' => $stored['storage_root'],
            ];
        }

        $raw = @file_get_contents($realPath);
        if ($raw === false || $raw === '') {
            throw new \RuntimeException('Could not read the uploaded image bytes.');
        }

        $src = @imagecreatefromstring($raw);
        unset($raw);
        if ($src === false) {
            throw new \RuntimeException('Could not decode that image. Upload a valid JPG, PNG, WebP, or GIF.');
        }

        // Fix phone photo rotation before cropping
        if ($detectedMime === 'image/jpeg' && function_exists('exif_read_data')) {
            $exif = @exif_read_data($realPath);
            if (is_array($exif) && isset($exif['Orientation'])) {
                $src = $this->applyExifOrientation($src, (int) $exif['Orientation']);
            }
        }

        $srcW = imagesx($src);
        $srcH = imagesy($src);
        $side = min($srcW, $srcH);
        $srcX = intdiv($srcW - $side, 2);
        $srcY = intdiv($srcH - $side, 2);
        $dstSize = min(self::TARGET_SIZE, max(1, $side));

        $dst = imagecreatetruecolor($dstSize, $dstSize);
        if ($dst === false) {
            throw new \RuntimeException('Could not allocate image canvas.');
        }

        $useWebp = function_exists('imagewebp');
        if ($useWebp) {
            imagealphablending($dst, false);
            imagesavealpha($dst, true);
            $transparent = imagecolorallocatealpha($dst, 0, 0, 0, 127);
            imagefilledrectangle($dst, 0, 0, $dstSize, $dstSize, $transparent);
        } else {
            $white = imagecolorallocate($dst, 255, 255, 255);
            imagefilledrectangle($dst, 0, 0, $dstSize, $dstSize, $white);
        }

        imagecopyresampled($dst, $src, 0, 0, $srcX, $srcY, $dstSize, $dstSize, $side, $side);

        ob_start();
        if ($useWebp) {
            $encoded = imagewebp($dst, null, 85);
            $ext = 'webp';
        } else {
            $encoded = imagejpeg($dst, null, 88);
            $ext = 'jpg';
        }
        $binary = ob_get_clean();

        if (! $encoded || ! is_string($binary) || $binary === '') {
            throw new \RuntimeException('Failed to encode the profile picture.');
        }

        $storedPath = 'avatars/'.Str::uuid().'.'.$ext;
        if (! $disk->put($storedPath, $binary)) {
            throw new \RuntimeException('Failed to save the profile picture on disk.');
        }

        return [
            'avatar_path' => $storedPath,
            'avatar_storage_root' => $storageRootValue,
        ];
    }

    public function delete(HubStorageService $storage, ?string $storageRoot, ?string $avatarPath): void
    {
        if ($avatarPath === null || trim($avatarPath) === '') {
            return;
        }

        $storage->deleteStored($storageRoot, $avatarPath);
    }

    public function safeMime(string $avatarPath): string
    {
        $ext = strtolower((string) pathinfo($avatarPath, PATHINFO_EXTENSION));

        return match ($ext) {
            'webp' => 'image/webp',
            'png' => 'image/png',
            'gif' => 'image/gif',
            default => 'image/jpeg',
        };
    }

    private function applyExifOrientation(\GdImage $image, int $orientation): \GdImage
    {
        switch ($orientation) {
            case 2:
                if (function_exists('imageflip')) {
                    imageflip($image, IMG_FLIP_HORIZONTAL);
                }
                break;
            case 3:
                $rotated = imagerotate($image, 180, 0);
                if ($rotated !== false) {
                    return $rotated;
                }
                break;
            case 4:
                if (function_exists('imageflip')) {
                    imageflip($image, IMG_FLIP_VERTICAL);
                }
                break;
            case 5:
                if (function_exists('imageflip')) {
                    imageflip($image, IMG_FLIP_VERTICAL);
                }
                $rotated = imagerotate($image, -90, 0);
                if ($rotated !== false) {
                    return $rotated;
                }
                break;
            case 6:
                $rotated = imagerotate($image, -90, 0);
                if ($rotated !== false) {
                    return $rotated;
                }
                break;
            case 7:
                if (function_exists('imageflip')) {
                    imageflip($image, IMG_FLIP_HORIZONTAL);
                }
                $rotated = imagerotate($image, -90, 0);
                if ($rotated !== false) {
                    return $rotated;
                }
                break;
            case 8:
                $rotated = imagerotate($image, 90, 0);
                if ($rotated !== false) {
                    return $rotated;
                }
                break;
        }

        return $image;
    }
}
