<?php

namespace App\Http\Controllers\Admin;

use App\Services\AvatarService;
use App\Services\HubStorageService;

use App\Enums\UserRole;
use App\Http\Controllers\Controller;
use App\Models\FolderPermission;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Inertia\Inertia;
use Inertia\Response;

class UserController extends Controller
{
    public function index(Request $request): Response
    {
        $actor = $request->user();
        $isSuperAdmin = $actor->hasRole(UserRole::SuperAdmin->value);
        $search = trim((string) $request->query('search', ''));
        $roleFilter = (string) $request->query('role', 'all');

        $validRoles = [
            'all',
            UserRole::SuperAdmin->value,
            UserRole::Admin->value,
            UserRole::User->value,
        ];

        if (! in_array($roleFilter, $validRoles, true)) {
            $roleFilter = 'all';
        }

        $query = User::query()
            ->with('roles:id,name')
            ->orderBy('name');

        if ($search !== '') {
            $query->where(function ($sub) use ($search) {
                $sub->where('name', 'like', "%{$search}%")
                    ->orWhere('username', 'like', "%{$search}%");
            });
        }

        if ($roleFilter !== 'all') {
            $query->role($roleFilter);
        }

        $permCounts = FolderPermission::query()
            ->selectRaw('user_id, COUNT(*) as total')
            ->groupBy('user_id')
            ->pluck('total', 'user_id');

        $sessionsSupported = $this->databaseSessionsAvailable();
        $sessionCounts = $sessionsSupported
            ? DB::table(config('session.table', 'sessions'))
                ->whereNotNull('user_id')
                ->selectRaw('user_id, COUNT(*) as total')
                ->groupBy('user_id')
                ->pluck('total', 'user_id')
            : collect();

        $users = $query->get()->map(function (User $user) use ($actor, $permCounts, $sessionCounts) {
            $primaryRole = $user->getRoleNames()->first() ?? UserRole::User->value;
            $canManage = $this->canManage($actor, $user);
            $isSelf = $user->id === $actor->id;

            return [
                'id' => $user->id,
                'name' => $user->name,
                'username' => $user->username,
                'avatar_url' => $user->avatarUrl(),
                'role' => $primaryRole,
                'role_label' => UserRole::tryFrom((string) $primaryRole)?->label() ?? 'Member',
                'is_admin_role' => in_array($primaryRole, [UserRole::SuperAdmin->value, UserRole::Admin->value], true),
                'folder_permissions_count' => (int) ($permCounts[$user->id] ?? 0),
                'active_sessions_count' => (int) ($sessionCounts[$user->id] ?? 0),
                'is_self' => $isSelf,
                'can_edit' => $canManage,
                'can_delete' => ! $isSelf && $canManage,
                'can_revoke_sessions' => ! $isSelf && $canManage,
                'created_at' => $user->created_at?->format('M j, Y'),
            ];
        });

        $assignableRoles = $isSuperAdmin
            ? [
                ['value' => UserRole::User->value, 'label' => UserRole::User->label()],
                ['value' => UserRole::Admin->value, 'label' => UserRole::Admin->label()],
                ['value' => UserRole::SuperAdmin->value, 'label' => UserRole::SuperAdmin->label()],
            ]
            : [
                ['value' => UserRole::User->value, 'label' => UserRole::User->label()],
            ];

        return Inertia::render('Admin/Users', [
            'isSuperAdmin' => $isSuperAdmin,
            'sessionsSupported' => $sessionsSupported,
            'assignableRoles' => $assignableRoles,
            'filters' => [
                'search' => $search,
                'role' => $roleFilter,
            ],
            'stats' => [
                'total' => User::count(),
                'superAdmins' => User::role(UserRole::SuperAdmin->value)->count(),
                'admins' => User::role(UserRole::Admin->value)->count(),
                'members' => User::role(UserRole::User->value)->count(),
            ],
            'users' => $users,
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $actor = $request->user();
        $allowedRoles = $this->allowedRolesFor($actor);

        $request->merge([
            'name' => trim((string) $request->input('name', '')),
            'username' => strtolower(trim((string) $request->input('username', ''))),
        ]);

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'username' => ['required', 'string', 'min:3', 'max:60', 'regex:/^[a-z0-9._-]+$/', Rule::unique('users', 'username')],
            'role' => ['required', Rule::in($allowedRoles)],
            'password' => ['required', 'string', Password::min(8), 'confirmed'],
        ], [
            'username.regex' => 'Username may only contain lowercase letters, numbers, dots, underscores, and hyphens.',
        ]);

        $user = User::create([
            'name' => $validated['name'],
            'username' => $validated['username'],
            'email' => null,
            'password' => Hash::make($validated['password']),
        ]);

        $user->forceFill(['email_verified_at' => now()])->save();
        $user->syncRoles([$validated['role']]);

        $roleLabel = UserRole::tryFrom($validated['role'])?->label() ?? $validated['role'];

        return back()->with('success', "Created {$roleLabel} account for {$user->name} (@{$user->username}).");
    }

