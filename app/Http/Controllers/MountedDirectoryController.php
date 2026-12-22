<?php

namespace App\Http\Controllers;

use App\Enums\UserRole;
use App\Models\MountedDirectory;
use App\Models\MountedDirectoryPermission;
use App\Models\User;
use App\Services\MountedDirectoryService;
use App\Support\UploadLimits;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

class MountedDirectoryController extends Controller
{
    public function show(Request $request, MountedDirectory $mountedDirectory, MountedDirectoryService $service): Response
    {
        $user = $request->user();
        $isSuperAdmin = $user->hasRole(UserRole::SuperAdmin->value);

        $this->requireMountAccess($request, $mountedDirectory, $service);
        abort_unless($mountedDirectory->is_enabled, 404, 'This custom directory is disabled.');

        $rawPath = (string) $request->query('path', '');
        $search = trim((string) $request->query('q', ''));
        $sort = (string) $request->query('sort', 'name');
        $dir = (string) $request->query('dir', 'asc');
        $page = max(1, (int) $request->query('page', 1));

        $listing = $service->listDirectory($mountedDirectory, $rawPath, $search, $sort, $dir, $page, 60);
        $postMaxBytes = UploadLimits::phpPostMaxBytes();

        $allMounts = $service->accessibleMountsFor($user, '', true)
            ->map(fn (MountedDirectory $m) => $service->mountSummary($m, $user))
            ->values();

        return Inertia::render('Drive/Mount', [
            'mount' => $service->mountSummary($mountedDirectory, $user),
            'isSuperAdmin' => $isSuperAdmin,
            'allMounts' => $allMounts,
            'currentPath' => $listing['ok'] ? $listing['current_path'] : ($service->normalizeRelativePath($rawPath) ?? ''),
            'breadcrumbs' => $listing['ok'] ? $listing['breadcrumbs'] : [],
            'entries' => $listing['ok'] ? $listing['entries'] : [],
            'counts' => $listing['ok'] ? $listing['counts'] : ['folders' => 0, 'files' => 0, 'total_items' => 0],
            'pagination' => $listing['ok']
                ? $listing['pagination']
                : ['page' => 1, 'per_page' => 60, 'total' => 0, 'last_page' => 1, 'has_prev' => false, 'has_next' => false],
            'filters' => [
                'q' => $search,
                'sort' => in_array($sort, ['name', 'size', 'mtime', 'type'], true) ? $sort : 'name',
                'dir' => strtolower($dir) === 'desc' ? 'desc' : 'asc',
            ],
            'error' => $listing['ok'] ? null : $listing['error'],
            'maxUploadBytes' => UploadLimits::effectiveMaxBytes(),
            'maxUploadLabel' => UploadLimits::effectiveLabel(),
            'maxRequestBytes' => $postMaxBytes,
            'maxRequestLabel' => $postMaxBytes > 0 ? UploadLimits::formatBytes($postMaxBytes) : '',
        ]);
    }

