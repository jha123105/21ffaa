<?php

namespace App\Services;

use App\Enums\UserRole;
use App\Models\DriveFile;
use App\Models\Folder;
use App\Models\FolderPermission;
use App\Models\User;
use Illuminate\Support\Collection;

class DriveAccessService
{
    /** @var Collection<int, Folder>|null */
    private ?Collection $folders = null;

    /** @var array<int, Collection<int, FolderPermission>> */
    private array $permissionsByUser = [];

    public function isAdmin(User $user): bool
    {
        return $user->hasAnyRole([
            UserRole::SuperAdmin->value,
            UserRole::Admin->value,
        ]);
    }

    public function canViewFolder(User $user, ?Folder $folder): bool
    {
        if ($this->isAdmin($user) || $folder === null) {
            return true;
        }

        $permissions = $this->userPermissions($user);
        $chain = $this->ancestorChain($folder); // root -> current folder

        // Explicit permission on the folder itself overrides inheritance
        if ($permissions->has($folder->id)) {
            return (bool) $permissions->get($folder->id)->can_view;
        }

        // Check nearest explicit ancestor permission first
        foreach (array_reverse(array_slice($chain, 0, -1)) as $ancestor) {
            if ($permissions->has($ancestor->id)) {
                return (bool) $permissions->get($ancestor->id)->can_view;
            }
        }

        // Otherwise, folder and all ancestors must be visible to all members
        foreach ($chain as $node) {
            if ($node->visibility !== 'members') {
                return false;
            }
        }

        return true;
    }

    public function canUploadToFolder(User $user, ?Folder $folder): bool
    {
        if ($this->isAdmin($user)) {
            return true;
        }

        // Regular users cannot upload directly to the root Drive
        if ($folder === null || ! $this->canViewFolder($user, $folder)) {
            return false;
        }

        $permissions = $this->userPermissions($user);
        $chain = $this->ancestorChain($folder); // root -> current folder

        // Nearest explicit permission row wins (allows revoking upload on a subfolder)
        foreach (array_reverse($chain) as $node) {
            if ($permissions->has($node->id)) {
                $perm = $permissions->get($node->id);
                return (bool) ($perm->can_view && $perm->can_upload);
            }
        }

        return false;
    }

    public function canViewFile(User $user, DriveFile $file): bool
    {
        if ($this->isAdmin($user) || $file->folder_id === null) {
            return true;
        }

        $folder = $this->findFolder($file->folder_id);

        return $folder !== null && $this->canViewFolder($user, $folder);
    }

    public function canModifyFile(User $user, DriveFile $file): bool
    {
        if ($this->isAdmin($user)) {
            return true;
        }

        if ($file->uploaded_by !== $user->id) {
            return false;
        }

        $folder = $file->folder_id ? $this->findFolder($file->folder_id) : null;

        return $folder !== null && $this->canUploadToFolder($user, $folder);
    }

    /**
     * @return array<int, array{id: int, name: string}>
     */
    public function breadcrumbs(User $user, Folder $folder): array
    {
        $items = [];

        foreach ($this->ancestorChain($folder) as $node) {
            if ($this->isAdmin($user) || $this->canViewFolder($user, $node)) {
                $items[] = [
                    'id' => $node->id,
                    'name' => $node->name,
                ];
            }
        }

        return $items;
    }

    /**
     * Nested folders shared explicitly with a member whose parent they cannot view.
     *
     * @return Collection<int, Folder>
     */
    public function sharedFoldersHiddenFromRoot(User $user): Collection
    {
        if ($this->isAdmin($user)) {
            return collect();
        }

        $permissions = $this->userPermissions($user)->filter(fn (FolderPermission $p) => $p->can_view);

        return $permissions->keys()
            ->map(fn (int $folderId) => $this->findFolder($folderId))
            ->filter(function (?Folder $folder) use ($user) {
                if ($folder === null || $folder->parent_id === null) {
                    return false;
                }

                $parent = $this->findFolder($folder->parent_id);
                return $parent !== null && ! $this->canViewFolder($user, $parent);
            })
            ->sortBy('name', SORT_NATURAL | SORT_FLAG_CASE)
            ->values();
    }

    /**
     * Collect all descendant folder IDs including the starting folder ID.
     *
     * @return array<int, int>
     */
    public function subtreeFolderIds(int $rootFolderId): array
    {
        $all = $this->allFolders();
        $childrenByParent = [];

        foreach ($all as $folder) {
            if ($folder->parent_id !== null) {
                $childrenByParent[$folder->parent_id][] = $folder->id;
            }
        }

        $ids = [];
        $queue = [$rootFolderId];
        $visited = [];

        while ($queue !== []) {
            $current = array_shift($queue);
            if (isset($visited[$current])) {
                continue;
            }
            $visited[$current] = true;
            $ids[] = $current;

            foreach ($childrenByParent[$current] ?? [] as $childId) {
                $queue[] = $childId;
            }
        }

        return $ids;
    }

    public function findFolder(int $id): ?Folder
    {
        return $this->allFolders()->get($id);
    }

    /**
     * @return Collection<int, Folder>
     */
    private function allFolders(): Collection
    {
        if ($this->folders === null) {
            $this->folders = Folder::query()
                ->select(['id', 'name', 'parent_id', 'visibility', 'created_by', 'created_at', 'updated_at'])
                ->get()
                ->keyBy('id');
        }

        return $this->folders;
    }

    /**
     * @return Collection<int, FolderPermission>
     */
    private function userPermissions(User $user): Collection
    {
        if (! isset($this->permissionsByUser[$user->id])) {
            $this->permissionsByUser[$user->id] = FolderPermission::query()
                ->where('user_id', $user->id)
                ->get()
                ->keyBy('folder_id');
        }

        return $this->permissionsByUser[$user->id];
    }

    /**
     * @return array<int, Folder>
     */
    private function ancestorChain(Folder $folder): array
    {
        $chain = [];
        $visited = [];
        $current = $this->findFolder($folder->id) ?? $folder;

        while ($current !== null && ! isset($visited[$current->id])) {
            $visited[$current->id] = true;
            $chain[] = $current;
            $current = $current->parent_id ? $this->findFolder($current->parent_id) : null;
        }

        return array_reverse($chain);
    }
}
