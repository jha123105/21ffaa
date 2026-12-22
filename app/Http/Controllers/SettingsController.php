<?php

namespace App\Http\Controllers;

use App\Enums\UserRole;
use App\Models\ChatAttachment;
use App\Models\DriveFile;
use App\Models\MountedDirectory;
use App\Models\Setting;
use App\Services\AvatarService;
use App\Services\DriveThumbnailService;
use App\Services\HubStorageService;
use App\Services\MountedDirectoryService;
use App\Support\UploadLimits;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\UploadedFile;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rules\Password;
use Inertia\Inertia;
use Inertia\Response;

class SettingsController extends Controller
{
    public function index(Request $request, HubStorageService $storage, DriveThumbnailService $thumbs, MountedDirectoryService $mounts): Response
    {
        $user = $request->user();
        $isSuperAdmin = $user->hasRole(UserRole::SuperAdmin->value);
        $isAdmin = $isSuperAdmin || $user->hasRole(UserRole::Admin->value);
        $sessionsSupported = $this->databaseSessionsAvailable();
        $currentSessionId = $request->session()->getId();

        $sessions = $sessionsSupported
            ? DB::table(config('session.table', 'sessions'))
                ->where('user_id', $user->id)
                ->orderByDesc('last_activity')
                ->get()
                ->map(function ($row) use ($currentSessionId) {
                    $agent = (string) ($row->user_agent ?? '');

                    return [
                        'id' => (string) $row->id,
                        'ip_address' => (string) ($row->ip_address ?? 'Unknown'),
                        'device' => $this->summarizeUserAgent($agent),
                        'user_agent' => $agent,
                        'is_current' => (string) $row->id === $currentSessionId,
                        'last_active_human' => Carbon::createFromTimestamp((int) $row->last_activity)->diffForHumans(),
                        'last_active_full' => Carbon::createFromTimestamp((int) $row->last_activity)->format('M j, Y g:i A'),
                    ];
                })
                ->values()
            : [];

        return Inertia::render('Settings/Index', [
            'isSuperAdmin' => $isSuperAdmin,
            'isAdmin' => $isAdmin,
            'sessionsSupported' => $sessionsSupported,
            'sessions' => $sessions,
            'profile' => [
                'name' => $user->name,
                'username' => $user->username,
                'role_label' => UserRole::tryFrom((string) ($user->getRoleNames()->first() ?? 'user'))?->label() ?? 'Member',
                'permissions' => $user->getAllPermissions()->pluck('name')->values()->all(),
                'joined_at' => $user->created_at?->format('M j, Y'),
                'avatar_url' => $user->avatarUrl(),
                'max_avatar_label' => UploadLimits::formatBytes(min(10 * 1024 * 1024, max(256 * 1024, UploadLimits::effectiveMaxBytes()))),
            ],
            'hubSettings' => $isSuperAdmin ? [
                'app_name' => (string) (Setting::getValue('app_name', config('app.name', 'Cavern of Gianne')) ?? ''),
                'app_tagline' => (string) (Setting::getValue('app_tagline', 'Private Tailnet Hub') ?? ''),
                'hub_notice' => (string) (Setting::getValue('hub_notice', '') ?? ''),
                'chat_topic' => (string) (Setting::getValue('chat_topic', '') ?? ''),
                'ip_mode' => (string) (Setting::getValue('ip_mode', 'blocklist') ?? 'blocklist'),
            ] : null,
            'storageSettings' => $isSuperAdmin ? [
                'current_root' => $storage->currentRoot(),
                'default_root' => $storage->defaultRoot(),
                'is_custom' => $storage->isCustomRoot(),
                'drive_dir' => $storage->currentRoot().'/drive',
                'chat_dir' => $storage->currentRoot().'/chat',
                'is_writable' => $storage->isDirectoryWritable($storage->currentRoot()),
                'free_space_human' => $storage->humanBytes($storage->freeBytes($storage->currentRoot())),
                'total_space_human' => $storage->humanBytes($storage->totalBytes($storage->currentRoot())),
                'drive_files_count' => Schema::hasTable('files') ? DriveFile::count() : 0,
                'chat_attachments_count' => Schema::hasTable('chat_attachments') ? ChatAttachment::count() : 0,
                'files_outside_current' => $storage->countFilesOutside($storage->currentRoot()),
            ] : null,
            'mountedDirectories' => $isSuperAdmin && Schema::hasTable('mounted_directories')
                ? MountedDirectory::query()
                    ->when(
                        Schema::hasTable('mounted_directory_permissions'),
                        fn ($q) => $q->with(['userPermissions.user.roles', 'userPermissions.granter:id,name'])
                    )
                    ->orderBy('name')
                    ->get()
                    ->map(fn (MountedDirectory $m) => $mounts->mountSummary($m, $user, true))
                    ->values()
                : [],
            'assignableMountUsers' => $isSuperAdmin
                ? \App\Models\User::query()
                    ->whereDoesntHave('roles', fn ($q) => $q->where('name', UserRole::SuperAdmin->value))
                    ->with('roles')
                    ->orderBy('name')
                    ->get()
                    ->map(fn (\App\Models\User $member) => [
                        'id' => $member->id,
                        'name' => $member->name,
                        'username' => $member->username,
                        'role_label' => UserRole::tryFrom((string) ($member->getRoleNames()->first() ?? 'user'))?->label() ?? 'Member',
                        'avatar_url' => $member->avatarUrl(),
                    ])
                    ->values()
                : [],
            'uploadSettings' => $isSuperAdmin ? [
                'max_upload_size_mb' => UploadLimits::configuredMb(),
                'chat_max_upload_size_mb' => UploadLimits::chatConfiguredMb(),
                'min_mb' => UploadLimits::MIN_MB,
                'max_mb' => UploadLimits::MAX_MB,
                'effective_label' => UploadLimits::effectiveLabel(),
                'effective_mb' => UploadLimits::effectiveMaxMb(),
                'is_capped_by_php' => UploadLimits::isCappedByPhp(),
                'chat_effective_label' => UploadLimits::chatEffectiveLabel(),
                'chat_effective_mb' => UploadLimits::chatEffectiveMaxMb(),
                'chat_is_capped_by_php' => UploadLimits::chatIsCappedByPhp(),
                'php_upload_max' => UploadLimits::phpUploadMaxRaw() ?: 'Unlimited',
                'php_post_max' => UploadLimits::phpPostMaxRaw() ?: 'Unlimited',
                'php_memory_limit' => UploadLimits::phpMemoryLimitRaw() ?: 'Unlimited',
                'php_ini_path' => php_ini_loaded_file() ?: 'Unknown',
            ] : null,
            'systemInfo' => $isSuperAdmin ? [
                'thumbnail_engines' => $thumbs->capabilities(),
                'php_version' => PHP_VERSION,
                'laravel_version' => app()->version(),
                'environment' => app()->environment(),
                'broadcast_driver' => (string) config('broadcasting.default', 'log'),
                'session_driver' => (string) config('session.driver', 'file'),
                'client_ip' => $request->ip(),
            ] : null,
        ]);
    }

