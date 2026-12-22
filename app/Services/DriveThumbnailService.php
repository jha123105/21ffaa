<?php

namespace App\Services;

use App\Models\DriveFile;
use App\Support\UploadLimits;
use Illuminate\Support\Str;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

class DriveThumbnailService
{
    private const MAX_DIM = 420;
    private const MISS_TTL_SECONDS = 86400; // 24 hours
    private const MAX_OFFICE_BYTES = 26214400; // 25 MB
    private const MAX_GD_PIXELS = 40000000; // 40 MP

    private const IMAGE_EXTS = ['jpg', 'jpeg', 'png', 'gif', 'webp', 'bmp', 'avif', 'heic', 'heif', 'tif', 'tiff'];
    private const VIDEO_EXTS = ['mp4', 'webm', 'mov', 'mkv', 'avi', 'm4v', '3gp', 'wmv', 'flv', 'ts', 'ogv'];
    private const AUDIO_EXTS = ['mp3', 'm4a', 'flac', 'wav', 'ogg', 'opus', 'aac', 'wma'];
    private const PDF_EXTS = ['pdf'];
    private const OFFICE_EXTS = ['doc', 'docx', 'odt', 'rtf', 'xls', 'xlsx', 'ods', 'ppt', 'pptx', 'odp'];
    private const ARCHIVE_EXTS = ['zip', 'rar', '7z', 'tar', 'gz', 'tgz', 'bz2', 'xz', 'iso'];
    private const SNIPPET_EXTS = [
        'txt', 'md', 'markdown', 'csv', 'tsv', 'json', 'log',
        'js', 'mjs', 'cjs', 'ts', 'tsx', 'jsx', 'vue', 'php', 'py',
        'rb', 'go', 'rs', 'java', 'c', 'h', 'cpp', 'css', 'scss',
        'html', 'htm', 'xml', 'sql', 'sh', 'bash', 'yml', 'yaml',
        'ini', 'conf', 'cfg', 'toml',
    ];

    /** @var array<string, string|null> */
    private array $binCache = [];

    public function __construct(private readonly HubStorageService $storage) {}

    public function capabilities(): array
    {
        return [
            'gd' => extension_loaded('gd') && function_exists('imagecreatetruecolor'),
            'exif' => extension_loaded('exif') && function_exists('exif_read_data'),
            'imagick' => extension_loaded('imagick') && class_exists(\Imagick::class),
            'ffmpeg' => $this->binary('ffmpeg') !== null,
            'pdftoppm' => $this->binary('pdftoppm') !== null,
            'libreoffice' => $this->libreOfficeBinary() !== null,
        ];
    }

    public function category(DriveFile $file): string
    {
        $ext = $this->ext($file);
        $mime = strtolower((string) $file->mime_type);

        if ($ext === 'svg' || $mime === 'image/svg+xml' || str_starts_with($mime, 'image/') || in_array($ext, self::IMAGE_EXTS, true)) {
            return 'image';
        }
        if (str_starts_with($mime, 'video/') || in_array($ext, self::VIDEO_EXTS, true)) {
            return 'video';
        }
        if (str_starts_with($mime, 'audio/') || in_array($ext, self::AUDIO_EXTS, true)) {
            return 'audio';
        }
        if ($mime === 'application/pdf' || in_array($ext, self::PDF_EXTS, true) || in_array($ext, self::OFFICE_EXTS, true)) {
            return 'document';
        }
        if (
            in_array($ext, self::ARCHIVE_EXTS, true)
            || str_contains($mime, 'zip')
            || str_contains($mime, 'x-tar')
            || str_contains($mime, 'x-rar')
            || str_contains($mime, 'x-7z')
            || str_contains($mime, 'gzip')
        ) {
            return 'archive';
        }
        if (
            in_array($ext, self::SNIPPET_EXTS, true)
            || str_starts_with($mime, 'text/')
            || in_array($mime, ['application/json', 'application/xml', 'application/javascript'], true)
        ) {
            return 'code';
        }

        return 'other';
    }

