<?php

namespace App\Services;

use App\Models\ChatAttachment;
use Illuminate\Support\Facades\File;
use Symfony\Component\Process\Process;

class ChatMediaService
{
    public const MAX_PREVIEW_PAGES = 30;

    private const THUMB_MAX_DIM = 480;

    private const PAGE_MAX_DIM = 1600;

    private const TEXT_PREVIEW_BYTES = 65536; // 64 KB

    private const MAX_IMAGE_PIXELS = 40000000; // 40 MP decompression-bomb guard

    public function cacheDir(int $attachmentId): string
    {
        return storage_path("app/private/chat-previews/{$attachmentId}");
    }

    public function deleteCache(int $attachmentId): void
    {
        $dir = $this->cacheDir($attachmentId);
        if (is_dir($dir)) {
            File::deleteDirectory($dir);
        }
    }

    /**
     * @return array<string, bool>
     */
    public function availableEngines(): array
    {
        return [
            'gd' => extension_loaded('gd'),
            'exif' => function_exists('exif_read_data'),
            'pdfinfo' => $this->findBinary(['/usr/bin/pdfinfo', '/usr/local/bin/pdfinfo']) !== null,
            'pdftoppm' => $this->findBinary(['/usr/bin/pdftoppm', '/usr/local/bin/pdftoppm']) !== null,
            'ffmpeg' => $this->findBinary(['/usr/bin/ffmpeg', '/usr/local/bin/ffmpeg']) !== null,
            'libreoffice' => $this->findBinary(['/usr/bin/libreoffice', '/usr/bin/soffice', '/snap/bin/libreoffice']) !== null,
        ];
    }

    public function ensureThumbnail(ChatAttachment $attachment, string $sourcePath): ?string
    {
        if (! is_file($sourcePath) || ! $attachment->supportsThumbnail()) {
            return null;
        }

        $dir = $this->cacheDir($attachment->id);
        foreach (['thumb.png', 'thumb.jpg'] as $candidate) {
            $existing = "{$dir}/{$candidate}";
            if (is_file($existing) && filesize($existing) > 0) {
                return $existing;
            }
        }

        File::ensureDirectoryExists($dir, 0755, true);

        return match ($attachment->previewKind()) {
            'image' => $this->makeImageThumbnail($attachment, $sourcePath, $dir),
            'video' => $this->makeVideoThumbnail($sourcePath, $dir),
            'pdf', 'office' => $this->makeDocumentThumbnail($attachment, $sourcePath, $dir),
            'text' => $this->makeTextThumbnail($attachment, $sourcePath, $dir),
            default => null,
        };
    }