    public function stream(Request $request, MountedDirectory $mountedDirectory, MountedDirectoryService $service): BinaryFileResponse|StreamedResponse
    {
        $this->requireMountAccess($request, $mountedDirectory, $service);
        abort_unless($mountedDirectory->is_enabled, 404);

        $resolved = $service->resolveExisting($mountedDirectory, (string) $request->query('path', ''));
        abort_if($resolved === null || ! is_file($resolved['absolute']), 404, 'File not found.');

        $abs = $resolved['absolute'];
        $name = basename($abs);
        $ext = strtolower((string) pathinfo($name, PATHINFO_EXTENSION));
        $kind = $service->previewKindForExtension($ext);
        abort_if($kind === null, 415, 'Inline preview is disabled for this file type.');

        // Release session lock before streaming large media ranges
        $request->session()->save();

        if ($kind === 'text') {
            $maxBytes = 128 * 1024;
            $size = (int) (@filesize($abs) ?: 0);
            $truncated = $size > $maxBytes;

            return response()->stream(function () use ($abs, $maxBytes) {
                $fp = @fopen($abs, 'rb');
                if (! is_resource($fp)) {
                    return;
                }
                $remaining = $maxBytes;
                while ($remaining > 0 && ! feof($fp)) {
                    $chunk = fread($fp, min(8192, $remaining));
                    if ($chunk === false || $chunk === '') {
                        break;
                    }
                    echo $chunk;
                    $remaining -= strlen($chunk);
                }
                fclose($fp);
            }, 200, [
                'Content-Type' => 'text/plain; charset=utf-8',
                'X-Content-Type-Options' => 'nosniff',
                'X-Preview-Truncated' => $truncated ? '1' : '0',
                'Cache-Control' => 'private, no-store',
            ]);
        }

        $mime = $service->safeMimeForPath($abs, $ext);
        $response = response()->file($abs, [
            'Content-Type' => $mime,
            'X-Content-Type-Options' => 'nosniff',
            'Accept-Ranges' => 'bytes',
            'Cache-Control' => 'private, max-age=300',
        ]);
        $response->setContentDisposition('inline', $name);

        return $response;
    }