    public function canAttemptThumbnail(DriveFile $file): bool
    {
        if ((int) $file->size <= 0) {
            return false;
        }

        $ext = $this->ext($file);
        $mime = strtolower((string) $file->mime_type);

        // Strictly avoid rasterizing or inlining SVG / HTML
        if (in_array($ext, ['svg', 'html', 'htm'], true) || in_array($mime, ['image/svg+xml', 'text/html'], true)) {
            return false;
        }

        $caps = $this->capabilities();

        if (in_array($ext, self::IMAGE_EXTS, true) || str_starts_with($mime, 'image/')) {
            return $caps['gd'] || $caps['imagick'] || $caps['ffmpeg'];
        }
        if ($mime === 'application/pdf' || in_array($ext, self::PDF_EXTS, true)) {
            return $caps['pdftoppm'] || $caps['imagick'];
        }
        if (in_array($ext, self::VIDEO_EXTS, true) || str_starts_with($mime, 'video/')) {
            return $caps['ffmpeg'];
        }
        if (in_array($ext, self::AUDIO_EXTS, true) || str_starts_with($mime, 'audio/')) {
            return $caps['ffmpeg'];
        }
        if (in_array($ext, self::OFFICE_EXTS, true)) {
            return $caps['libreoffice']
                && ($caps['pdftoppm'] || $caps['imagick'])
                && (int) $file->size <= self::MAX_OFFICE_BYTES;
        }

        return false;
    }

    public function hasThumbnailCandidate(DriveFile $file): bool
    {
        if (! $this->canAttemptThumbnail($file)) {
            return false;
        }

        $base = $this->cacheBase($file);
        if (is_file($base.'.jpg') || is_file($base.'.png')) {
            return true;
        }

        $miss = $base.'.miss';
        if (is_file($miss) && (int) @filemtime($miss) + self::MISS_TTL_SECONDS > time()) {
            return false;
        }

        return true;
    }

    /**
     * @return array{path: string, mime: string}|null
     */
    public function getOrCreate(DriveFile $file): ?array
    {
        if (! $this->canAttemptThumbnail($file)) {
            return null;
        }

        $dir = $this->cacheDirFor($file);
        if (! $dir) {
            return null;
        }

        $base = $dir.'/'.$this->cacheKey($file);

        if (is_file($base.'.jpg') && (int) @filesize($base.'.jpg') > 0) {
            return ['path' => $base.'.jpg', 'mime' => 'image/jpeg'];
        }
        if (is_file($base.'.png') && (int) @filesize($base.'.png') > 0) {
            return ['path' => $base.'.png', 'mime' => 'image/png'];
        }

        $miss = $base.'.miss';
        if (is_file($miss) && (int) @filemtime($miss) + self::MISS_TTL_SECONDS > time()) {
            return null;
        }

        $disk = $this->storage->diskForRecord($file);
        if (! $disk->exists($file->stored_path)) {
            return null;
        }

        $sourcePath = $disk->path($file->stored_path);
        $ext = $this->ext($file);
        $mime = strtolower((string) $file->mime_type);
        $result = null;

        if (in_array($ext, self::IMAGE_EXTS, true) || str_starts_with($mime, 'image/')) {
            $result = $this->renderImage($sourcePath, $mime, $base);
        } elseif ($mime === 'application/pdf' || in_array($ext, self::PDF_EXTS, true)) {
            $result = $this->renderPdf($sourcePath, $base);
        } elseif (in_array($ext, self::VIDEO_EXTS, true) || str_starts_with($mime, 'video/')) {
            $result = $this->renderVideo($sourcePath, $base);
        } elseif (in_array($ext, self::AUDIO_EXTS, true) || str_starts_with($mime, 'audio/')) {
            $result = $this->renderAudioArt($sourcePath, $base);
        } elseif (in_array($ext, self::OFFICE_EXTS, true)) {
            $result = $this->renderOffice($sourcePath, $base);
        }

        if ($result !== null && is_file($result['path']) && (int) @filesize($result['path']) > 0) {
            @unlink($miss);

            return $result;
        }

        @file_put_contents($miss, (string) time());

        return null;
    }

