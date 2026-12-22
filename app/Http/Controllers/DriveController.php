<?php

namespace App\Http\Controllers;

use App\Enums\UserRole;
use App\Models\DriveFile;
use App\Models\Folder;
use App\Models\FolderPermission;
use App\Models\MountedDirectory;
use App\Models\User;
use App\Services\DriveAccessService;
use App\Services\DriveThumbnailService;
use App\Services\HubStorageService;
use App\Services\MountedDirectoryService;
use App\Support\UploadLimits;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

class DriveController extends Controller
{
    public function index(Request $request, DriveAccessService $access, DriveThumbnailService $thumbs, MountedDirectoryService $mounts): Response
    {
        $user = $request->user();
        $isAdmin = $access->isAdmin($user);
        $isSuperAdmin = $user->hasRole(UserRole::SuperAdmin->value);
        $search = trim((string) $request->query('search', ''));
        $folderId = $request->query('folder');
        $currentFolder = null;

        if ($folderId !== null && $folderId !== '') {
            $currentFolder = Folder::query()->with('creator:id,name')->findOrFail((int) $folderId);
            abort_unless($access->canViewFolder($user, $currentFolder), 403, 'You do not have permission to view this folder.');
        }

        if ($search !== '') {
            $folders = Folder::query()
                ->with('creator:id,name')
                ->withCount(['children', 'files', 'permissions'])
                ->where('name', 'like', "%{$search}%")
                ->orderBy('name')
                ->get()
                ->filter(fn (Folder $folder) => $access->canViewFolder($user, $folder))
                ->values();

            $files = DriveFile::query()
                ->with(['uploader:id,name', 'folder:id,name'])
                ->where('original_name', 'like', "%{$search}%")
                ->orderByDesc('created_at')
                ->get()
                ->filter(fn (DriveFile $file) => $access->canViewFile($user, $file))
                ->values();
        } else {
            $folders = Folder::query()
                ->with('creator:id,name')
                ->withCount(['children', 'files', 'permissions'])
                ->where('parent_id', $currentFolder?->id)
                ->orderBy('name')
                ->get()
                ->filter(fn (Folder $folder) => $access->canViewFolder($user, $folder))
                ->values();

            $files = DriveFile::query()
                ->with(['uploader:id,name', 'folder:id,name'])
                ->where('folder_id', $currentFolder?->id)
                ->orderByDesc('created_at')
                ->get();
        }

        $sharedFolders = ($currentFolder === null && $search === '')
            ? $access->sharedFoldersHiddenFromRoot($user)->map(fn (Folder $folder) => [
                'id' => $folder->id,
                'name' => $folder->name,
                'visibility' => $folder->visibility,
                'can_upload' => $access->canUploadToFolder($user, $folder),
            ])->values()
            : collect();

        $folderPermissions = [];
        $assignableUsers = [];

        if ($isAdmin && $currentFolder !== null) {
            $folderPermissions = FolderPermission::query()
                ->with(['user:id,name,username', 'granter:id,name'])
                ->where('folder_id', $currentFolder->id)
                ->get()
                ->sortBy(fn (FolderPermission $perm) => strtolower($perm->user?->name ?? ''))
                ->values()
                ->map(fn (FolderPermission $perm) => [
                    'id' => $perm->id,
                    'user_id' => $perm->user_id,
                    'user_name' => $perm->user?->name ?? 'Deleted User',
                    'user_username' => $perm->user?->username ?? '',
                    'can_view' => $perm->can_view,
                    'can_upload' => $perm->can_upload,
                    'granted_by' => $perm->granter?->name ?? 'System',
                ]);

            $assignableUsers = User::query()
                ->role(UserRole::User->value)
                ->orderBy('name')
                ->get(['id', 'name', 'username'])
                ->map(fn (User $member) => [
                    'id' => $member->id,
                    'name' => $member->name,
                    'username' => $member->username,
                ]);
        }

        return Inertia::render('Drive/Index', [
            'isAdmin' => $isAdmin,
            'currentUserId' => $user->id,
            'search' => $search,
            'canCreateFolder' => $isAdmin && $search === '',
            'canUploadHere' => $search === '' && $access->canUploadToFolder($user, $currentFolder),
            'maxUploadLabel' => UploadLimits::effectiveLabel(),
            'maxUploadBytes' => UploadLimits::effectiveMaxBytes(),
            'phpPostMaxBytes' => UploadLimits::phpPostMaxBytes(),
            'maxUploadCappedByPhp' => UploadLimits::isCappedByPhp(),
            'currentFolder' => $currentFolder ? [
                'id' => $currentFolder->id,
                'name' => $currentFolder->name,
                'parent_id' => $currentFolder->parent_id,
                'visibility' => $currentFolder->visibility,
                'can_upload' => $access->canUploadToFolder($user, $currentFolder),
                'can_manage' => $isAdmin,
                'created_by' => $currentFolder->creator?->name ?? 'System',
            ] : null,
            'breadcrumbs' => $currentFolder ? $access->breadcrumbs($user, $currentFolder) : [],
            'sharedFolders' => $sharedFolders,
            'folders' => $folders->map(fn (Folder $folder) => [
                'id' => $folder->id,
                'name' => $folder->name,
                'visibility' => $folder->visibility,
                'subfolders_count' => $folder->children_count,
                'files_count' => $folder->files_count,
                'permissions_count' => $isAdmin ? $folder->permissions_count : null,
                'can_upload' => $access->canUploadToFolder($user, $folder),
                'can_manage' => $isAdmin,
                'created_by' => $folder->creator?->name ?? 'System',
                'updated_at' => $folder->updated_at?->format('M j, Y g:i A'),
                'updated_at_ts' => $folder->updated_at?->timestamp ?? 0,
            ]),
            'files' => $files->map(function (DriveFile $file) use ($user, $access, $thumbs) {
                $previewKind = $file->previewKind();
                $canModify = $access->canModifyFile($user, $file);
                $category = $thumbs->category($file);
                $hasThumb = $thumbs->hasThumbnailCandidate($file);

                return [
                    'id' => $file->id,
                    'folder_id' => $file->folder_id,
                    'folder_name' => $file->folder?->name ?? 'My Drive',
                    'original_name' => $file->original_name,
                    'mime_type' => $file->mime_type,
                    'category' => $category,
                    'size_bytes' => (int) $file->size,
                    'size_human' => $file->humanSize(),
                    'extension' => strtoupper(pathinfo($file->original_name, PATHINFO_EXTENSION) ?: 'FILE'),
                    'can_preview' => $previewKind !== null,
                    'preview_kind' => $previewKind,
                    'can_rename' => $canModify,
                    'can_delete' => $canModify,
                    'uploaded_by_id' => $file->uploaded_by,
                    'uploaded_by' => $file->uploader?->name ?? 'System',
                    'created_at' => $file->created_at?->format('M j, Y g:i A'),
                    'created_at_ts' => $file->created_at?->timestamp ?? 0,
                    'download_url' => route('drive.files.download', $file),
                    'preview_url' => $previewKind !== null ? route('drive.files.preview', $file) : null,
                    'thumbnail_url' => $hasThumb
                        ? route('drive.files.thumbnail', ['driveFile' => $file, 'v' => (int) $file->size])
                        : null,
                    'text_snippet' => (! $hasThumb && $category === 'code') ? $thumbs->textSnippet($file) : null,
                ];
            }),
            'folderPermissions' => $folderPermissions,
            'assignableUsers' => $assignableUsers,
            'isSuperAdmin' => $isSuperAdmin,
            'mountedDirectories' => ($isSuperAdmin && $currentFolder === null)
                ? MountedDirectory::query()
                    ->where('is_enabled', true)
                    ->when($search !== '', fn ($q) => $q->where('name', 'like', "%{$search}%"))
                    ->orderBy('name')
                    ->get()
                    ->map(fn (MountedDirectory $m) => $mounts->mountSummary($m))
                    ->values()
                : [],
        ]);
    }