    public function download(Request $request, MountedDirectory $mountedDirectory, MountedDirectoryService $service): BinaryFileResponse
    {
        $this->requireMountAccess($request, $mountedDirectory, $service);
        abort_unless($mountedDirectory->is_enabled, 404);

        $resolved = $service->resolveExisting($mountedDirectory, (string) $request->query('path', ''));
        abort_if($resolved === null || ! is_file($resolved['absolute']), 404, 'File not found.');

        $request->session()->save();

        return response()->download($resolved['absolute'], basename($resolved['absolute']), [
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function thumbnail(Request $request, MountedDirectory $mountedDirectory, MountedDirectoryService $service): BinaryFileResponse
    {
        $this->requireMountAccess($request, $mountedDirectory, $service);
        abort_unless($mountedDirectory->is_enabled, 404);

        $resolved = $service->resolveExisting($mountedDirectory, (string) $request->query('path', ''));
        abort_if($resolved === null || ! is_file($resolved['absolute']), 404);

        $abs = $resolved['absolute'];
        $ext = strtolower((string) pathinfo($abs, PATHINFO_EXTENSION));
        $thumbPath = $service->ensureThumbnail($mountedDirectory, $abs, $resolved['relative'], $ext);
        abort_if($thumbPath === null || ! is_file($thumbPath), 404);

        $request->session()->save();

        return response()->file($thumbPath, [
            'Content-Type' => 'image/jpeg',
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, max-age=86400',
        ]);
    }

    public function storeFolder(Request $request, MountedDirectory $mountedDirectory, MountedDirectoryService $service): RedirectResponse
    {
        $this->requireMountWriteAccess($request, $mountedDirectory, $service);

        $validated = $request->validate([
            'path' => ['nullable', 'string', 'max:2000'],
            'name' => ['required', 'string', 'max:255'],
        ]);

        $res = $service->createFolder($mountedDirectory, (string) ($validated['path'] ?? ''), $validated['name']);
        if (! $res['ok']) {
            return back()->with('error', $res['error']);
        }

        return back()->with('success', "Created folder \"{$res['name']}\".");
    }

    public function storeFiles(Request $request, MountedDirectory $mountedDirectory, MountedDirectoryService $service): JsonResponse|RedirectResponse
    {
        $this->requireMountWriteAccess($request, $mountedDirectory, $service);

        $maxKb = UploadLimits::effectiveMaxKb();
        $maxLabel = UploadLimits::effectiveLabel();

        $validated = $request->validate(
            [
                'path' => ['nullable', 'string', 'max:2000'],
                'files' => ['required', 'array', 'min:1', 'max:20'],
                'files.*' => ['required', 'file', "max:{$maxKb}"],
            ],
            [
                'files.*.max' => "Each file must be {$maxLabel} or smaller.",
                'files.*.uploaded' => "One of the files failed to upload (server limit is {$maxLabel}).",
            ]
        );

        $parentRel = (string) ($validated['path'] ?? '');
        $saved = [];
        $errors = [];

        foreach ($request->file('files', []) as $uploaded) {
            $res = $service->storeUploadedFile($mountedDirectory, $parentRel, $uploaded);
            if ($res['ok']) {
                $saved[] = $res['name'];
            } else {
                $errors[] = $res['error'];
            }
        }

        if ($request->expectsJson()) {
            if ($errors !== [] && $saved === []) {
                return response()->json(['message' => implode(' ', $errors), 'saved' => $saved, 'errors' => $errors], 422);
            }

            return response()->json([
                'message' => count($saved).' file(s) uploaded.'.($errors !== [] ? ' '.implode(' ', $errors) : ''),
                'saved' => $saved,
                'errors' => $errors,
            ]);
        }

        if ($errors !== [] && $saved === []) {
            return back()->with('error', implode(' ', $errors));
        }

        $msg = 'Uploaded '.count($saved).' file(s).';
        if ($errors !== []) {
            $msg .= ' Some failed: '.implode(' ', $errors);
        }

        return back()->with($errors !== [] ? 'error' : 'success', $msg);
    }

    public function rename(Request $request, MountedDirectory $mountedDirectory, MountedDirectoryService $service): RedirectResponse
    {
        $this->requireMountWriteAccess($request, $mountedDirectory, $service);

        $validated = $request->validate([
            'path' => ['required', 'string', 'max:2000'],
            'name' => ['required', 'string', 'max:255'],
        ]);

        $res = $service->renameItem($mountedDirectory, $validated['path'], $validated['name']);
        if (! $res['ok']) {
            return back()->with('error', $res['error']);
        }

        return back()->with('success', "Renamed to \"{$res['name']}\".");
    }

    public function destroyItem(Request $request, MountedDirectory $mountedDirectory, MountedDirectoryService $service): RedirectResponse
    {
        $this->requireMountWriteAccess($request, $mountedDirectory, $service);

        $validated = $request->validate([
            'path' => ['required', 'string', 'max:2000'],
        ]);

        $res = $service->deleteItem($mountedDirectory, $validated['path']);
        if (! $res['ok']) {
            return back()->with('error', $res['error']);
        }

        return back()->with('success', 'Item deleted from disk.');
    }

    public function storeMount(Request $request, MountedDirectoryService $service): RedirectResponse
    {
        $this->requireSuperAdmin($request);

        $request->merge([
            'name' => trim((string) $request->input('name', '')),
            'root_path' => trim((string) $request->input('root_path', '')),
        ]);

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:80'],
            'root_path' => ['required', 'string', 'max:450'],
            'allow_write' => ['nullable', 'boolean'],
        ]);

        $check = $service->validateRootPath($validated['root_path']);
        if (! $check['ok']) {
            return back()->with('error', $check['error']);
        }

        $exists = MountedDirectory::where('root_path', $check['path'])->exists();
        if ($exists) {
            return back()->with('error', "Directory \"{$check['path']}\" is already added.");
        }

        MountedDirectory::create([
            'name' => $validated['name'],
            'root_path' => $check['path'],
            'is_enabled' => true,
            'allow_write' => (bool) ($validated['allow_write'] ?? true),
            'created_by' => $request->user()->id,
        ]);

        return back()->with('success', "Mounted \"{$validated['name']}\" ({$check['path']}). Open Drive to browse it.");
    }

    public function updateMount(Request $request, MountedDirectory $mountedDirectory, MountedDirectoryService $service): RedirectResponse
    {
        $this->requireSuperAdmin($request);

        $request->merge([
            'name' => trim((string) $request->input('name', $mountedDirectory->name)),
            'root_path' => trim((string) $request->input('root_path', $mountedDirectory->root_path)),
        ]);

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:80'],
            'root_path' => ['required', 'string', 'max:450'],
            'allow_write' => ['required', 'boolean'],
            'is_enabled' => ['required', 'boolean'],
        ]);