    public function update(Request $request, User $user): RedirectResponse
    {
        $actor = $request->user();
        abort_unless($this->canManage($actor, $user), 403, 'You do not have permission to edit this account.');

        $allowedRoles = $this->allowedRolesFor($actor);

        $request->merge([
            'name' => trim((string) $request->input('name', '')),
            'username' => strtolower(trim((string) $request->input('username', ''))),
            'password' => $request->input('password') ?: null,
            'password_confirmation' => $request->input('password_confirmation') ?: null,
        ]);

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'username' => ['required', 'string', 'min:3', 'max:60', 'regex:/^[a-z0-9._-]+$/', Rule::unique('users', 'username')->ignore($user->id)],
            'role' => ['required', Rule::in($allowedRoles)],
            'password' => ['nullable', 'string', Password::min(8), 'confirmed'],
        ], [
            'username.regex' => 'Username may only contain lowercase letters, numbers, dots, underscores, and hyphens.',
        ]);

        $wasSuperAdmin = $user->hasRole(UserRole::SuperAdmin->value);
        $demotingSuperAdmin = $wasSuperAdmin && $validated['role'] !== UserRole::SuperAdmin->value;

        if ($demotingSuperAdmin && $user->id === $actor->id) {
            return back()->with('error', 'You cannot remove your own Super Admin role.');
        }

        if ($demotingSuperAdmin && User::role(UserRole::SuperAdmin->value)->count() <= 1) {
            return back()->with('error', 'At least one Super Admin account must remain.');
        }

        $attributes = [
            'name' => $validated['name'],
            'username' => $validated['username'],
        ];

        $passwordChanged = ! empty($validated['password']);
        if ($passwordChanged) {
            $attributes['password'] = Hash::make($validated['password']);
        }

        $user->update($attributes);
        $user->syncRoles([$validated['role']]);

        $revoked = 0;
        if ($passwordChanged && $user->id !== $actor->id) {
            $revoked = $this->revokeUserSessions($user->id);
        }

        $message = "Updated account for {$user->name}";
        if ($revoked > 0) {
            $message .= " and ended {$revoked} active session(s)";
        }

        return back()->with('success', $message.'.');
    }

    public function revokeSessions(Request $request, User $user): RedirectResponse
    {
        $actor = $request->user();

        if ($user->id === $actor->id) {
            return back()->with('error', 'Use Sign out to end your own session.');
        }

        abort_unless($this->canManage($actor, $user), 403, 'You do not have permission to manage sessions for this account.');

        $count = $this->revokeUserSessions($user->id);

        return back()->with('success', "Revoked {$count} active session(s) for {$user->name}.");
    }

    public function destroy(Request $request, User $user, HubStorageService $storage, AvatarService $avatars): RedirectResponse
    {
        $actor = $request->user();

        if ($user->id === $actor->id) {
            return back()->with('error', 'You cannot delete your own account.');
        }

        abort_unless($this->canManage($actor, $user), 403, 'You do not have permission to delete this account.');

        if ($user->hasRole(UserRole::SuperAdmin->value) && User::role(UserRole::SuperAdmin->value)->count() <= 1) {
            return back()->with('error', 'Cannot delete the last remaining Super Admin account.');
        }

        $name = $user->name;
        $avatarRoot = $user->avatar_storage_root;
        $avatarPath = $user->avatar_path;
        $this->revokeUserSessions($user->id);
        $user->delete();
        $avatars->delete($storage, $avatarRoot, $avatarPath);

        return back()->with('success', "Deleted account for {$name}.");
    }

    private function canManage(User $actor, User $target): bool
    {
        if ($actor->hasRole(UserRole::SuperAdmin->value)) {
            return true;
        }

        return ! $target->hasAnyRole([
            UserRole::SuperAdmin->value,
            UserRole::Admin->value,
        ]);
    }

    /**
     * @return array<int, string>
     */
    private function allowedRolesFor(User $actor): array
    {
        if ($actor->hasRole(UserRole::SuperAdmin->value)) {
            return [
                UserRole::User->value,
                UserRole::Admin->value,
                UserRole::SuperAdmin->value,
            ];
        }

        return [UserRole::User->value];
    }

    private function databaseSessionsAvailable(): bool
    {
        return config('session.driver') === 'database'
            && Schema::hasTable(config('session.table', 'sessions'));
    }

    private function revokeUserSessions(int $userId): int
    {
        if (! $this->databaseSessionsAvailable()) {
            return 0;
        }

        return DB::table(config('session.table', 'sessions'))
            ->where('user_id', $userId)
            ->delete();
    }
}
