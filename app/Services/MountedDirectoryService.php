<?php

namespace App\Services;

use App\Models\MountedDirectory;
use App\Enums\UserRole;
use App\Models\MountedDirectoryPermission;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Schema;
use DirectoryIterator;
use FilesystemIterator;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;

class MountedDirectoryService
{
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

    /** @var array<int, string> */
    private const IMAGE_EXTS = ['jpg', 'jpeg', 'png', 'gif', 'webp', 'avif', 'bmp'];

    /** @var array<int, string> */
    private const VIDEO_EXTS = ['mp4', 'm4v', 'webm', 'mov', 'ogv', 'mkv', 'avi'];

    /** @var array<int, string> */
    private const AUDIO_EXTS = ['mp3', 'm4a', 'wav', 'ogg', 'oga', 'flac', 'opus', 'aac'];

    /** @var array<int, string> */
    private const TEXT_EXTS = [
        'txt', 'md', 'log', 'csv', 'tsv', 'json', 'yml', 'yaml',
        'ini', 'conf', 'cfg', 'sh', 'py', 'js', 'ts', 'vue', 'php', 'css', 'sql',
    ];

    public function __construct(private readonly HubStorageService $storage) {}

    /**
     * @return array{ok: bool, path?: string, error?: string}
     */
    public function validateRootPath(string $rawPath): array
    {
        $normalized = $this->normalizeAbsolutePath(trim($rawPath));
        if ($normalized === null) {
            return [
                'ok' => false,
                'error' => 'Enter an absolute Linux path starting with / and without ".." segments.',
            ];
        }

        if ($normalized === '/') {
            return [
                'ok' => false,
                'error' => 'Root directory "/" cannot be mounted.',
            ];
        }

        if (! file_exists($normalized)) {
            return [
                'ok' => false,
                'error' => "Directory \"{$normalized}\" does not exist on disk.",
            ];
        }

        $resolved = realpath($normalized);
        if ($resolved === false || ! is_dir($resolved)) {
            return [
                'ok' => false,
                'error' => "Path \"{$normalized}\" is not a valid directory.",
            ];
        }

        $resolved = rtrim($resolved, '/');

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
                    'error' => "Cannot mount inside \"{$prefix}\". Choose a media folder outside system and app directories.",
                ];
            }
        }

        $internalExact = array_filter([
            $this->storage->defaultRoot(),
            $this->storage->currentRoot(),
            $this->storage->currentRoot().'/drive',
            $this->storage->currentRoot().'/chat',
            $this->storage->defaultRoot().'/drive',
            $this->storage->defaultRoot().'/chat',
            $this->thumbRoot(),
        ]);

        foreach ($internalExact as $internal) {
            if ($resolved === rtrim($internal, '/') || str_starts_with($resolved, rtrim($internal, '/').'/')) {
                return [
                    'ok' => false,
                    'error' => 'That folder is reserved for internal hub storage. Pick a separate directory.',
                ];
            }
        }

        if (! is_readable($resolved)) {
            return [
                'ok' => false,
                'error' => "PHP cannot read \"{$resolved}\". Check folder ownership and read permissions.",
            ];
        }

        return [
            'ok' => true,
            'path' => $resolved,
        ];
    }

    public function normalizeRelativePath(?string $raw): ?string
    {
        $path = trim((string) ($raw ?? ''));
        if ($path === '' || $path === '/') {
            return '';
        }

        if (str_contains($path, "\0") || str_contains($path, "\r") || str_contains($path, "\n") || str_contains($path, '\\')) {
            return null;
        }

        $segments = explode('/', trim($path, '/'));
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

        return implode('/', $clean);
    }

    public function sanitizeEntryName(string $raw): ?string
    {
        $name = trim($raw);
        if ($name === '' || $name === '.' || $name === '..') {
            return null;
        }
        if (str_contains($name, '/') || str_contains($name, '\\')) {
            return null;
        }
        if (preg_match('/[\x00-\x1F\x7F]/', $name) === 1) {
            return null;
        }
        if (strlen($name) > 255) {
            return null;
        }

        return $name;
    }

    /**
     * Resolve an existing file or directory strictly inside $mount->root_path.
     *
     * @return array{root: string, absolute: string, relative: string}|null
     */
    public function resolveExisting(MountedDirectory $mount, ?string $rawRelative): ?array
    {
        $rootReal = $this->mountRealRoot($mount);
        if ($rootReal === null) {
            return null;
        }

        $rel = $this->normalizeRelativePath($rawRelative);
        if ($rel === null) {
            return null;
        }

        $candidate = $rel === '' ? $rootReal : $rootReal.'/'.$rel;
        $real = realpath($candidate);
        if ($real === false) {
            return null;
        }

        if ($real !== $rootReal && ! str_starts_with($real, $rootReal.'/')) {
            return null;
        }

        return [
            'root' => $rootReal,
            'absolute' => $real,
            'relative' => $rel,
        ];
    }

    /**
     * Resolve the parent directory + sanitized leaf name for non-symlink writes/deletes.
     *
     * @return array{root: string, parent_abs: string, parent_rel: string, leaf: string, target_abs: string, target_rel: string}|null
     */
    public function resolveTargetSlot(MountedDirectory $mount, ?string $rawRelative): ?array
    {
        $rootReal = $this->mountRealRoot($mount);
        if ($rootReal === null) {
            return null;
        }

        $rel = $this->normalizeRelativePath($rawRelative);
        if ($rel === null || $rel === '') {
            return null;
        }

        $pos = strrpos($rel, '/');
        $parentRel = $pos === false ? '' : substr($rel, 0, $pos);
        $rawLeaf = $pos === false ? $rel : substr($rel, $pos + 1);
        $leaf = $this->sanitizeEntryName($rawLeaf);
        if ($leaf === null) {
            return null;
        }

        $parent = $this->resolveExisting($mount, $parentRel);
        if ($parent === null || ! is_dir($parent['absolute'])) {
            return null;
        }

        return [
            'root' => $rootReal,
            'parent_abs' => $parent['absolute'],
            'parent_rel' => $parent['relative'],
            'leaf' => $leaf,
            'target_abs' => $parent['absolute'].'/'.$leaf,
            'target_rel' => $parent['relative'] === '' ? $leaf : $parent['relative'].'/'.$leaf,
        ];
    }

    /**
     * List a single directory level with search, sort, and pagination (no recursive disk scan).
     *
     * @return array<string, mixed>
     */
    public function listDirectory(
        MountedDirectory $mount,
        string $relativePath,
        string $search = '',
        string $sort = 'name',
        string $dir = 'asc',
        int $page = 1,
        int $perPage = 60
    ): array {
        $resolved = $this->resolveExisting($mount, $relativePath);
        if ($resolved === null || ! is_dir($resolved['absolute'])) {
            return [
                'ok' => false,
                'error' => 'Folder not found or inaccessible.',
            ];
        }

        $rootReal = $resolved['root'];
        $dirAbs = $resolved['absolute'];
        $cleanRel = $resolved['relative'];
        $needle = mb_strtolower(trim($search));
        $perPage = max(12, min(200, $perPage));
        $page = max(1, $page);

        $folders = [];
        $files = [];

        try {
            $iterator = new DirectoryIterator($dirAbs);
        } catch (\Throwable) {
            return [
                'ok' => false,
                'error' => 'Could not open this directory. Check read permissions.',
            ];
        }

        foreach ($iterator as $item) {
            if ($item->isDot()) {
                continue;
            }

            $name = $item->getFilename();
            if ($needle !== '' && ! str_contains(mb_strtolower($name), $needle)) {
                continue;
            }

            $fullPath = $item->getPathname();
            $realPath = realpath($fullPath);
            if ($realPath === false) {
                continue;
            }
            if ($realPath !== $rootReal && ! str_starts_with($realPath, $rootReal.'/')) {
                continue;
            }

            $entryRel = $cleanRel === '' ? $name : $cleanRel.'/'.$name;
            $isDir = is_dir($realPath);
            $mtime = (int) (@filemtime($realPath) ?: 0);

            if ($isDir) {
                $folders[] = [
                    'name' => $name,
                    'path' => $entryRel,
                    'type' => 'dir',
                    'extension' => '',
                    'size' => 0,
                    'size_human' => '—',
                    'mtime' => $mtime,
                    'mtime_human' => $mtime > 0 ? Carbon::createFromTimestamp($mtime)->diffForHumans() : '',
                    'mime_type' => 'inode/directory',
                    'preview_kind' => null,
                    'stream_url' => null,
                    'download_url' => null,
                    'thumbnail_url' => null,
                ];
            } else {
                $size = @filesize($realPath);
                $sizeBytes = $size === false ? 0 : (int) $size;
                $ext = strtolower((string) pathinfo($name, PATHINFO_EXTENSION));
                $previewKind = $this->previewKindForExtension($ext);
                $thumbable = in_array($previewKind, ['image', 'video', 'pdf'], true);
                $cacheBust = "{$mtime}-{$sizeBytes}";

                $files[] = [
                    'name' => $name,
                    'path' => $entryRel,
                    'type' => 'file',
                    'extension' => $ext !== '' ? strtoupper($ext) : 'FILE',
                    'size' => $sizeBytes,
                    'size_human' => $this->humanBytes($sizeBytes),
                    'mtime' => $mtime,
                    'mtime_human' => $mtime > 0 ? Carbon::createFromTimestamp($mtime)->diffForHumans() : '',
                    'mime_type' => $this->safeMimeForPath($realPath, $ext),
                    'preview_kind' => $previewKind,
                    'stream_url' => $previewKind !== null
                        ? route('drive.mounts.stream', ['mountedDirectory' => $mount->id, 'path' => $entryRel])
                        : null,
                    'download_url' => route('drive.mounts.download', ['mountedDirectory' => $mount->id, 'path' => $entryRel]),
                    'thumbnail_url' => $thumbable
                        ? route('drive.mounts.thumbnail', ['mountedDirectory' => $mount->id, 'path' => $entryRel, 'v' => $cacheBust])
                        : null,
                ];
            }
        }

        $direction = strtolower($dir) === 'desc' ? -1 : 1;
        $sortKey = in_array($sort, ['name', 'size', 'mtime', 'type'], true) ? $sort : 'name';

        $cmpName = fn (array $a, array $b) => strnatcasecmp($a['name'], $b['name']);

        usort($folders, function (array $a, array $b) use ($sortKey, $direction, $cmpName) {
            $res = match ($sortKey) {
                'mtime' => $a['mtime'] <=> $b['mtime'],
                default => $cmpName($a, $b),
            };

            return ($res === 0 ? $cmpName($a, $b) : $res) * $direction;
        });

        usort($files, function (array $a, array $b) use ($sortKey, $direction, $cmpName) {
            $res = match ($sortKey) {
                'size' => $a['size'] <=> $b['size'],
                'mtime' => $a['mtime'] <=> $b['mtime'],
                'type' => strcmp($a['extension'], $b['extension']),
                default => $cmpName($a, $b),
            };

            return ($res === 0 ? $cmpName($a, $b) : $res) * $direction;
        });

        $merged = array_merge($folders, $files);
        $total = count($merged);
        $lastPage = max(1, (int) ceil($total / $perPage));
        $page = min($page, $lastPage);
        $offset = ($page - 1) * $perPage;
        $entries = array_slice($merged, $offset, $perPage);

        return [
            'ok' => true,
            'current_path' => $cleanRel,
            'breadcrumbs' => $this->buildBreadcrumbs($cleanRel),
            'entries' => $entries,
            'counts' => [
                'folders' => count($folders),
                'files' => count($files),
                'total_items' => $total,
            ],
            'pagination' => [
                'page' => $page,
                'per_page' => $perPage,
                'total' => $total,
                'last_page' => $lastPage,
                'has_prev' => $page > 1,
                'has_next' => $page < $lastPage,
            ],
        ];
    }

    /**
     * Save an uploaded file into a subdirectory without overwriting existing files.
     *
     * @return array{ok: bool, name?: string, error?: string}
     */
    public function storeUploadedFile(MountedDirectory $mount, string $parentRel, UploadedFile $file): array
    {
        $parent = $this->resolveExisting($mount, $parentRel);
        if ($parent === null || ! is_dir($parent['absolute'])) {
            return ['ok' => false, 'error' => 'Destination folder not found.'];
        }

        if (! is_writable($parent['absolute'])) {
            return ['ok' => false, 'error' => 'PHP does not have write permission for this folder.'];
        }

        $origName = basename(str_replace('\\', '/', $file->getClientOriginalName()));
        $cleanName = $this->sanitizeEntryName($origName) ?? ('upload-'.Str::random(6));
        $finalName = $this->uniqueEntryName($parent['absolute'], $cleanName);

        try {
            $file->move($parent['absolute'], $finalName);
        } catch (\Throwable $e) {
            return ['ok' => false, 'error' => "Could not save \"{$cleanName}\": ".$e->getMessage()];
        }

        return ['ok' => true, 'name' => $finalName];
    }

    /**
     * @return array{ok: bool, name?: string, error?: string}
     */
    public function createFolder(MountedDirectory $mount, string $parentRel, string $folderName): array
    {
        $parent = $this->resolveExisting($mount, $parentRel);
        if ($parent === null || ! is_dir($parent['absolute'])) {
            return ['ok' => false, 'error' => 'Parent folder not found.'];
        }

        $cleanName = $this->sanitizeEntryName($folderName);
        if ($cleanName === null) {
            return ['ok' => false, 'error' => 'Invalid folder name.'];
        }

        $target = $parent['absolute'].'/'.$cleanName;
        if (file_exists($target) || is_link($target)) {
            return ['ok' => false, 'error' => "\"{$cleanName}\" already exists."];
        }

        if (! @mkdir($target, 0755, false)) {
            return ['ok' => false, 'error' => 'Could not create folder. Check write permissions.'];
        }

        return ['ok' => true, 'name' => $cleanName];
    }

    /**
     * @return array{ok: bool, name?: string, path?: string, error?: string}
     */
    public function renameItem(MountedDirectory $mount, string $targetRel, string $newName): array
    {
        $slot = $this->resolveTargetSlot($mount, $targetRel);
        if ($slot === null) {
            return ['ok' => false, 'error' => 'Item path is invalid or cannot rename the root folder.'];
        }

        $cleanNew = $this->sanitizeEntryName($newName);
        if ($cleanNew === null) {
            return ['ok' => false, 'error' => 'Invalid new name.'];
        }

        $src = $slot['target_abs'];
        if (! file_exists($src) && ! is_link($src)) {
            return ['ok' => false, 'error' => 'Item does not exist.'];
        }

        if ($slot['leaf'] === $cleanNew) {
            return ['ok' => true, 'name' => $cleanNew, 'path' => $slot['target_rel']];
        }

        $dst = $slot['parent_abs'].'/'.$cleanNew;
        if (file_exists($dst) || is_link($dst)) {
            return ['ok' => false, 'error' => "\"{$cleanNew}\" already exists in this folder."];
        }

        if (! @rename($src, $dst)) {
            return ['ok' => false, 'error' => 'Rename failed. Check write permissions.'];
        }

        $newRel = $slot['parent_rel'] === '' ? $cleanNew : $slot['parent_rel'].'/'.$cleanNew;

        return ['ok' => true, 'name' => $cleanNew, 'path' => $newRel];
    }

    /**
     * Safely delete a file, symlink (unlinked without following), or directory strictly inside mount.
     *
     * @return array{ok: bool, error?: string}
     */
    public function deleteItem(MountedDirectory $mount, string $targetRel): array
    {
        $slot = $this->resolveTargetSlot($mount, $targetRel);
        if ($slot === null) {
            return ['ok' => false, 'error' => 'Invalid target or cannot delete the mount root.'];
        }

        $target = $slot['target_abs'];
        if (! file_exists($target) && ! is_link($target)) {
            return ['ok' => false, 'error' => 'Item not found.'];
        }

        if (is_link($target)) {
            return @unlink($target)
                ? ['ok' => true]
                : ['ok' => false, 'error' => 'Could not remove symlink.'];
        }

        $real = realpath($target);
        if ($real === false || ! str_starts_with($real, $slot['root'].'/')) {
            return ['ok' => false, 'error' => 'Refused to delete path outside mount root.'];
        }

        if (is_dir($real)) {
            return $this->deleteDirectoryNoFollow($real)
                ? ['ok' => true]
                : ['ok' => false, 'error' => 'Could not delete folder. Check permissions.'];
        }

        return @unlink($real)
            ? ['ok' => true]
            : ['ok' => false, 'error' => 'Could not delete file. Check permissions.'];
    }

    public function previewKindForExtension(string $ext): ?string
    {
        $lower = strtolower($ext);
        if (in_array($lower, self::IMAGE_EXTS, true)) {
            return 'image';
        }
        if (in_array($lower, self::VIDEO_EXTS, true)) {
            return 'video';
        }
        if (in_array($lower, self::AUDIO_EXTS, true)) {
            return 'audio';
        }
        if ($lower === 'pdf') {
            return 'pdf';
        }
        if (in_array($lower, self::TEXT_EXTS, true)) {
            return 'text';
        }

        return null;
    }

    public function safeMimeForPath(string $absPath, string $ext): string
    {
        $lower = strtolower($ext);
        $map = [
            'jpg' => 'image/jpeg',
            'jpeg' => 'image/jpeg',
            'png' => 'image/png',
            'gif' => 'image/gif',
            'webp' => 'image/webp',
            'avif' => 'image/avif',
            'bmp' => 'image/bmp',
            'mp4' => 'video/mp4',
            'm4v' => 'video/mp4',
            'webm' => 'video/webm',
            'mov' => 'video/quicktime',
            'ogv' => 'video/ogg',
            'mkv' => 'video/x-matroska',
            'avi' => 'video/x-msvideo',
            'mp3' => 'audio/mpeg',
            'm4a' => 'audio/mp4',
            'wav' => 'audio/wav',
            'ogg' => 'audio/ogg',
            'oga' => 'audio/ogg',
            'flac' => 'audio/flac',
            'opus' => 'audio/ogg',
            'aac' => 'audio/aac',
            'pdf' => 'application/pdf',
        ];

        if (isset($map[$lower])) {
            return $map[$lower];
        }

        if (in_array($lower, self::TEXT_EXTS, true)) {
            return 'text/plain; charset=utf-8';
        }

        $detected = @mime_content_type($absPath);

        return is_string($detected) && $detected !== '' ? $detected : 'application/octet-stream';
    }

    /**
     * Generate/fetch a cached thumbnail stored inside private hub storage (never modifies the mounted folder).
     */
    public function ensureThumbnail(MountedDirectory $mount, string $absPath, string $relativePath, string $ext): ?string
    {
        $kind = $this->previewKindForExtension($ext);
        if (! in_array($kind, ['image', 'video', 'pdf'], true)) {
            return null;
        }

        $mtime = (int) (@filemtime($absPath) ?: 0);
        $size = (int) (@filesize($absPath) ?: 0);
        $dir = $this->thumbRoot().'/'.$mount->id;
        $hash = sha1($relativePath.'|'.$mtime.'|'.$size);
        $thumbPath = "{$dir}/{$hash}.jpg";

        if (is_file($thumbPath) && filesize($thumbPath) > 0) {
            return $thumbPath;
        }

        File::ensureDirectoryExists($dir, 0700, true);

        if ($kind === 'image') {
            return $this->makeImageThumb($absPath, $thumbPath, $ext);
        }

        if ($kind === 'video') {
            return $this->makeVideoThumb($absPath, $thumbPath);
        }

        return $this->makePdfThumb($absPath, $thumbPath, "{$dir}/{$hash}-page");
    }

    public function purgeThumbnailsForMount(MountedDirectory $mount): void
    {
        $dir = $this->thumbRoot().'/'.$mount->id;
        if (is_dir($dir)) {
            File::deleteDirectory($dir);
        }
    }

    public function userHasAccess(User $user, MountedDirectory $mount): bool
    {
        if ($user->hasRole(UserRole::SuperAdmin->value)) {
            return true;
        }
        if (! $mount->is_enabled || ! Schema::hasTable('mounted_directory_permissions')) {
            return false;
        }

        return $this->permissionFor($user, $mount) !== null;
    }

    public function userCanWrite(User $user, MountedDirectory $mount): bool
    {
        if (! $mount->is_enabled || ! $mount->allow_write) {
            return false;
        }
        if ($user->hasRole(UserRole::SuperAdmin->value)) {
            return true;
        }
        if (! Schema::hasTable('mounted_directory_permissions')) {
            return false;
        }

        $perm = $this->permissionFor($user, $mount);

        return $perm !== null && (bool) $perm->can_write;
    }

    public function accessibleMountsFor(User $user, string $search = '', bool $onlyEnabled = true): Collection
    {
        if (! Schema::hasTable('mounted_directories')) {
            return collect();
        }

        $isSuperAdmin = $user->hasRole(UserRole::SuperAdmin->value);
        if (! $isSuperAdmin && ! Schema::hasTable('mounted_directory_permissions')) {
            return collect();
        }

        $query = MountedDirectory::query();
        if ($onlyEnabled) {
            $query->where('is_enabled', true);
        }
        if ($search !== '') {
            $query->where('name', 'like', "%{$search}%");
        }
        if (! $isSuperAdmin) {
            $query
                ->whereHas('userPermissions', fn ($q) => $q->where('user_id', $user->id))
                ->with(['userPermissions' => fn ($q) => $q->where('user_id', $user->id)]);
        }

        return $query->orderBy('name')->get();
    }

    private function permissionFor(User $user, MountedDirectory $mount): ?MountedDirectoryPermission
    {
        if ($mount->relationLoaded('userPermissions')) {
            return $mount->userPermissions->firstWhere('user_id', $user->id);
        }

        return MountedDirectoryPermission::query()
            ->where('mounted_directory_id', $mount->id)
            ->where('user_id', $user->id)
            ->first();
    }

    public function mountSummary(MountedDirectory $mount, ?User $user = null, bool $includePermissions = false): array
    {
        $isSuperAdminView = $user === null || $user->hasRole(UserRole::SuperAdmin->value);
        $real = $this->mountRealRoot($mount);
        $accessible = $real !== null && is_readable($real);
        $writable = $accessible && is_writable($real);

        $permCanWrite = true;
        if (! $isSuperAdminView) {
            $perm = Schema::hasTable('mounted_directory_permissions') ? $this->permissionFor($user, $mount) : null;
            $permCanWrite = $perm !== null && (bool) $perm->can_write;
        }

        $summary = [
            'id' => $mount->id,
            'name' => $mount->name,
            'root_path' => $isSuperAdminView ? $mount->root_path : null,
            'is_enabled' => (bool) $mount->is_enabled,
            'allow_write' => (bool) $mount->allow_write && $permCanWrite,
            'accessible' => $accessible,
            'is_writable' => $writable,
            'effective_writable' => (bool) $mount->allow_write && $permCanWrite && $writable,
            'free_space_human' => ($isSuperAdminView && $accessible) ? $this->storage->humanBytes($this->storage->freeBytes($real)) : null,
            'total_space_human' => ($isSuperAdminView && $accessible) ? $this->storage->humanBytes($this->storage->totalBytes($real)) : null,
            'url' => route('drive.mounts.show', $mount->id),
        ];

        if ($includePermissions && $isSuperAdminView) {
            $summary['permissions'] = Schema::hasTable('mounted_directory_permissions') && $mount->relationLoaded('userPermissions')
                ? $mount->userPermissions
                    ->sortBy(fn (MountedDirectoryPermission $p) => strtolower($p->user?->name ?? ''))
                    ->values()
                    ->map(fn (MountedDirectoryPermission $p) => [
                        'id' => $p->id,
                        'user_id' => $p->user_id,
                        'user_name' => $p->user?->name ?? 'Deleted User',
                        'user_username' => $p->user?->username ?? '',
                        'user_role_label' => UserRole::tryFrom((string) ($p->user?->getRoleNames()->first() ?? 'user'))?->label() ?? 'Member',
                        'user_avatar_url' => $p->user?->avatarUrl(),
                        'can_write' => (bool) $p->can_write,
                        'granted_by' => $p->granter?->name ?? 'System',
                    ])
                    ->all()
                : [];
        }

        return $summary;
    }

    public function humanBytes(int $bytes): string
    {
        return $this->storage->humanBytes($bytes) ?? '0 B';
    }

    private function mountRealRoot(MountedDirectory $mount): ?string
    {
        $real = realpath($mount->root_path);
        if ($real === false || ! is_dir($real)) {
            return null;
        }

        return rtrim($real, '/');
    }

    private function thumbRoot(): string
    {
        return rtrim(storage_path('app/private/mount-thumbs'), '/');
    }

    private function makeImageThumb(string $src, string $dst, string $ext): ?string
    {
        if (! function_exists('imagecreatetruecolor')) {
            return null;
        }

        $lower = strtolower($ext);
        $img = match ($lower) {
            'jpg', 'jpeg' => @imagecreatefromjpeg($src),
            'png' => @imagecreatefrompng($src),
            'gif' => @imagecreatefromgif($src),
            'webp' => function_exists('imagecreatefromwebp') ? @imagecreatefromwebp($src) : false,
            'bmp' => function_exists('imagecreatefrombmp') ? @imagecreatefrombmp($src) : false,
            'avif' => function_exists('imagecreatefromavif') ? @imagecreatefromavif($src) : false,
            default => false,
        };

        if (! $img) {
            return null;
        }

        $w = imagesx($img);
        $h = imagesy($img);
        if ($w <= 0 || $h <= 0) {
            imagedestroy($img);

            return null;
        }

        $maxDim = 480;
        $scale = min(1, $maxDim / max($w, $h));
        $nw = max(1, (int) round($w * $scale));
        $nh = max(1, (int) round($h * $scale));

        $canvas = imagecreatetruecolor($nw, $nh);
        $bg = imagecolorallocate($canvas, 255, 255, 255);
        imagefill($canvas, 0, 0, $bg);
        imagecopyresampled($canvas, $img, 0, 0, 0, 0, $nw, $nh, $w, $h);
        $ok = @imagejpeg($canvas, $dst, 80);

        imagedestroy($img);
        imagedestroy($canvas);

        return $ok && is_file($dst) && filesize($dst) > 0 ? $dst : null;
    }

    private function makeVideoThumb(string $src, string $dst): ?string
    {
        $ffmpeg = $this->findBinary(['/usr/bin/ffmpeg', '/usr/local/bin/ffmpeg', '/snap/bin/ffmpeg']);
        if (! $ffmpeg || ! function_exists('proc_open')) {
            return null;
        }

        foreach (['00:00:02', '00:00:00'] as $seek) {
            try {
                $process = new Process([
                    $ffmpeg,
                    '-y',
                    '-loglevel', 'error',
                    '-ss', $seek,
                    '-i', $src,
                    '-frames:v', '1',
                    '-vf', "scale='min(480,iw)':-2",
                    '-q:v', '5',
                    $dst,
                ]);
                $process->setTimeout(15);
                $process->run();

                if ($process->isSuccessful() && is_file($dst) && filesize($dst) > 0) {
                    return $dst;
                }
            } catch (\Throwable) {
                continue;
            }
        }

        return null;
    }

    private function makePdfThumb(string $src, string $dst, string $prefix): ?string
    {
        $pdftoppm = $this->findBinary(['/usr/bin/pdftoppm', '/usr/local/bin/pdftoppm']);
        if (! $pdftoppm || ! function_exists('proc_open')) {
            return null;
        }

        try {
            $process = new Process([
                $pdftoppm,
                '-jpeg',
                '-jpegopt', 'quality=80',
                '-f', '1',
                '-l', '1',
                '-scale-to', '480',
                '-singlefile',
                $src,
                $prefix,
            ]);
            $process->setTimeout(15);
            $process->run();

            $produced = "{$prefix}.jpg";
            if ($process->isSuccessful() && is_file($produced) && filesize($produced) > 0) {
                @rename($produced, $dst);

                return is_file($dst) ? $dst : null;
            }
        } catch (\Throwable) {
            return null;
        }

        return null;
    }

    private function findBinary(array $candidates): ?string
    {
        foreach ($candidates as $path) {
            if (is_file($path) && is_executable($path)) {
                return $path;
            }
        }

        return null;
    }

    private function deleteDirectoryNoFollow(string $dir): bool
    {
        $it = new FilesystemIterator($dir, FilesystemIterator::CURRENT_AS_PATHNAME | FilesystemIterator::SKIP_DOTS);
        foreach ($it as $entry) {
            if (is_link($entry)) {
                if (! @unlink($entry)) {
                    return false;
                }
            } elseif (is_dir($entry)) {
                if (! $this->deleteDirectoryNoFollow($entry)) {
                    return false;
                }
            } else {
                if (! @unlink($entry)) {
                    return false;
                }
            }
        }

        return @rmdir($dir);
    }

    private function uniqueEntryName(string $dirAbs, string $filename): string
    {
        if (! file_exists($dirAbs.'/'.$filename) && ! is_link($dirAbs.'/'.$filename)) {
            return $filename;
        }

        $base = pathinfo($filename, PATHINFO_FILENAME);
        $ext = pathinfo($filename, PATHINFO_EXTENSION);

        for ($i = 1; $i <= 500; $i++) {
            $candidate = $ext !== '' ? "{$base} ({$i}).{$ext}" : "{$base} ({$i})";
            if (! file_exists($dirAbs.'/'.$candidate) && ! is_link($dirAbs.'/'.$candidate)) {
                return $candidate;
            }
        }

        return ($ext !== '' ? "{$base}-".Str::random(6).".{$ext}" : "{$base}-".Str::random(6));
    }

    /**
     * @return array<int, array{name: string, path: string}>
     */
    private function buildBreadcrumbs(string $cleanRel): array
    {
        if ($cleanRel === '') {
            return [];
        }

        $parts = explode('/', $cleanRel);
        $crumbs = [];
        $acc = '';
        foreach ($parts as $part) {
            $acc = $acc === '' ? $part : "{$acc}/{$part}";
            $crumbs[] = [
                'name' => $part,
                'path' => $acc,
            ];
        }

        return $crumbs;
    }

    private function normalizeAbsolutePath(string $path): ?string
    {
        if (str_contains($path, "\0") || str_contains($path, "\r") || str_contains($path, "\n")) {
            return null;
        }
        if (! str_starts_with($path, '/')) {
            return null;
        }

        $clean = [];
        foreach (explode('/', $path) as $seg) {
            if ($seg === '') {
                continue;
            }
            if ($seg === '.' || $seg === '..') {
                return null;
            }
            $clean[] = $seg;
        }

        return '/'.implode('/', $clean);
    }
}
