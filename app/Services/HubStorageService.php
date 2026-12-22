<?php

namespace App\Services;

use App\Models\ChatAttachment;
use App\Models\DriveFile;
use App\Models\ForumAttachment;
use App\Models\User;
use App\Models\Setting;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class HubStorageService
{
    public const SETTING_KEY = 'storage_root';

    /** @var array<int, string> */
    private const FORBIDDEN_PREFIXES = [
        '/bin',
        '/boot',
        '/dev',
        '/etc',
        '/lib',
        '/lib64',
        '/proc',
        '/root',
        '/run',
        '/sbin',
        '/sys',
        '/usr',
    ];

    public function defaultRoot(): string
    {
        return rtrim(storage_path('app/private'), '/');
    }

    public function currentRoot(): string
    {
        $configured = trim((string) (Setting::getValue(self::SETTING_KEY, '') ?? ''));
        if ($configured === '') {
            return $this->defaultRoot();
        }

        $normalized = $this->normalizeAbsolutePath($configured);

        return $normalized ?? $this->defaultRoot();
    }

    public function isCustomRoot(): bool
    {
        return $this->currentRoot() !== $this->defaultRoot();
    }

    public function isDefaultPath(string $path): bool
    {
        return rtrim($path, '/') === $this->defaultRoot();
    }

    public function recordRoot(object $record): string
    {
        $raw = trim((string) ($record->storage_root ?? ''));
        if ($raw !== '') {
            $normalized = $this->normalizeAbsolutePath($raw);
            if ($normalized !== null) {
                return $normalized;
            }
        }

        return $this->defaultRoot();
    }

    public function diskForRoot(string $root): Filesystem
    {
        return Storage::build([
            'driver' => 'local',
            'root' => rtrim($root, '/'),
            'throw' => false,
            'report' => false,
        ]);
    }

    public function diskForRecord(object $record): Filesystem
    {
        return $this->diskForRoot($this->recordRoot($record));
    }

    /**
     * @return array{stored_path: string, storage_root: string|null}|false
     */
    public function store(string $subdir, UploadedFile $file, string $storedFilename): array|false
    {
        $root = $this->currentRoot();
        $disk = $this->diskForRoot($root);
        $targetDir = rtrim($root, '/').'/'.trim($subdir, '/');

        if (! is_dir($targetDir) && ! @mkdir($targetDir, 0700, true) && ! is_dir($targetDir)) {
            return false;
        }

        $storedPath = $disk->putFileAs(trim($subdir, '/'), $file, $storedFilename);
        if ($storedPath === false) {
            return false;
        }

        return [
            'stored_path' => $storedPath,
            'storage_root' => $this->isDefaultPath($root) ? null : $root,
        ];
    }

    public function delete(object $record): void
    {
        $this->deleteStored($record->storage_root ?? null, (string) $record->stored_path);
    }

    public function deleteStored(?string $storageRoot, string $storedPath): void
    {
        if ($storedPath === '') {
            return;
        }

        $root = ($storageRoot !== null && trim($storageRoot) !== '')
            ? ($this->normalizeAbsolutePath($storageRoot) ?? $this->defaultRoot())
            : $this->defaultRoot();

        $this->diskForRoot($root)->delete($storedPath);
    }

    /**
     * Validate a candidate absolute path (rejecting traversal, symlinks into system dirs,
     * public_path(), and app source directories), create drive/ and chat/ subfolders,
     * and run a live write probe.
     *
     * @return array{ok: bool, path?: string, error?: string}
     */
    public function validateAndPrepare(string $rawPath): array
    {
        $trimmed = trim($rawPath);
        if ($trimmed === '') {
            $normalized = $this->defaultRoot();
        } else {
            $normalized = $this->normalizeAbsolutePath($trimmed);
            if ($normalized === null) {
                return [
                    'ok' => false,
                    'error' => 'Enter an absolute Linux path starting with / and without ".." segments.',
                ];
            }
        }

        if ($normalized === '/') {
            return [
                'ok' => false,
                'error' => 'Root directory "/" cannot be used for file storage.',
            ];
        }

        $resolved = $this->resolveWithNearestAncestor($normalized);
        if ($resolved === null) {
            return [
                'ok' => false,
                'error' => 'Could not resolve that directory path.',
            ];
        }

        $blockedPrefixes = array_merge(self::FORBIDDEN_PREFIXES, [
            rtrim(public_path(), '/'),
            rtrim(base_path('app'), '/'),
            rtrim(base_path('bootstrap'), '/'),
            rtrim(base_path('config'), '/'),
            rtrim(base_path('database'), '/'),
            rtrim(base_path('resources'), '/'),
            rtrim(base_path('routes'), '/'),
            rtrim(base_path('vendor'), '/'),
            rtrim(base_path('node_modules'), '/'),
        ]);

        foreach ($blockedPrefixes as $prefix) {
            if ($prefix !== '' && ($resolved === $prefix || str_starts_with($resolved, $prefix.'/'))) {
                return [
                    'ok' => false,
                    'error' => "Storage cannot be placed inside \"{$prefix}\". Choose a private folder outside public/ and system directories.",
                ];
            }
        }

        if (file_exists($resolved) && ! is_dir($resolved)) {
            return [
                'ok' => false,
                'error' => 'That path already exists and is a file, not a directory.',
            ];
        }

        foreach (['', '/drive', '/chat', '/forum', '/avatars'] as $suffix) {
            $dir = $resolved.$suffix;
            if (! is_dir($dir) && ! @mkdir($dir, 0700, true) && ! is_dir($dir)) {
                return [
                    'ok' => false,
                    'error' => "Could not create directory \"{$dir}\". Check folder ownership and permissions.",
                ];
            }
        }

        // Verify real write capability (is_writable can be unreliable on some mounts/ACLs)
        foreach (['/drive', '/chat', '/forum', '/avatars'] as $suffix) {
            $probe = $resolved.$suffix.'/.gog_write_test_'.Str::random(12);
            $wrote = @file_put_contents($probe, 'ok');
            if ($wrote === false) {
                return [
                    'ok' => false,
                    'error' => "PHP cannot write to \"{$resolved}{$suffix}\". Grant write permission to the user running PHP.",
                ];
            }
            @unlink($probe);
        }

        return [
            'ok' => true,
            'path' => $resolved,
        ];
    }

    /**
     * Move existing Drive files and Chat attachments into $targetRoot, verifying byte size
     * before removing each source file.
     *
     * @return array{moved: int, skipped: int, missing: int, failed: int}
     */
    public function moveExistingFilesTo(string $targetRoot): array
    {
        $target = rtrim($targetRoot, '/');
        $targetDbValue = $this->isDefaultPath($target) ? null : $target;
        $targetDisk = $this->diskForRoot($target);

        $stats = [
            'moved' => 0,
            'skipped' => 0,
            'missing' => 0,
            'failed' => 0,
        ];

        $moveRecord = function (object $record) use ($target, $targetDbValue, $targetDisk, &$stats): void {
            $sourceRoot = $this->recordRoot($record);
            if ($sourceRoot === $target) {
                $stats['skipped']++;

                return;
            }

            $sourceDisk = $this->diskForRoot($sourceRoot);
            if (! $sourceDisk->exists($record->stored_path)) {
                $stats['missing']++;

                return;
            }

            $sourceSize = $sourceDisk->size($record->stored_path);
            $stream = $sourceDisk->readStream($record->stored_path);
            if (! is_resource($stream)) {
                $stats['failed']++;

                return;
            }

            try {
                $written = $targetDisk->writeStream($record->stored_path, $stream);
            } finally {
                if (is_resource($stream)) {
                    fclose($stream);
                }
            }

            if (! $written || ! $targetDisk->exists($record->stored_path)) {
                $stats['failed']++;

                return;
            }

            if ($targetDisk->size($record->stored_path) !== $sourceSize) {
                $targetDisk->delete($record->stored_path);
                $stats['failed']++;

                return;
            }

            $record->storage_root = $targetDbValue;
            $record->save();

            $sourceDisk->delete($record->stored_path);
            $stats['moved']++;
        };

        if (Schema::hasTable('files')) {
            DriveFile::query()->orderBy('id')->chunkById(100, function ($rows) use ($moveRecord) {
                foreach ($rows as $file) {
                    $moveRecord($file);
                }
            });
        }

        if (Schema::hasTable('chat_attachments')) {
            ChatAttachment::query()->orderBy('id')->chunkById(100, function ($rows) use ($moveRecord) {
                foreach ($rows as $attachment) {
                    $moveRecord($attachment);
                }
            });
        }

        if (Schema::hasTable('forum_attachments')) {
            ForumAttachment::query()->orderBy('id')->chunkById(100, function ($rows) use ($moveRecord) {
                foreach ($rows as $attachment) {
                    $moveRecord($attachment);
                }
            });
        }

        if (Schema::hasTable('users') && Schema::hasColumn('users', 'avatar_path') && Schema::hasColumn('users', 'avatar_storage_root')) {
            User::query()
                ->whereNotNull('avatar_path')
                ->where('avatar_path', '!=', '')
                ->orderBy('id')
                ->chunkById(100, function ($rows) use ($target, $targetDbValue, $targetDisk, &$stats) {
                    foreach ($rows as $user) {
                        $sourceRoot = ($user->avatar_storage_root !== null && trim($user->avatar_storage_root) !== '')
                            ? ($this->normalizeAbsolutePath($user->avatar_storage_root) ?? $this->defaultRoot())
                            : $this->defaultRoot();

                        if ($sourceRoot === $target) {
                            $stats['skipped']++;

                            continue;
                        }

                        $sourceDisk = $this->diskForRoot($sourceRoot);
                        if (! $sourceDisk->exists($user->avatar_path)) {
                            $stats['missing']++;

                            continue;
                        }

                        $sourceSize = $sourceDisk->size($user->avatar_path);
                        $stream = $sourceDisk->readStream($user->avatar_path);
                        if (! is_resource($stream)) {
                            $stats['failed']++;

                            continue;
                        }

                        try {
                            $written = $targetDisk->writeStream($user->avatar_path, $stream);
                        } finally {
                            if (is_resource($stream)) {
                                fclose($stream);
                            }
                        }

                        if (! $written || ! $targetDisk->exists($user->avatar_path)) {
                            $stats['failed']++;

                            continue;
                        }

                        if ($targetDisk->size($user->avatar_path) !== $sourceSize) {
                            $targetDisk->delete($user->avatar_path);
                            $stats['failed']++;

                            continue;
                        }

                        $user->avatar_storage_root = $targetDbValue;
                        $user->save();

                        $sourceDisk->delete($user->avatar_path);
                        $stats['moved']++;
                    }
                });
        }

        return $stats;
    }

    public function countFilesOutside(string $targetRoot): int
    {
        $target = rtrim($targetRoot, '/');
        $isTargetDefault = $this->isDefaultPath($target);
        $count = 0;

        $apply = function ($query) use ($target, $isTargetDefault) {
            if ($isTargetDefault) {
                return $query->whereNotNull('storage_root')->where('storage_root', '!=', '');
            }

            return $query->where(function ($q) use ($target) {
                $q->whereNull('storage_root')
                    ->orWhere('storage_root', '!=', $target);
            });
        };

        if (Schema::hasTable('files')) {
            $count += $apply(DriveFile::query())->count();
        }

        if (Schema::hasTable('chat_attachments')) {
            $count += $apply(ChatAttachment::query())->count();
        }

        if (Schema::hasTable('forum_attachments')) {
            $count += $apply(ForumAttachment::query())->count();
        }

        if (Schema::hasTable('users') && Schema::hasColumn('users', 'avatar_path') && Schema::hasColumn('users', 'avatar_storage_root')) {
            $avatarQuery = User::query()->whereNotNull('avatar_path')->where('avatar_path', '!=', '');
            if ($isTargetDefault) {
                $avatarQuery->whereNotNull('avatar_storage_root')->where('avatar_storage_root', '!=', '');
            } else {
                $avatarQuery->where(function ($q) use ($target) {
                    $q->whereNull('avatar_storage_root')
                        ->orWhere('avatar_storage_root', '!=', $target);
                });
            }
            $count += $avatarQuery->count();
        }

        return $count;
    }

    public function isDirectoryWritable(string $path): bool
    {
        return is_dir($path) && is_writable($path);
    }

    public function freeBytes(string $path): ?int
    {
        if (! is_dir($path)) {
            return null;
        }
        $bytes = @disk_free_space($path);

        return $bytes === false ? null : (int) $bytes;
    }

    public function totalBytes(string $path): ?int
    {
        if (! is_dir($path)) {
            return null;
        }
        $bytes = @disk_total_space($path);

        return $bytes === false ? null : (int) $bytes;
    }

    public function humanBytes(?int $bytes): ?string
    {
        if ($bytes === null) {
            return null;
        }
        if ($bytes < 1024) {
            return "{$bytes} B";
        }
        $units = ['KB', 'MB', 'GB', 'TB'];
        $value = $bytes / 1024;
        foreach ($units as $unit) {
            if ($value < 1024 || $unit === 'TB') {
                return number_format($value, $value >= 100 ? 0 : 1)." {$unit}";
            }
            $value /= 1024;
        }

        return "{$bytes} B";
    }

    private function normalizeAbsolutePath(string $path): ?string
    {
        if (str_contains($path, "\0") || str_contains($path, "\r") || str_contains($path, "\n")) {
            return null;
        }

        if (! str_starts_with($path, '/')) {
            return null;
        }

        $segments = explode('/', $path);
        $clean = [];
        foreach ($segments as $segment) {
            if ($segment === '') {
                continue;
            }
            if ($segment === '.' || $segment === '..') {
                return null;
            }
            $clean[] = $segment;
        }

        return '/'.implode('/', $clean);
    }

    private function resolveWithNearestAncestor(string $normalizedPath): ?string
    {
        $missing = [];
        $probe = $normalizedPath;

        while (! file_exists($probe)) {
            $parent = dirname($probe);
            if ($parent === $probe) {
                return null;
            }
            array_unshift($missing, basename($probe));
            $probe = $parent;
        }

        $real = realpath($probe);
        if ($real === false) {
            return null;
        }

        $real = rtrim($real, '/');

        return $missing === [] ? $real : $real.'/'.implode('/', $missing);
    }
}
