<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\IpAccessLog;
use App\Models\IpRule;
use App\Models\Setting;
use App\Rules\IpOrCidr;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\IpUtils;

class IpControlController extends Controller
{
    public function index(Request $request): Response
    {
        $currentIp = (string) ($request->ip() ?? '');
        $search = trim((string) $request->query('search', ''));
        $statusFilter = (string) $request->query('status', 'all');

        if (! in_array($statusFilter, ['all', 'allowed', 'blocked'], true)) {
            $statusFilter = 'all';
        }

        $rulesQuery = IpRule::query()
            ->with('creator:id,name,username')
            ->latest('id');

        if ($search !== '') {
            $rulesQuery->where(function ($query) use ($search) {
                $query->where('ip_address', 'like', "%{$search}%")
                    ->orWhere('label', 'like', "%{$search}%")
                    ->orWhere('reason', 'like', "%{$search}%")
                    ->orWhere('tailscale_device_id', 'like', "%{$search}%");
            });
        }

        if ($statusFilter !== 'all') {
            $rulesQuery->where('status', $statusFilter);
        }

        $now = now();
        $activeRules = IpRule::query()
            ->where(function ($query) use ($now) {
                $query->whereNull('expires_at')
                    ->orWhere('expires_at', '>', $now);
            })
            ->get(['id', 'ip_address', 'status', 'expires_at']);

        $currentIpAllowed = $activeRules
            ->where('status', 'allowed')
            ->contains(fn (IpRule $rule) => $this->matchesRule($currentIp, $rule->ip_address));

        $rules = $rulesQuery->get()->map(function (IpRule $rule) use ($currentIp, $now) {
            return [
                'id' => $rule->id,
                'ip_address' => $rule->ip_address,
                'label' => $rule->label,
                'tailscale_device_id' => $rule->tailscale_device_id,
                'status' => $rule->status,
                'reason' => $rule->reason,
                'expires_at' => $rule->expires_at?->format('M j, Y g:i A'),
                'expires_at_input' => $rule->expires_at?->format('Y-m-d\TH:i'),
                'is_expired' => $rule->expires_at !== null && $rule->expires_at->lte($now),
                'matches_current_ip' => $this->matchesRule($currentIp, $rule->ip_address),
                'created_by' => $rule->creator?->name ?? 'System',
                'created_at' => $rule->created_at?->format('M j, Y g:i A'),
            ];
        });

        $logs = IpAccessLog::query()
            ->with('user:id,name,username')
            ->latest('id')
            ->limit(50)
            ->get()
            ->map(fn (IpAccessLog $log) => [
                'id' => $log->id,
                'ip_address' => $log->ip_address,
                'action' => $log->action,
                'method' => $log->method,
                'path' => '/'.ltrim($log->path, '/'),
                'user_agent' => $log->user_agent,
                'user_name' => $log->user?->name,
                'created_at' => $log->created_at?->format('M j, Y g:i:s A'),
            ]);

        return Inertia::render('Admin/IpControl', [
            'mode' => Setting::getValue('ip_mode', 'blocklist'),
            'currentIp' => $currentIp,
            'currentIpAllowed' => $currentIpAllowed,
            'appTimezone' => config('app.timezone', 'UTC'),
            'filters' => [
                'search' => $search,
                'status' => $statusFilter,
            ],
            'stats' => [
                'allowed' => IpRule::where('status', 'allowed')->count(),
                'blocked' => IpRule::where('status', 'blocked')->count(),
                'expired' => IpRule::whereNotNull('expires_at')->where('expires_at', '<=', $now)->count(),
                'logs' => IpAccessLog::count(),
            ],
            'rules' => $rules,
            'logs' => $logs,
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $request->merge([
            'ip_address' => trim((string) $request->input('ip_address', '')),
            'label' => trim((string) $request->input('label', '')),
            'reason' => trim((string) $request->input('reason', '')) ?: null,
            'tailscale_device_id' => trim((string) $request->input('tailscale_device_id', '')) ?: null,
            'expires_at' => $request->input('expires_at') ?: null,
        ]);

        $validated = $request->validate([
            'ip_address' => ['required', 'string', 'max:64', new IpOrCidr(), Rule::unique('ip_rules', 'ip_address')],
            'label' => ['required', 'string', 'max:120'],
            'status' => ['required', Rule::in(['allowed', 'blocked'])],
            'reason' => ['nullable', 'string', 'max:255'],
            'tailscale_device_id' => ['nullable', 'string', 'max:120'],
            'expires_at' => ['nullable', 'date', 'after:now'],
        ]);

        $currentIp = (string) ($request->ip() ?? '');

        if ($validated['status'] === 'blocked' && $this->matchesRule($currentIp, $validated['ip_address'])) {
            return back()->with('error', "Lockout protection: you cannot block a rule that matches your current IP ({$currentIp}).");
        }

        $rule = IpRule::create([
            ...$validated,
            'created_by' => $request->user()?->id,
        ]);

        $revoked = 0;
        if ($rule->status === 'blocked') {
            $revoked = $this->revokeSessionsForIp($rule->ip_address, $request->session()->getId());
        }

        $message = $rule->status === 'blocked'
            ? "Blocked {$rule->ip_address}" . ($revoked > 0 ? " and ended {$revoked} active session(s)." : '.')
            : "Added {$rule->ip_address} to allowed rules.";

        return back()->with('success', $message);
    }

    public function update(Request $request, IpRule $ipRule): RedirectResponse
    {
        $request->merge([
            'label' => $request->has('label') ? trim((string) $request->input('label', '')) : $ipRule->label,
            'reason' => $request->has('reason') ? (trim((string) $request->input('reason', '')) ?: null) : $ipRule->reason,
            'tailscale_device_id' => $request->has('tailscale_device_id')
                ? (trim((string) $request->input('tailscale_device_id', '')) ?: null)
                : $ipRule->tailscale_device_id,
            'expires_at' => $request->has('expires_at')
                ? ($request->input('expires_at') ?: null)
                : $ipRule->expires_at?->format('Y-m-d H:i:s'),
        ]);

        $validated = $request->validate([
            'label' => ['required', 'string', 'max:120'],
            'status' => ['required', Rule::in(['allowed', 'blocked'])],
            'reason' => ['nullable', 'string', 'max:255'],
            'tailscale_device_id' => ['nullable', 'string', 'max:120'],
            'expires_at' => ['nullable', 'date'],
        ]);

        $currentIp = (string) ($request->ip() ?? '');
        $mode = Setting::getValue('ip_mode', 'blocklist');
        $expiresAt = $validated['expires_at'] ? now()->parse($validated['expires_at']) : null;
        $isActive = $expiresAt === null || $expiresAt->isFuture();

        if ($validated['status'] === 'blocked' && $isActive && $this->matchesRule($currentIp, $ipRule->ip_address)) {
            return back()->with('error', "Lockout protection: you cannot block your current IP ({$currentIp}).");
        }

        if ($mode === 'allowlist' && $this->matchesRule($currentIp, $ipRule->ip_address)) {
            $stillAllowedByThis = $validated['status'] === 'allowed' && $isActive;
            if (! $stillAllowedByThis && ! $this->hasOtherActiveAllowRule($currentIp, $ipRule->id)) {
                return back()->with('error', "Lockout protection: in allowlist mode, your current IP ({$currentIp}) needs at least one active allowed rule.");
            }
        }

        $wasBlocked = $ipRule->status === 'blocked';
        $ipRule->update([
            'label' => $validated['label'],
            'status' => $validated['status'],
            'reason' => $validated['reason'],
            'tailscale_device_id' => $validated['tailscale_device_id'],
            'expires_at' => $expiresAt,
        ]);

        $revoked = 0;
        if ($ipRule->status === 'blocked' && ! $wasBlocked && $isActive) {
            $revoked = $this->revokeSessionsForIp($ipRule->ip_address, $request->session()->getId());
        }

        $message = "Updated rule for {$ipRule->ip_address}" . ($revoked > 0 ? " and ended {$revoked} active session(s)." : '.');

        return back()->with('success', $message);
    }

    public function destroy(Request $request, IpRule $ipRule): RedirectResponse
    {
        $currentIp = (string) ($request->ip() ?? '');
        $mode = Setting::getValue('ip_mode', 'blocklist');

        if (
            $mode === 'allowlist'
            && $ipRule->status === 'allowed'
            && $this->matchesRule($currentIp, $ipRule->ip_address)
            && ! $this->hasOtherActiveAllowRule($currentIp, $ipRule->id)
        ) {
            return back()->with('error', "Lockout protection: deleting {$ipRule->ip_address} would lock out your current device in allowlist mode.");
        }

        $deletedIp = $ipRule->ip_address;
        $ipRule->delete();

        return back()->with('success', "Deleted IP rule for {$deletedIp}.");
    }

    public function updateMode(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'mode' => ['required', Rule::in(['allowlist', 'blocklist'])],
        ]);

        $currentIp = (string) ($request->ip() ?? '');

        if ($validated['mode'] === 'allowlist' && ! $this->hasOtherActiveAllowRule($currentIp, null)) {
            return back()->with('error', "Lockout protection: add your current IP ({$currentIp}) as an active Allowed rule before switching to Allowlist mode.");
        }

        Setting::setValue('ip_mode', $validated['mode']);

        return back()->with('success', 'IP Controller switched to '.strtoupper($validated['mode']).' mode.');
    }