    public function textSnippet(DriveFile $file): ?string
    {
        $ext = $this->ext($file);
        $mime = strtolower((string) $file->mime_type);

        $isText = in_array($ext, self::SNIPPET_EXTS, true)
            || (str_starts_with($mime, 'text/') && ! in_array($ext, ['svg'], true));

        if (! $isText || (int) $file->size <= 0) {
            return null;
        }

        $disk = $this->storage->diskForRecord($file);
        if (! $disk->exists($file->stored_path)) {
            return null;
        }

        $path = $disk->path($file->stored_path);
        $fp = @fopen($path, 'rb');
        if (! is_resource($fp)) {
            return null;
        }

        $raw = (string) @fread($fp, 1200);
        fclose($fp);

        if ($raw === '' || str_contains($raw, "\0")) {
            return null;
        }

        $clean = @mb_convert_encoding($raw, 'UTF-8', 'UTF-8') ?: '';
        $lines = preg_split("/\r\n|\r|\n/", $clean) ?: [];
        $out = [];

        foreach ($lines as $line) {
            $line = rtrim($line);
            if ($out === [] && trim($line) === '') {
                continue;
            }
            $out[] = Str::limit($line, 56, '…');
            if (count($out) >= 7) {
                break;
            }
        }

        return $out === [] ? null : implode("\n", $out);
    }

    public function deleteForFile(DriveFile $file): void
    {
        $dirs = array_unique([
            rtrim($this->storage->recordRoot($file), '/').'/.thumbnails',
            rtrim($this->storage->defaultRoot(), '/').'/.thumbnails',
        ]);

        foreach ($dirs as $dir) {
            if (! is_dir($dir)) {
                continue;
            }
            foreach (glob($dir.'/f'.$file->id.'_*') ?: [] as $path) {
                @unlink($path);
            }
        }
    }

    private function renderImage(string $sourcePath, string $mime, string $base): ?array
    {
        $gdResult = $this->renderImageWithGd($sourcePath, $mime, $base);
        if ($gdResult !== null) {
            return $gdResult;
        }

        $imagickResult = $this->renderWithImagick($sourcePath, $base, false);
        if ($imagickResult !== null) {
            return $imagickResult;
        }

        $ffmpeg = $this->binary('ffmpeg');
        if ($ffmpeg !== null) {
            $out = $base.'.jpg';
            if ($this->runFfmpegFrame($ffmpeg, $sourcePath, $out, '0')) {
                return ['path' => $out, 'mime' => 'image/jpeg'];
            }
        }

        return null;
    }