    public function ensurePdfPath(ChatAttachment $attachment, string $sourcePath): ?string
    {
        if (! is_file($sourcePath)) {
            return null;
        }

        if ($attachment->isPdf()) {
            return $sourcePath;
        }

        if (! $attachment->isOfficeDocument()) {
            return null;
        }

        $dir = $this->cacheDir($attachment->id);
        $cachedPdf = "{$dir}/converted.pdf";
        if (is_file($cachedPdf) && filesize($cachedPdf) > 0) {
            return $cachedPdf;
        }

        $soffice = $this->findBinary(['/usr/bin/libreoffice', '/usr/bin/soffice', '/snap/bin/libreoffice']);
        if (! $soffice || ! function_exists('proc_open')) {
            return null;
        }

        File::ensureDirectoryExists($dir, 0755, true);

        $isSnap = str_starts_with($soffice, '/snap/') || @realpath($soffice) === '/usr/bin/snap';
        $userHome = $this->resolveUserHome();
        $jobId = bin2hex(random_bytes(6));

        if ($isSnap && $userHome !== null) {
            $snapBase = is_dir("{$userHome}/snap/libreoffice/common")
                ? "{$userHome}/snap/libreoffice/common/gog-lo"
                : "{$userHome}/gog-lo-tmp";
            $jobDir = "{$snapBase}/job-{$jobId}";
            $outDir = "{$jobDir}/out";
            $profileDir = "{$snapBase}/profile";
            $ext = preg_replace('/[^a-z0-9]/', '', $attachment->lowercaseExtension()) ?: 'bin';
            $inputPath = "{$jobDir}/input.{$ext}";
            $env = ['HOME' => $userHome];
        } else {
            $loHome = storage_path('app/private/lo-runtime');
            $jobDir = "{$dir}/lo-job-{$jobId}";
            $outDir = "{$jobDir}/out";
            $profileDir = "{$loHome}/profile";
            $inputPath = $sourcePath;
            $env = [
                'HOME' => $loHome,
                'XDG_CONFIG_HOME' => "{$loHome}/.config",
                'XDG_CACHE_HOME' => "{$loHome}/.cache",
            ];
        }

        File::ensureDirectoryExists($outDir, 0755, true);
        File::ensureDirectoryExists($profileDir, 0755, true);

        try {
            if ($inputPath !== $sourcePath && ! @copy($sourcePath, $inputPath)) {
                return null;
            }

            $process = new Process([
                $soffice,
                '--headless',
                '--nologo',
                '--nofirststartwizard',
                "-env:UserInstallation=file://{$profileDir}",
                '--convert-to',
                'pdf',
                '--outdir',
                $outDir,
                $inputPath,
            ], null, $env);
            $process->setTimeout(45);
            $process->run();

            if (! $process->isSuccessful()) {
                logger()->warning('ChatMediaService LibreOffice conversion failed', [
                    'attachment_id' => $attachment->id,
                    'is_snap' => $isSnap,
                    'stderr' => trim($process->getErrorOutput()),
                    'stdout' => trim($process->getOutput()),
                ]);

                return null;
            }

            $produced = glob("{$outDir}/*.pdf") ?: [];
            if (! isset($produced[0]) || ! is_file($produced[0]) || filesize($produced[0]) === 0) {
                return null;
            }

            if (! @rename($produced[0], $cachedPdf)) {
                if (! @copy($produced[0], $cachedPdf)) {
                    return null;
                }
            }

            return is_file($cachedPdf) && filesize($cachedPdf) > 0 ? $cachedPdf : null;
        } catch (\Throwable $e) {
            logger()->warning('ChatMediaService LibreOffice exception', [
                'attachment_id' => $attachment->id,
                'error' => $e->getMessage(),
            ]);

            return null;
        } finally {
            if (is_dir($jobDir)) {
                File::deleteDirectory($jobDir);
            }
        }
    }

    private function resolveUserHome(): ?string
    {
        $envHome = trim((string) getenv('HOME'));
        if ($envHome !== '' && is_dir($envHome) && is_writable($envHome)) {
            return rtrim($envHome, '/');
        }

        if (function_exists('posix_geteuid') && function_exists('posix_getpwuid')) {
            $info = @posix_getpwuid(posix_geteuid());
            $dir = trim((string) ($info['dir'] ?? ''));
            if ($dir !== '' && is_dir($dir) && is_writable($dir)) {
                return rtrim($dir, '/');
            }
        }

        return null;
    }

