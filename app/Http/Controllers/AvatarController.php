<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\AvatarService;
use App\Services\HubStorageService;
use Illuminate\Filesystem\FilesystemAdapter;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class AvatarController extends Controller
{
    public function show(User $user, HubStorageService $storage, AvatarService $avatars): BinaryFileResponse
    {
        $avatarPath = (string) ($user->avatar_path ?? '');
        abort_if(
            $avatarPath === ''
            || ! str_starts_with($avatarPath, 'avatars/')
            || str_contains($avatarPath, '..')
            || str_contains($avatarPath, '\\'),
            404
        );

        $rawRoot = $user->avatar_storage_root !== null ? trim($user->avatar_storage_root) : '';
        if ($rawRoot !== '') {
            abort_if(! str_starts_with($rawRoot, '/') || str_contains($rawRoot, '..'), 404);
            $root = rtrim($rawRoot, '/');
        } else {
            $root = $storage->defaultRoot();
        }

        /** @var FilesystemAdapter $disk */
        $disk = $storage->diskForRoot($root);
        abort_unless($disk->exists($avatarPath), 404);

        return response()->file($disk->path($avatarPath), [
            'Content-Type' => $avatars->safeMime($avatarPath),
            'Content-Disposition' => 'inline',
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, max-age=86400',
        ]);
    }
}