    private function renderImageWithGd(string $sourcePath, string $mime, string $base): ?array
    {
        if (! extension_loaded('gd')) {
            return null;
        }

        $info = @getimagesize($sourcePath);
        if ($info === false || empty($info[0]) || empty($info[1])) {
            return null;
        }

        [$srcW, $srcH, $imgType] = $info;
        if (($srcW * $srcH) > self::MAX_GD_PIXELS) {
            return null;
        }

        $memRaw = UploadLimits::phpMemoryLimitRaw();
        $memBytes = UploadLimits::iniBytes($memRaw);
        if ($memBytes > 0 && ($srcW * $srcH * 5) > (int) ($memBytes * 0.7)) {
            return null;
        }

        $src = match ($imgType) {
            IMAGETYPE_JPEG => @imagecreatefromjpeg($sourcePath),
            IMAGETYPE_PNG => @imagecreatefrompng($sourcePath),
            IMAGETYPE_GIF => @imagecreatefromgif($sourcePath),
            IMAGETYPE_WEBP => function_exists('imagecreatefromwebp') ? @imagecreatefromwebp($sourcePath) : false,
            IMAGETYPE_BMP => function_exists('imagecreatefrombmp') ? @imagecreatefrombmp($sourcePath) : false,
            default => (defined('IMAGETYPE_AVIF') && $imgType === IMAGETYPE_AVIF && function_exists('imagecreatefromavif'))
                ? @imagecreatefromavif($sourcePath)
                : false,
        };

        if (! $src) {
            return null;
        }

        try {
            if ($imgType === IMAGETYPE_JPEG && function_exists('exif_read_data')) {
                $exif = @exif_read_data($sourcePath);
                $orientation = (int) ($exif['Orientation'] ?? 1);
                $angle = match ($orientation) {
                    3 => 180,
                    6 => -90,
                    8 => 90,
                    default => 0,
                };
                if ($angle !== 0) {
                    $rotated = @imagerotate($src, $angle, 0);
                    if ($rotated) {
                        imagedestroy($src);
                        $src = $rotated;
                        $srcW = imagesx($src);
                        $srcH = imagesy($src);
                    }
                }
            }

            [$dstW, $dstH] = $this->fitBounds($srcW, $srcH, self::MAX_DIM);
            $dst = imagecreatetruecolor($dstW, $dstH);
            if (! $dst) {
                return null;
            }

            $preserveAlpha = in_array($imgType, [IMAGETYPE_PNG, IMAGETYPE_GIF, IMAGETYPE_WEBP], true)
                || in_array($mime, ['image/png', 'image/gif', 'image/webp'], true);

            try {
                if ($preserveAlpha) {
                    imagealphablending($dst, false);
                    imagesavealpha($dst, true);
                    $transparent = imagecolorallocatealpha($dst, 0, 0, 0, 127);
                    imagefilledrectangle($dst, 0, 0, $dstW, $dstH, $transparent);
                } else {
                    $white = imagecolorallocate($dst, 255, 255, 255);
                    imagefilledrectangle($dst, 0, 0, $dstW, $dstH, $white);
                }

                imagecopyresampled($dst, $src, 0, 0, 0, 0, $dstW, $dstH, $srcW, $srcH);

                if ($preserveAlpha) {
                    $out = $base.'.png';
                    if (@imagepng($dst, $out, 6) && is_file($out)) {
                        return ['path' => $out, 'mime' => 'image/png'];
                    }
                } else {
                    $out = $base.'.jpg';
                    if (@imagejpeg($dst, $out, 80) && is_file($out)) {
                        return ['path' => $out, 'mime' => 'image/jpeg'];
                    }
                }
            } finally {
                imagedestroy($dst);
            }
        } finally {
            imagedestroy($src);
        }

        return null;
    }

    private function renderPdf(string $sourcePath, string $base): ?array
    {
        $pdftoppm = $this->binary('pdftoppm');
        if ($pdftoppm !== null) {
            $tmpDir = $this->makeTempDir();
            if ($tmpDir !== null) {
                try {
                    $prefix = $tmpDir.'/page';
                    $process = new Process([
                        $pdftoppm, '-png', '-f', '1', '-l', '1',
                        '-singlefile', '-scale-to', (string) self::MAX_DIM,
                        $sourcePath, $prefix,
                    ]);
                    $process->setTimeout(10);
                    $process->run();

                    $pngPath = $prefix.'.png';
                    if ($process->isSuccessful() && is_file($pngPath) && (int) @filesize($pngPath) > 0) {
                        $converted = $this->pngToJpeg($pngPath, $base.'.jpg');
                        if ($converted !== null) {
                            return $converted;
                        }
                        if (@copy($pngPath, $base.'.png')) {
                            return ['path' => $base.'.png', 'mime' => 'image/png'];
                        }
                    }
                } catch (\Throwable) {
                    // Fall through to Imagick
                } finally {
                    $this->removeDir($tmpDir);
                }
            }
        }

        return $this->renderWithImagick($sourcePath, $base, true);
    }