    /**
     * @return array<string, mixed>
     */
    public function getPreviewMeta(ChatAttachment $attachment, string $sourcePath): array
    {
        $kind = $attachment->previewKind();

        if ($kind === 'image' || $kind === 'video' || $kind === 'audio') {
            return [
                'mode' => $kind,
                'url' => route('chat.attachments.preview', $attachment, false),
            ];
        }

        if ($kind === 'text') {
            return $this->readTextPreview($attachment, $sourcePath);
        }

        if ($kind === 'pdf' || $kind === 'office') {
            $pdfPath = $this->ensurePdfPath($attachment, $sourcePath);
            if ($pdfPath === null) {
                return [
                    'mode' => 'unsupported',
                    'total_pages' => 0,
                    'preview_pages' => 0,
                    'truncated' => false,
                    'reason' => 'Could not convert this document for preview on the server. Download it to view.',
                ];
            }

            $totalPages = $this->getPdfPageCount($attachment->id, $pdfPath);
            if ($totalPages < 1) {
                // Fall back to trying page 1 if pdfinfo was unavailable
                $totalPages = 1;
            }

            $pdftoppm = $this->findBinary(['/usr/bin/pdftoppm', '/usr/local/bin/pdftoppm']);
            if (! $pdftoppm) {
                return [
                    'mode' => 'iframe',
                    'raw_pdf_url' => route('chat.attachments.preview', $attachment, false),
                    'total_pages' => $totalPages,
                ];
            }

            $previewPages = min($totalPages, self::MAX_PREVIEW_PAGES);
            $pageUrls = [];
            for ($i = 1; $i <= $previewPages; $i++) {
                $pageUrls[] = [
                    'page' => $i,
                    'url' => route('chat.attachments.page', ['attachment' => $attachment->id, 'page' => $i], false),
                ];
            }

            return [
                'mode' => 'pages',
                'total_pages' => $totalPages,
                'preview_pages' => $previewPages,
                'truncated' => $totalPages > self::MAX_PREVIEW_PAGES,
                'pages' => $pageUrls,
                'raw_pdf_url' => route('chat.attachments.preview', $attachment, false),
            ];
        }

        return [
            'mode' => 'unsupported',
            'reason' => 'Preview is disabled for this file type. Download it to view.',
        ];
    }

    public function renderPdfPage(ChatAttachment $attachment, string $sourcePath, int $page): ?string
    {
        if ($page < 1 || $page > self::MAX_PREVIEW_PAGES) {
            return null;
        }

        $pdfPath = $this->ensurePdfPath($attachment, $sourcePath);
        if ($pdfPath === null) {
            return null;
        }

        $totalPages = $this->getPdfPageCount($attachment->id, $pdfPath);
        if ($totalPages > 0 && $page > $totalPages) {
            return null;
        }

        $pagesDir = $this->cacheDir($attachment->id).'/pages';
        $finalPath = "{$pagesDir}/page-{$page}.png";
        if (is_file($finalPath) && filesize($finalPath) > 0) {
            return $finalPath;
        }

        $pdftoppm = $this->findBinary(['/usr/bin/pdftoppm', '/usr/local/bin/pdftoppm']);
        if (! $pdftoppm || ! function_exists('proc_open')) {
            return null;
        }

        File::ensureDirectoryExists($pagesDir, 0755, true);
        $tmpPrefix = "{$pagesDir}/tmp-{$page}-".bin2hex(random_bytes(4));

        try {
            $process = new Process([
                $pdftoppm,
                '-png',
                '-r',
                '144',
                '-f',
                (string) $page,
                '-l',
                (string) $page,
                '-scale-to',
                (string) self::PAGE_MAX_DIM,
                '-singlefile',
                $pdfPath,
                $tmpPrefix,
            ]);
            $process->setTimeout(25);
            $process->run();

            $tmpFile = "{$tmpPrefix}.png";
            if (! $process->isSuccessful() || ! is_file($tmpFile) || filesize($tmpFile) === 0) {
                @unlink($tmpFile);

                return null;
            }

            @rename($tmpFile, $finalPath);

            return is_file($finalPath) ? $finalPath : null;
        } catch (\Throwable) {
            @unlink("{$tmpPrefix}.png");

            return null;
        }
    }

