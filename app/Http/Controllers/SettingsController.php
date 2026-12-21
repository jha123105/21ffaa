<?php

namespace App\Http\Controllers;

use App\Enums\UserRole;
use App\Models\Setting;
use Illuminate\Http\RedirectResponse;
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
    public function index(Request $request): Response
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
            ],
            'hubSettings' => $isSuperAdmin ? [
                'app_name' => (string) (Setting::getValue('app_name', config('app.name', 'Cavern of Gianne')) ?? ''),
                'app_tagline' => (string) (Setting::getValue('app_tagline', 'Private Tailnet Hub') ?? ''),
                'hub_notice' => (string) (Setting::getValue('hub_notice', '') ?? ''),
                'chat_topic' => (string) (Setting::getValue('chat_topic', '') ?? ''),
                'ip_mode' => (string) (Setting::getValue('ip_mode', 'blocklist') ?? 'blocklist'),
            ] : null,
            'systemInfo' => $isSuperAdmin ? [
                'php_version' => PHP_VERSION,
                'laravel_version' => app()->version(),
                'environment' => app()->environment(),
                'broadcast_driver' => (string) config('broadcasting.default', 'log'),
                'session_driver' => (string) config('session.driver', 'file'),
                'client_ip' => $request->ip(),
            ] : null,
        ]);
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