    private function renderVideo(string $sourcePath, string $base): ?array
    {
        $ffmpeg = $this->binary('ffmpeg');
        if ($ffmpeg === null) {
            return null;
        }

        $out = $base.'.jpg';
        if ($this->runFfmpegFrame($ffmpeg, $sourcePath, $out, '1')) {
            return ['path' => $out, 'mime' => 'image/jpeg'];
        }
        if ($this->runFfmpegFrame($ffmpeg, $sourcePath, $out, '0')) {
            return ['path' => $out, 'mime' => 'image/jpeg'];
        }

        return null;
    }

    private function renderAudioArt(string $sourcePath, string $base): ?array
    {
        $ffmpeg = $this->binary('ffmpeg');
        if ($ffmpeg === null) {
            return null;
        }

        $out = $base.'.jpg';
        try {
            $process = new Process([
                $ffmpeg, '-hide_banner', '-loglevel', 'error', '-y',
                '-i', $sourcePath,
                '-an', '-map', '0:v:0', '-frames:v', '1',
                '-vf', "scale='min(".self::MAX_DIM.",iw)':-2",
                '-q:v', '5',
                $out,
            ]);
            $process->setTimeout(8);
            $process->run();

            if ($process->isSuccessful() && is_file($out) && (int) @filesize($out) > 0) {
                return ['path' => $out, 'mime' => 'image/jpeg'];
            }
        } catch (\Throwable) {
            // Ignore missing cover art
        }

        @unlink($out);

        return null;
    }

    private function renderOffice(string $sourcePath, string $base): ?array
    {
        $office = $this->libreOfficeBinary();
        if ($office === null) {
            return null;
        }

        $tmpDir = $this->makeTempDir();
        if ($tmpDir === null) {
            return null;
        }

        try {
            $profileDir = $tmpDir.'/lo-profile';
            @mkdir($profileDir, 0700, true);

            $process = new Process(
                [
                    $office,
                    '--headless',
                    '--norestore',
                    '--nolockcheck',
                    '-env:UserInstallation=file://'.$profileDir,
                    '--convert-to', 'pdf',
                    '--outdir', $tmpDir,
                    $sourcePath,
                ],
                null,
                ['HOME' => $tmpDir]
            );
            $process->setTimeout(12);
            $process->run();

            $pdfs = glob($tmpDir.'/*.pdf') ?: [];
            if ($process->isSuccessful() && $pdfs !== []) {
                return $this->renderPdf($pdfs[0], $base);
            }
        } catch (\Throwable) {
            // Fall through to clean icon card
        } finally {
            $this->removeDir($tmpDir);
        }

        return null;
    }

    private function renderWithImagick(string $sourcePath, string $base, bool $isPdf): ?array
    {
        if (! extension_loaded('imagick') || ! class_exists(\Imagick::class)) {
            return null;
        }

        $im = null;
        try {
            $im = new \Imagick;
            if ($isPdf) {
                $im->setResolution(120, 120);
            }
            $im->readImage($sourcePath.'[0]');

            if (method_exists($im, 'autoOrient')) {
                $im->autoOrient();
            }

            if ($isPdf) {
                $im->setImageBackgroundColor(new \ImagickPixel('white'));
                $im = $im->mergeImageLayers(\Imagick::LAYERMETHOD_FLATTEN);
            }

            $im->thumbnailImage(self::MAX_DIM, self::MAX_DIM, true);
            $im->setImageFormat('jpeg');
            $im->setImageCompressionQuality(80);

            $out = $base.'.jpg';
            if ($im->writeImage($out) && is_file($out) && (int) @filesize($out) > 0) {
                return ['path' => $out, 'mime' => 'image/jpeg'];
            }
        } catch (\Throwable) {
            return null;
        } finally {
            if ($im instanceof \Imagick) {
                $im->clear();
                $im->destroy();
            }
        }

        return null;
    }

