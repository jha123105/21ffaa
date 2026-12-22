<?php

namespace App\Http\Middleware;

use App\Enums\UserRole;
use App\Models\Setting;
use Illuminate\Http\Request;
use Inertia\Middleware;

class HandleInertiaRequests extends Middleware
{
    protected $rootView = 'app';

    public function version(Request $request): ?string
    {
        return parent::version($request);
    }

    /**
     * @return array<string, mixed>
     */
    public function share(Request $request): array
    {
        $user = $request->user();
        $roles = $user ? $user->getRoleNames()->values()->all() : [];
        $primaryRole = $roles[0] ?? null;

        $readSetting = function (string $key, string $default = ''): string {
            try {
                return (string) (Setting::getValue($key, $default) ?? $default);
            } catch (\Throwable) {
                return $default;
            }
        };

        $appName = $readSetting('app_name', config('app.name', 'Cavern of Gianne'));

        return [
            ...parent::share($request),
            'appName' => $appName !== '' ? $appName : 'Cavern of Gianne',
            'hub' => [
                'tagline' => $readSetting('app_tagline', 'Private Tailnet Hub'),
                'notice' => $readSetting('hub_notice', ''),
                'chatTopic' => $readSetting('chat_topic', ''),
            ],
            'clientIp' => $request->ip(),
            'auth' => [
                'user' => $user ? [
                    'id' => $user->id,
                    'name' => $user->name,
                    'username' => $user->username,
                    'avatar_url' => $user->avatarUrl(),
                    'roles' => $roles,
                    'primaryRole' => $primaryRole,
                    'roleLabel' => UserRole::tryFrom((string) $primaryRole)?->label() ?? 'Member',
                    'permissions' => $user->getAllPermissions()->pluck('name')->values()->all(),
                ] : null,
            ],
            'flash' => [
                'success' => fn () => $request->session()->get('success'),
                'error' => fn () => $request->session()->get('error'),
            ],
        ];
    }
}