    public function updateAvatar(Request $request, HubStorageService $storage, AvatarService $avatars): RedirectResponse
    {
        $maxBytes = min(10 * 1024 * 1024, max(256 * 1024, UploadLimits::effectiveMaxBytes()));
        $maxKb = (int) max(1, floor($maxBytes / 1024));
        $maxLabel = UploadLimits::formatBytes($maxBytes);

        $validated = $request->validate(
            [
                'avatar' => ['required', 'file', 'image', 'mimes:jpg,jpeg,png,webp,gif', "max:{$maxKb}"],
            ],
            [
                'avatar.required' => 'Choose an image file to upload.',
                'avatar.image' => 'Profile picture must be a valid JPG, PNG, WebP, or GIF image.',
                'avatar.mimes' => 'Profile picture must be a JPG, PNG, WebP, or GIF image.',
                'avatar.max' => "Profile picture must be {$maxLabel} or smaller.",
                'avatar.uploaded' => "Upload failed (max {$maxLabel}).",
            ]
        );

        /** @var UploadedFile $file */
        $file = $validated['avatar'];
        $user = $request->user();
        $oldRoot = $user->avatar_storage_root;
        $oldPath = $user->avatar_path;

        try {
            $stored = $avatars->processAndStore($file, $storage);
        } catch (\RuntimeException $e) {
            return back()->withErrors(['avatar' => $e->getMessage()]);
        }

        $user->avatar_path = $stored['avatar_path'];
        $user->avatar_storage_root = $stored['avatar_storage_root'];
        $user->avatar_updated_at = now();
        $user->save();

        if ($oldPath && $oldPath !== $stored['avatar_path']) {
            $avatars->delete($storage, $oldRoot, $oldPath);
        }

        return back()->with('success', 'Profile picture updated.');
    }