    private function runFfmpegFrame(string $ffmpeg, string $sourcePath, string $out, string $seek): bool
    {
        @unlink($out);

        try {
            $process = new Process([
                $ffmpeg, '-hide_banner', '-loglevel', 'error', '-y',
                '-ss', $seek,
                '-i', $sourcePath,
                '-frames:v', '1',
                '-vf', "scale='min(".self::MAX_DIM.",iw)':-2",
                '-q:v', '5',
                $out,
            ]);
            $process->setTimeout(10);
            $process->run();

            return $process->isSuccessful() && is_file($out) && (int) @filesize($out) > 0;
        } catch (\Throwable) {
            @unlink($out);

            return false;
        }
    }

    private function pngToJpeg(string $pngPath, string $jpgPath): ?array
    {
        if (! extension_loaded('gd')) {
            return null;
        }

        $src = @imagecreatefrompng($pngPath);
        if (! $src) {
            return null;
        }

        try {
            $w = imagesx($src);
            $h = imagesy($src);
            $dst = imagecreatetruecolor($w, $h);
            if (! $dst) {
                return null;
            }
            try {
                $white = imagecolorallocate($dst, 255, 255, 255);
                imagefilledrectangle($dst, 0, 0, $w, $h, $white);
                imagecopy($dst, $src, 0, 0, 0, 0, $w, $h);
                if (@imagejpeg($dst, $jpgPath, 82) && is_file($jpgPath)) {
                    return ['path' => $jpgPath, 'mime' => 'image/jpeg'];
                }
            } finally {
                imagedestroy($dst);
            }
        } finally {
            imagedestroy($src);
        }

        return null;
    }

    /**
     * @return array{0: int, 1: int}
     */
    private function fitBounds(int $w, int $h, int $maxDim): array
    {
        if ($w <= $maxDim && $h <= $maxDim) {
            return [max(1, $w), max(1, $h)];
        }

        $ratio = min($maxDim / $w, $maxDim / $h);

        return [max(1, (int) round($w * $ratio)), max(1, (int) round($h * $ratio))];
    }

    private function cacheDirFor(DriveFile $file): ?string
    {
        $candidates = array_unique([
            rtrim($this->storage->recordRoot($file), '/').'/.thumbnails',
            rtrim($this->storage->defaultRoot(), '/').'/.thumbnails',
        ]);

        foreach ($candidates as $dir) {
            if (! is_dir($dir) && ! @mkdir($dir, 0700, true) && ! is_dir($dir)) {
                continue;
            }
            if (is_writable($dir)) {
                return $dir;
            }
        }

        return null;
    }

    private function cacheBase(DriveFile $file): string
    {
        return rtrim($this->storage->recordRoot($file), '/').'/.thumbnails/'.$this->cacheKey($file);
    }

    private function cacheKey(DriveFile $file): string
    {
        return 'f'.$file->id.'_'.substr(sha1($file->stored_path.'|'.(int) $file->size), 0, 12);
    }

    private function ext(DriveFile $file): string
    {
        return strtolower(pathinfo($file->original_name, PATHINFO_EXTENSION));
    }

    private function libreOfficeBinary(): ?string
    {
        return $this->binary('libreoffice') ?? $this->binary('soffice');
    }

    private function binary(string $name): ?string
    {
        if (! array_key_exists($name, $this->binCache)) {
            $finder = new ExecutableFinder;
            $this->binCache[$name] = $finder->find($name, null, ['/usr/bin', '/usr/local/bin', '/snap/bin', '/opt/homebrew/bin']);
        }

        return $this->binCache[$name];
    }

    private function makeTempDir(): ?string
    {
        $path = sys_get_temp_dir().'/gog_thumb_'.Str::random(12);

        return @mkdir($path, 0700, true) ? $path : null;
    }

    private function removeDir(string $dir): void
    {
        if (! is_dir($dir)) {
            return;
        }
        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($items as $item) {
            $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
        }
        @rmdir($dir);
    }
}