    private function getPdfPageCount(int $attachmentId, string $pdfPath): int
    {
        $dir = $this->cacheDir($attachmentId);
        $metaPath = "{$dir}/meta.json";
        $sourceSize = @filesize($pdfPath) ?: 0;

        if (is_file($metaPath)) {
            $cached = json_decode((string) @file_get_contents($metaPath), true);
            if (is_array($cached) && (int) ($cached['size'] ?? -1) === $sourceSize && (int) ($cached['pages'] ?? 0) > 0) {
                return (int) $cached['pages'];
            }
        }

        $pdfinfo = $this->findBinary(['/usr/bin/pdfinfo', '/usr/local/bin/pdfinfo']);
        if (! $pdfinfo || ! function_exists('proc_open')) {
            return 0;
        }

        try {
            $process = new Process([$pdfinfo, $pdfPath]);
            $process->setTimeout(10);
            $process->run();
            if (! $process->isSuccessful()) {
                return 0;
            }

            if (preg_match('/^Pages:\s+(\d+)/mi', $process->getOutput(), $matches)) {
                $pages = max(1, (int) $matches[1]);
                File::ensureDirectoryExists($dir, 0755, true);
                @file_put_contents($metaPath, json_encode([
                    'size' => $sourceSize,
                    'pages' => $pages,
                ]));

                return $pages;
            }
        } catch (\Throwable) {
            return 0;
        }

        return 0;
    }

    /**
     * @return array<string, mixed>
     */
    private function readTextPreview(ChatAttachment $attachment, string $sourcePath): array
    {
        $size = (int) (@filesize($sourcePath) ?: 0);
        $handle = @fopen($sourcePath, 'rb');
        if ($handle === false) {
            return [
                'mode' => 'unsupported',
                'reason' => 'Could not read file contents.',
            ];
        }

        $raw = (string) @fread($handle, self::TEXT_PREVIEW_BYTES);
        @fclose($handle);

        $truncated = $size > self::TEXT_PREVIEW_BYTES;
        if (function_exists('mb_convert_encoding')) {
            $raw = mb_convert_encoding($raw, 'UTF-8', 'UTF-8, ISO-8859-1, Windows-1252');
        }

        return [
            'mode' => 'text',
            'content' => $raw,
            'truncated' => $truncated,
            'extension' => $attachment->extension(),
            'size_human' => $attachment->humanSize(),
        ];
    }

    private function makeDocumentThumbnail(ChatAttachment $attachment, string $sourcePath, string $dir): ?string
    {
        $pdfPath = $this->ensurePdfPath($attachment, $sourcePath);
        if ($pdfPath === null) {
            return null;
        }

        $pdftoppm = $this->findBinary(['/usr/bin/pdftoppm', '/usr/local/bin/pdftoppm']);
        if (! $pdftoppm || ! function_exists('proc_open')) {
            return null;
        }

        $tmpPrefix = "{$dir}/thumb-tmp-".bin2hex(random_bytes(4));
        $finalPath = "{$dir}/thumb.png";

        try {
            $process = new Process([
                $pdftoppm,
                '-png',
                '-r',
                '72',
                '-f',
                '1',
                '-l',
                '1',
                '-scale-to',
                (string) self::THUMB_MAX_DIM,
                '-singlefile',
                $pdfPath,
                $tmpPrefix,
            ]);
            $process->setTimeout(20);
            $process->run();

            $tmpFile = "{$tmpPrefix}.png";
            if (! $process->isSuccessful() || ! is_file($tmpFile) || filesize($tmpFile) === 0) {
                @unlink($tmpFile);

                return null;
            }

            @rename($tmpFile, $finalPath);

            return is_file($finalPath) ? $finalPath : null;
        } catch (\Throwable) {
            @unlink("{$tmpPrefix}.png");

            return null;
        }
    }