        $check = $service->validateRootPath($validated['root_path']);
        if (! $check['ok']) {
            return back()->with('error', $check['error']);
        }

        $duplicate = MountedDirectory::where('root_path', $check['path'])
            ->where('id', '!=', $mountedDirectory->id)
            ->exists();
        if ($duplicate) {
            return back()->with('error', "Another entry already uses \"{$check['path']}\".");
        }

        $pathChanged = $check['path'] !== $mountedDirectory->root_path;

        $mountedDirectory->update([
            'name' => $validated['name'],
            'root_path' => $check['path'],
            'allow_write' => (bool) $validated['allow_write'],
            'is_enabled' => (bool) $validated['is_enabled'],
        ]);

        if ($pathChanged) {
            $service->purgeThumbnailsForMount($mountedDirectory);
        }

        return back()->with('success', "Updated \"{$mountedDirectory->name}\".");
    }

    public function destroyMount(Request $request, MountedDirectory $mountedDirectory, MountedDirectoryService $service): RedirectResponse
    {
        $this->requireSuperAdmin($request);

        $label = $mountedDirectory->name;
        $service->purgeThumbnailsForMount($mountedDirectory);
        $mountedDirectory->delete();

        return back()->with('success', "Removed \"{$label}\" from Drive. Your files on disk were not touched.");
    }

    public function savePermission(Request $request, MountedDirectory $mountedDirectory): RedirectResponse
    {
        $this->requireSuperAdmin($request);

        $validated = $request->validate([
            'user_id' => ['required', 'integer', 'exists:users,id'],
            'can_write' => ['nullable', 'boolean'],
        ]);

        $target = User::findOrFail($validated['user_id']);
        if ($target->hasRole(UserRole::SuperAdmin->value)) {
            return back()->with('error', 'Super Admins already have full access to all custom directories.');
        }

        $canWrite = (bool) ($validated['can_write'] ?? false);

        MountedDirectoryPermission::updateOrCreate(
            [
                'mounted_directory_id' => $mountedDirectory->id,
                'user_id' => $target->id,
            ],
            [
                'can_write' => $canWrite,
                'granted_by' => $request->user()->id,
            ]
        );

        $mode = $canWrite ? 'Read & write' : 'Read-only';

        return back()->with('success', "Set {$target->name}'s access on \"{$mountedDirectory->name}\" to {$mode}.");
    }

    public function destroyPermission(Request $request, MountedDirectory $mountedDirectory, MountedDirectoryPermission $permission): RedirectResponse
    {
        $this->requireSuperAdmin($request);
        abort_unless($permission->mounted_directory_id === $mountedDirectory->id, 404);

        $name = $permission->user?->name ?? 'User';
        $permission->delete();

        return back()->with('success', "Removed {$name}'s access to \"{$mountedDirectory->name}\".");
    }

    private function requireMountAccess(Request $request, MountedDirectory $mountedDirectory, MountedDirectoryService $service): void
    {
        $user = $request->user();
        abort_unless($user && $service->userHasAccess($user, $mountedDirectory), 403, 'You do not have access to this directory.');
    }

    private function requireMountWriteAccess(Request $request, MountedDirectory $mountedDirectory, MountedDirectoryService $service): void
    {
        $this->requireMountAccess($request, $mountedDirectory, $service);
        abort_unless($mountedDirectory->is_enabled, 404, 'This custom directory is disabled.');
        abort_unless($service->userCanWrite($request->user(), $mountedDirectory), 403, 'This directory is read-only for your account.');
    }

    private function requireSuperAdmin(Request $request): void
    {
        abort_unless($request->user()?->hasRole(UserRole::SuperAdmin->value), 403);
    }
}