    public function allowCurrent(Request $request): RedirectResponse
    {
        $currentIp = (string) ($request->ip() ?? '');

        if (! IpOrCidr::isValid($currentIp)) {
            return back()->with('error', 'Could not detect a valid client IP address.');
        }

        IpRule::updateOrCreate(
            ['ip_address' => $currentIp],
            [
                'label' => ($request->user()?->name ?? 'Super Admin').' (Current Device)',
                'status' => 'allowed',
                'reason' => 'Added via Allow My Current IP button',
                'expires_at' => null,
                'created_by' => $request->user()?->id,
            ]
        );

        return back()->with('success', "Your current IP ({$currentIp}) is now in the active Allowed list.");
    }

    public function clearLogs(): RedirectResponse
    {
        $count = IpAccessLog::query()->delete();

        return back()->with('success', "Cleared {$count} denied access log record(s).");
    }

    private function matchesRule(string $ip, string $rule): bool
    {
        if ($ip === '' || $rule === '') {
            return false;
        }

        return IpUtils::checkIp($ip, $rule);
    }

    private function hasOtherActiveAllowRule(string $currentIp, ?int $excludeId): bool
    {
        $now = now();

        return IpRule::query()
            ->where('status', 'allowed')
            ->when($excludeId !== null, fn ($query) => $query->where('id', '!=', $excludeId))
            ->where(function ($query) use ($now) {
                $query->whereNull('expires_at')
                    ->orWhere('expires_at', '>', $now);
            })
            ->pluck('ip_address')
            ->contains(fn (string $ruleIp) => $this->matchesRule($currentIp, $ruleIp));
    }

    private function revokeSessionsForIp(string $ruleIp, string $currentSessionId): int
    {
        $table = config('session.table', 'sessions');

        if (config('session.driver') !== 'database' || ! Schema::hasTable($table)) {
            return 0;
        }

        $deleted = 0;

        DB::table($table)
            ->where('id', '!=', $currentSessionId)
            ->whereNotNull('ip_address')
            ->orderBy('id')
            ->select(['id', 'ip_address'])
            ->chunk(200, function ($sessions) use ($ruleIp, $table, &$deleted) {
                $ids = [];

                foreach ($sessions as $session) {
                    if ($this->matchesRule((string) $session->ip_address, $ruleIp)) {
                        $ids[] = $session->id;
                    }
                }

                if ($ids !== []) {
                    $deleted += DB::table($table)->whereIn('id', $ids)->delete();
                }
            });

        return $deleted;
    }
}