    private function makeVideoThumbnail(string $sourcePath, string $dir): ?string
    {
        $ffmpeg = $this->findBinary(['/usr/bin/ffmpeg', '/usr/local/bin/ffmpeg']);
        if (! $ffmpeg || ! function_exists('proc_open')) {
            return null;
        }

        $finalPath = "{$dir}/thumb.jpg";
        $tmpFile = "{$dir}/thumb-tmp-".bin2hex(random_bytes(4)).'.jpg';

        foreach (['00:00:01', '00:00:00'] as $seek) {
            try {
                $process = new Process([
                    $ffmpeg,
                    '-hide_banner',
                    '-loglevel',
                    'error',
                    '-ss',
                    $seek,
                    '-i',
                    $sourcePath,
                    '-frames:v',
                    '1',
                    '-vf',
                    'scale=min('.self::THUMB_MAX_DIM.'\\,iw):-2',
                    '-q:v',
                    '4',
                    '-y',
                    $tmpFile,
                ]);
                $process->setTimeout(20);
                $process->run();

                if ($process->isSuccessful() && is_file($tmpFile) && filesize($tmpFile) > 0) {
                    @rename($tmpFile, $finalPath);

                    return is_file($finalPath) ? $finalPath : null;
                }
                @unlink($tmpFile);
            } catch (\Throwable) {
                @unlink($tmpFile);
            }
        }

        return null;
    }

    private function makeImageThumbnail(ChatAttachment $attachment, string $sourcePath, string $dir): ?string
    {
        if (! extension_loaded('gd')) {
            return null;
        }

        $info = @getimagesize($sourcePath);
        if (! is_array($info) || ($info[0] ?? 0) < 1 || ($info[1] ?? 0) < 1) {
            return null;
        }

        $width = (int) $info[0];
        $height = (int) $info[1];
        if (($width * $height) > self::MAX_IMAGE_PIXELS) {
            return null;
        }

        $mime = strtolower((string) ($info['mime'] ?? $attachment->mime_type));
        $src = $this->decodeGdImage($sourcePath, $mime);
        if (! $src) {
            return null;
        }

        if ($mime === 'image/jpeg' && function_exists('exif_read_data')) {
            $exif = @exif_read_data($sourcePath);
            $orientation = (int) ($exif['Orientation'] ?? 1);
            $rotated = match ($orientation) {
                3 => @imagerotate($src, 180, 0),
                6 => @imagerotate($src, -90, 0),
                8 => @imagerotate($src, 90, 0),
                default => false,
            };
            if ($rotated !== false) {
                $src = $rotated;
                $width = imagesx($src);
                $height = imagesy($src);
            }
        }

        $scale = min(1.0, self::THUMB_MAX_DIM / max($width, $height));
        $targetW = max(1, (int) round($width * $scale));
        $targetH = max(1, (int) round($height * $scale));

        $keepAlpha = in_array($mime, ['image/png', 'image/webp', 'image/gif'], true);
        $dst = imagecreatetruecolor($targetW, $targetH);
        if (! $dst) {
            return null;
        }

        if ($keepAlpha) {
            imagealphablending($dst, false);
            imagesavealpha($dst, true);
            $transparent = imagecolorallocatealpha($dst, 0, 0, 0, 127);
            imagefill($dst, 0, 0, $transparent);
        } else {
            $white = imagecolorallocate($dst, 255, 255, 255);
            imagefill($dst, 0, 0, $white);
        }

        imagecopyresampled($dst, $src, 0, 0, 0, 0, $targetW, $targetH, $width, $height);

        $ext = $keepAlpha ? 'png' : 'jpg';
        $finalPath = "{$dir}/thumb.{$ext}";
        $tmpFile = "{$dir}/thumb-tmp-".bin2hex(random_bytes(4)).".{$ext}";

        $saved = $keepAlpha
            ? @imagepng($dst, $tmpFile, 6)
            : @imagejpeg($dst, $tmpFile, 82);

        if (! $saved || ! is_file($tmpFile) || filesize($tmpFile) === 0) {
            @unlink($tmpFile);

            return null;
        }

        @rename($tmpFile, $finalPath);

        return is_file($finalPath) ? $finalPath : null;
    }