    public function thumbnail(
        Request $request,
        DriveFile $driveFile,
        DriveAccessService $access,
        DriveThumbnailService $thumbs
    ): BinaryFileResponse|HttpResponse {
        abort_unless($access->canViewFile($request->user(), $driveFile), 403, 'You do not have permission to view this file.');

        $thumb = $thumbs->getOrCreate($driveFile);
        if ($thumb === null) {
            return response('', 404);
        }

        $response = response()->file($thumb['path'], [
            'Content-Type' => $thumb['mime'],
            'X-Content-Type-Options' => 'nosniff',
        ]);
        $response->setPrivate();
        $response->setMaxAge(604800);
        $response->setEtag(sha1($thumb['path'].'|'.(int) @filemtime($thumb['path'])));
        $response->isNotModified($request);

        return $response;
    }

    public function storeFolder(Request $request, DriveAccessService $access): RedirectResponse
    {
        abort_unless($access->isAdmin($request->user()), 403, 'Only Admins can create folders.');

        $request->merge([
            'name' => trim((string) $request->input('name', '')),
            'parent_id' => $request->input('parent_id') ?: null,
        ]);

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:160'],
            'parent_id' => ['nullable', 'integer', 'exists:folders,id'],
            'visibility' => ['required', Rule::in(['members', 'restricted'])],
        ]);

        $duplicate = Folder::query()
            ->where('parent_id', $validated['parent_id'])
            ->whereRaw('LOWER(name) = ?', [Str::lower($validated['name'])])
            ->exists();

        if ($duplicate) {
            return back()->with('error', "A folder named \"{$validated['name']}\" already exists here.");
        }

        $folder = Folder::create([
            'name' => $validated['name'],
            'parent_id' => $validated['parent_id'],
            'visibility' => $validated['visibility'],
            'created_by' => $request->user()->id,
        ]);

        return back()->with('success', "Created folder \"{$folder->name}\".");
    }

    public function updateFolder(Request $request, Folder $folder, DriveAccessService $access): RedirectResponse
    {
        abort_unless($access->isAdmin($request->user()), 403, 'Only Admins can edit folders.');

        $request->merge([
            'name' => trim((string) $request->input('name', '')),
        ]);

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:160'],
            'visibility' => ['required', Rule::in(['members', 'restricted'])],
        ]);

        $duplicate = Folder::query()
            ->where('parent_id', $folder->parent_id)
            ->where('id', '!=', $folder->id)
            ->whereRaw('LOWER(name) = ?', [Str::lower($validated['name'])])
            ->exists();

        if ($duplicate) {
            return back()->with('error', "Another folder named \"{$validated['name']}\" already exists at this level.");
        }

        $folder->update($validated);

        return back()->with('success', "Updated folder \"{$folder->name}\".");
    }

    public function destroyFolder(
        Request $request,
        Folder $folder,
        DriveAccessService $access,
        HubStorageService $storage,
        DriveThumbnailService $thumbs
    ): RedirectResponse {
        abort_unless($access->isAdmin($request->user()), 403, 'Only Admins can delete folders.');

        $parentId = $folder->parent_id;
        $folderName = $folder->name;

        $subtreeIds = $access->subtreeFolderIds($folder->id);
        $files = DriveFile::query()->whereIn('folder_id', $subtreeIds)->get(['id', 'disk', 'storage_root', 'stored_path', 'size']);

        foreach ($files as $file) {
            $thumbs->deleteForFile($file);
            $storage->delete($file);
        }

        $folder->delete();

        $redirect = $parentId
            ? redirect()->route('drive.index', ['folder' => $parentId])
            : redirect()->route('drive.index');

        return $redirect->with('success', "Deleted folder \"{$folderName}\" and {$files->count()} file(s).");
    }

    public function savePermission(Request $request, Folder $folder, DriveAccessService $access): RedirectResponse
    {
        abort_unless($access->isAdmin($request->user()), 403, 'Only Admins can manage folder access.');

        $validated = $request->validate([
            'user_id' => ['required', 'integer', 'exists:users,id'],
            'can_view' => ['required', 'boolean'],
            'can_upload' => ['required', 'boolean'],
        ]);

        $targetUser = User::query()->findOrFail($validated['user_id']);

        if ($access->isAdmin($targetUser)) {
            return back()->with('error', 'Admins and Super Admins already have full access to all folders.');
        }

        $canUpload = (bool) $validated['can_upload'];
        $canView = $canUpload ? true : (bool) $validated['can_view'];

        FolderPermission::query()->updateOrCreate(
            [
                'folder_id' => $folder->id,
                'user_id' => $targetUser->id,
            ],
            [
                'can_view' => $canView,
                'can_upload' => $canUpload,
                'granted_by' => $request->user()->id,
            ]
        );

        return back()->with('success', "Updated permissions for {$targetUser->name} on \"{$folder->name}\".");
    }

    public function destroyPermission(
        Request $request,
        Folder $folder,
        FolderPermission $permission,
        DriveAccessService $access
    ): RedirectResponse {
        abort_unless($access->isAdmin($request->user()), 403, 'Only Admins can manage folder access.');
        abort_unless($permission->folder_id === $folder->id, 404);

        $permission->delete();

        return back()->with('success', 'Removed folder access override.');
    }

    public function storeFiles(Request $request, DriveAccessService $access, HubStorageService $storage): RedirectResponse
    {
        $folderId = $request->input('folder_id') ?: null;
        $folder = $folderId !== null ? Folder::query()->findOrFail((int) $folderId) : null;

        abort_unless($access->canUploadToFolder($request->user(), $folder), 403, 'You do not have upload permission for this folder.');

        $maxKb = UploadLimits::effectiveMaxKb();
        $maxLabel = UploadLimits::effectiveLabel();

        $validated = $request->validate(
            [
                'folder_id' => ['nullable', 'integer', 'exists:folders,id'],
                'files' => ['required', 'array', 'min:1', 'max:20'],
                'files.*' => ['required', 'file', "max:{$maxKb}"],
            ],
            [
                'files.*.max' => "Each file must be {$maxLabel} or smaller.",
                'files.*.uploaded' => "One of the files failed to upload (server limit is {$maxLabel}).",
            ]
        );

        $count = 0;

        foreach ($validated['files'] as $uploaded) {
            $originalName = Str::limit(basename($uploaded->getClientOriginalName()), 240, '');
            $extension = strtolower(preg_replace('/[^a-zA-Z0-9]/', '', (string) $uploaded->getClientOriginalExtension()));
            $storedFilename = (string) Str::uuid().($extension !== '' ? ".{$extension}" : '');

            $stored = $storage->store('drive', $uploaded, $storedFilename);

            if ($stored === false) {
                return back()->with('error', "Failed to store \"{$originalName}\" on disk.");
            }

            DriveFile::create([
                'folder_id' => $folder?->id,
                'original_name' => $originalName !== '' ? $originalName : $storedFilename,
                'stored_path' => $stored['stored_path'],
                'disk' => 'local',
                'storage_root' => $stored['storage_root'],
                'mime_type' => Str::limit((string) ($uploaded->getMimeType() ?: 'application/octet-stream'), 150, ''),
                'size' => (int) ($uploaded->getSize() ?: 0),
                'uploaded_by' => $request->user()->id,
            ]);

            $count++;
        }

        return back()->with('success', "Uploaded {$count} file(s) securely.");
    }

    public function download(Request $request, DriveFile $driveFile, DriveAccessService $access, HubStorageService $storage): StreamedResponse
    {
        abort_unless($access->canViewFile($request->user(), $driveFile), 403, 'You do not have permission to download this file.');
        $disk = $storage->diskForRecord($driveFile);
        abort_unless($disk->exists($driveFile->stored_path), 404, 'File missing from private storage.');

        return $disk->download(
            $driveFile->stored_path,
            $driveFile->safeDownloadName(),
            ['X-Content-Type-Options' => 'nosniff']
        );
    }

    public function preview(Request $request, DriveFile $driveFile, DriveAccessService $access, HubStorageService $storage): BinaryFileResponse
    {
        abort_unless($access->canViewFile($request->user(), $driveFile), 403, 'You do not have permission to preview this file.');
        abort_unless($driveFile->previewKind() !== null, 415, 'Preview is disabled for this file type. Please download it instead.');
        $disk = $storage->diskForRecord($driveFile);
        abort_unless($disk->exists($driveFile->stored_path), 404, 'File missing from private storage.');

        $mime = str_starts_with(strtolower($driveFile->mime_type), 'text/plain')
            ? 'text/plain; charset=UTF-8'
            : $driveFile->mime_type;

        return response()->file(
            $disk->path($driveFile->stored_path),
            [
                'Content-Type' => $mime,
                'Content-Disposition' => 'inline; filename="'.$driveFile->safeDownloadName().'"',
                'X-Content-Type-Options' => 'nosniff',
            ]
        );
    }

    public function updateFile(Request $request, DriveFile $driveFile, DriveAccessService $access): RedirectResponse
    {
        abort_unless($access->canModifyFile($request->user(), $driveFile), 403, 'You cannot rename this file.');

        $request->merge([
            'original_name' => trim(str_replace(['/', '\\'], '', (string) $request->input('original_name', ''))),
        ]);

        $validated = $request->validate([
            'original_name' => ['required', 'string', 'max:240'],
        ]);

        $driveFile->update([
            'original_name' => $validated['original_name'],
        ]);

        return back()->with('success', "Renamed file to \"{$driveFile->original_name}\".");
    }

    public function destroyFile(
        Request $request,
        DriveFile $driveFile,
        DriveAccessService $access,
        HubStorageService $storage,
        DriveThumbnailService $thumbs
    ): RedirectResponse {
        abort_unless($access->canModifyFile($request->user(), $driveFile), 403, 'You cannot delete this file.');

        $name = $driveFile->original_name;
        $thumbs->deleteForFile($driveFile);
        $storage->delete($driveFile);
        $driveFile->delete();

        return back()->with('success', "Deleted \"{$name}\".");
    }
}