    public function destroyAvatar(Request $request, HubStorageService $storage, AvatarService $avatars): RedirectResponse
    {
        $user = $request->user();
        $oldRoot = $user->avatar_storage_root;
        $oldPath = $user->avatar_path;

        $user->avatar_path = null;
        $user->avatar_storage_root = null;
        $user->avatar_updated_at = null;
        $user->save();

        $avatars->delete($storage, $oldRoot, $oldPath);

        return back()->with('success', 'Profile picture removed.');
    }

    public function updateProfile(Request $request): RedirectResponse
    {
        $request->merge([
            'name' => trim((string) $request->input('name', '')),
        ]);

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:120'],
        ]);

        $request->user()->update([
            'name' => $validated['name'],
        ]);

        return back()->with('success', 'Profile updated.');
    }

    public function updatePassword(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'current_password' => ['required', 'current_password'],
            'password' => ['required', 'string', Password::min(8), 'confirmed'],
        ]);

        $user = $request->user();
        $user->update([
            'password' => Hash::make($validated['password']),
        ]);

        if ($this->databaseSessionsAvailable()) {
            DB::table(config('session.table', 'sessions'))
                ->where('user_id', $user->id)
                ->where('id', '!=', $request->session()->getId())
                ->delete();
        }

        return back()->with('success', 'Password changed and other sessions signed out.');
    }

    public function destroySession(Request $request, string $sessionId): RedirectResponse
    {
        abort_unless($this->databaseSessionsAvailable(), 400, 'Session tracking requires database sessions.');

        if ($sessionId === $request->session()->getId()) {
            return back()->with('error', 'Use Sign out to end your current session.');
        }

        $deleted = DB::table(config('session.table', 'sessions'))
            ->where('user_id', $request->user()->id)
            ->where('id', $sessionId)
            ->delete();

        return $deleted > 0
            ? back()->with('success', 'Session revoked.')
            : back()->with('error', 'Session not found.');
    }

    public function revokeOtherSessions(Request $request): RedirectResponse
    {
        abort_unless($this->databaseSessionsAvailable(), 400, 'Session tracking requires database sessions.');

        $count = DB::table(config('session.table', 'sessions'))
            ->where('user_id', $request->user()->id)
            ->where('id', '!=', $request->session()->getId())
            ->delete();

        return back()->with('success', "Signed out {$count} other session(s).");
    }

    public function updateHub(Request $request): RedirectResponse
    {
        abort_unless($request->user()->hasRole(UserRole::SuperAdmin->value), 403);

        $request->merge([
            'app_name' => trim((string) $request->input('app_name', '')),
            'app_tagline' => trim((string) $request->input('app_tagline', '')),
            'hub_notice' => trim((string) $request->input('hub_notice', '')),
            'chat_topic' => trim((string) $request->input('chat_topic', '')),
        ]);

        $validated = $request->validate([
            'app_name' => ['required', 'string', 'max:60'],
            'app_tagline' => ['nullable', 'string', 'max:100'],
            'hub_notice' => ['nullable', 'string', 'max:240'],
            'chat_topic' => ['nullable', 'string', 'max:180'],
        ]);

        Setting::setValue('app_name', $validated['app_name']);
        Setting::setValue('app_tagline', (string) ($validated['app_tagline'] ?? ''));
        Setting::setValue('hub_notice', (string) ($validated['hub_notice'] ?? ''));
        Setting::setValue('chat_topic', (string) ($validated['chat_topic'] ?? ''));

        return back()->with('success', 'Hub settings saved.');
    }

    public function updateStorageDirectory(Request $request, HubStorageService $storage): RedirectResponse
    {
        abort_unless($request->user()->hasRole(UserRole::SuperAdmin->value), 403);

        $request->merge([
            'storage_root' => trim((string) $request->input('storage_root', '')),
        ]);

        $validated = $request->validate([
            'storage_root' => ['nullable', 'string', 'max:450'],
            'move_existing' => ['nullable', 'boolean'],
        ]);

        $requested = (string) ($validated['storage_root'] ?? '');
        $check = $storage->validateAndPrepare($requested);

        if (! $check['ok']) {
            return back()->with('error', $check['error']);
        }

        $resolved = $check['path'];
        Setting::setValue(
            HubStorageService::SETTING_KEY,
            $storage->isDefaultPath($resolved) ? null : $resolved
        );

        if (! empty($validated['move_existing'])) {
            $stats = $storage->moveExistingFilesTo($resolved);
            $message = "Storage directory set to {$resolved}. Moved {$stats['moved']} file(s)";
            if ($stats['missing'] > 0) {
                $message .= ", {$stats['missing']} missing";
            }
            if ($stats['failed'] > 0) {
                $message .= ", {$stats['failed']} failed";
            }

            return back()->with($stats['failed'] > 0 ? 'error' : 'success', $message.'.');
        }

        return back()->with(
            'success',
            $storage->isDefaultPath($resolved)
                ? "Storage directory reset to default ({$resolved})."
                : "Storage directory set to {$resolved}."
        );
    }

    public function moveStorageFiles(Request $request, HubStorageService $storage): RedirectResponse
    {
        abort_unless($request->user()->hasRole(UserRole::SuperAdmin->value), 403);

        $current = $storage->currentRoot();
        $check = $storage->validateAndPrepare($current);
        if (! $check['ok']) {
            return back()->with('error', $check['error']);
        }

        $stats = $storage->moveExistingFilesTo($check['path']);
        $message = "Moved {$stats['moved']} file(s) to {$check['path']}";
        if ($stats['missing'] > 0) {
            $message .= ", {$stats['missing']} missing";
        }
        if ($stats['failed'] > 0) {
            $message .= ", {$stats['failed']} failed";
        }

        return back()->with($stats['failed'] > 0 ? 'error' : 'success', $message.'.');
    }

    public function updateUploadSettings(Request $request): RedirectResponse
    {
        abort_unless($request->user()->hasRole(UserRole::SuperAdmin->value), 403);

        $validated = $request->validate([
            'max_upload_size_mb' => [
                'required',
                'integer',
                'min:'.UploadLimits::MIN_MB,
                'max:'.UploadLimits::MAX_MB,
            ],
            'chat_max_upload_size_mb' => [
                'sometimes',
                'required',
                'integer',
                'min:'.UploadLimits::MIN_MB,
                'max:'.UploadLimits::MAX_MB,
            ],
        ]);

        $driveMb = (int) $validated['max_upload_size_mb'];
        Setting::setValue(UploadLimits::SETTING_KEY, (string) $driveMb);
        $driveLabel = UploadLimits::formatBytes($driveMb * 1024 * 1024);

        $hasChat = array_key_exists('chat_max_upload_size_mb', $validated);
        if ($hasChat) {
            $chatMb = (int) $validated['chat_max_upload_size_mb'];
            Setting::setValue(UploadLimits::CHAT_SETTING_KEY, (string) $chatMb);
            $chatLabel = UploadLimits::formatBytes($chatMb * 1024 * 1024);
            $message = "Upload limits saved (Drive: {$driveLabel}, Chat: {$chatLabel}).";
        } else {
            $message = "Drive max upload size set to {$driveLabel}.";
        }

        if (UploadLimits::isCappedByPhp() || ($hasChat && UploadLimits::chatIsCappedByPhp())) {
            $message .= ' Note: active PHP limits still cap uploads at '.UploadLimits::formatBytes(UploadLimits::phpCeilingBytes()).'.';
        }

        return back()->with('success', $message);
    }

    private function databaseSessionsAvailable(): bool
    {
        return config('session.driver') === 'database'
            && Schema::hasTable(config('session.table', 'sessions'));
    }

    private function summarizeUserAgent(string $agent): string
    {
        if ($agent === '') {
            return 'Unknown device';
        }

        $browser = match (true) {
            str_contains($agent, 'Edg/') => 'Edge',
            str_contains($agent, 'Brave') => 'Brave',
            str_contains($agent, 'Firefox/') => 'Firefox',
            str_contains($agent, 'Chrome/') && ! str_contains($agent, 'Edg/') => 'Chrome',
            str_contains($agent, 'Safari/') && ! str_contains($agent, 'Chrome/') => 'Safari',
            default => 'Browser',
        };

        $os = match (true) {
            str_contains($agent, 'iPhone') => 'iPhone',
            str_contains($agent, 'iPad') => 'iPad',
            str_contains($agent, 'Android') => 'Android',
            str_contains($agent, 'Windows') => 'Windows',
            str_contains($agent, 'Mac OS X') => 'macOS',
            str_contains($agent, 'Linux') => 'Linux',
            default => 'Unknown OS',
        };

        return "{$browser} · {$os}";
    }
}