    private function makeTextThumbnail(ChatAttachment $attachment, string $sourcePath, string $dir): ?string
    {
        if (! extension_loaded('gd')) {
            return null;
        }

        $handle = @fopen($sourcePath, 'rb');
        if ($handle === false) {
            return null;
        }
        $snippet = (string) @fread($handle, 2048);
        @fclose($handle);

        $snippet = str_replace(["\r\n", "\r", "\t"], ["\n", "\n", '  '], $snippet);
        $snippet = preg_replace('/[^\x20-\x7E\n]/', ' ', $snippet) ?? '';
        $lines = array_slice(explode("\n", $snippet), 0, 13);

        $w = 360;
        $h = 240;
        $img = imagecreatetruecolor($w, $h);
        if (! $img) {
            return null;
        }

        $bg = imagecolorallocate($img, 248, 250, 252);
        $header = imagecolorallocate($img, 226, 232, 240);
        $badgeText = imagecolorallocate($img, 51, 65, 85);
        $bodyText = imagecolorallocate($img, 71, 85, 105);
        $border = imagecolorallocate($img, 203, 213, 225);

        imagefill($img, 0, 0, $bg);
        imagefilledrectangle($img, 0, 0, $w, 28, $header);
        imagerectangle($img, 0, 0, $w - 1, $h - 1, $border);

        $font = $this->findMonoFont();
        $label = $attachment->extension().'  ·  '.$attachment->humanSize();

        if ($font) {
            @imagettftext($img, 9, 0, 12, 18, $badgeText, $font, $label);
            $y = 48;
            foreach ($lines as $line) {
                @imagettftext($img, 8.5, 0, 12, $y, $bodyText, $font, mb_substr($line, 0, 48));
                $y += 14;
            }
        } else {
            imagestring($img, 2, 10, 7, $label, $badgeText);
            $y = 38;
            foreach ($lines as $line) {
                imagestring($img, 2, 10, $y, substr($line, 0, 52), $bodyText);
                $y += 14;
            }
        }

        $finalPath = "{$dir}/thumb.png";
        $tmpFile = "{$dir}/thumb-tmp-".bin2hex(random_bytes(4)).'.png';
        if (! @imagepng($img, $tmpFile, 6) || ! is_file($tmpFile) || filesize($tmpFile) === 0) {
            @unlink($tmpFile);

            return null;
        }

        @rename($tmpFile, $finalPath);

        return is_file($finalPath) ? $finalPath : null;
    }

    private function decodeGdImage(string $path, string $mime): \GdImage|false
    {
        return match ($mime) {
            'image/jpeg' => function_exists('imagecreatefromjpeg') ? @imagecreatefromjpeg($path) : false,
            'image/png' => function_exists('imagecreatefrompng') ? @imagecreatefrompng($path) : false,
            'image/gif' => function_exists('imagecreatefromgif') ? @imagecreatefromgif($path) : false,
            'image/webp' => function_exists('imagecreatefromwebp') ? @imagecreatefromwebp($path) : false,
            'image/bmp', 'image/x-ms-bmp' => function_exists('imagecreatefrombmp') ? @imagecreatefrombmp($path) : false,
            'image/avif' => function_exists('imagecreatefromavif') ? @imagecreatefromavif($path) : false,
            default => false,
        };
    }

    /**
     * @param  array<int, string>  $candidates
     */
    private function findBinary(array $candidates): ?string
    {
        foreach ($candidates as $path) {
            if (is_file($path) && is_executable($path)) {
                return $path;
            }
        }

        return null;
    }

    private function findMonoFont(): ?string
    {
        foreach ([
            '/usr/share/fonts/truetype/dejavu/DejaVuSansMono.ttf',
            '/usr/share/fonts/truetype/liberation/LiberationMono-Regular.ttf',
            '/usr/share/fonts/truetype/ubuntu/UbuntuMono-R.ttf',
        ] as $font) {
            if (is_file($font) && is_readable($font)) {
                return $font;
            }
        }

        return null;
    }
}
