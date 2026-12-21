<?php

namespace App\Http\Middleware;

use App\Models\IpAccessLog;
use App\Models\IpRule;
use App\Models\Setting;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\IpUtils;
use Symfony\Component\HttpFoundation\Response;

class EnforceTailscaleIp
{
    public function handle(Request $request, Closure $next): Response
    {
        $ip = $request->ip() ?? '';
        $now = now()->timestamp;

        $rules = array_filter(
            IpRule::cachedActive(),
            fn (array $rule) => $rule['expires_at'] === null || $rule['expires_at'] > $now
        );

        // 1. Explicit block rules always win (even inside an allowed CIDR)
        foreach ($rules as $rule) {
            if ($rule['status'] === 'blocked' && IpUtils::checkIp($ip, $rule['ip_address'])) {
                $this->logDenied($request, $ip, 'blocked');
                abort(403, 'Access blocked for this Tailscale IP address.');
            }
        }

        // 2. If in allowlist mode, IP must match an active allowed rule
        $mode = Setting::getValue('ip_mode', 'blocklist');
        if ($mode === 'allowlist') {
            $isAllowed = false;

            foreach ($rules as $rule) {
                if ($rule['status'] === 'allowed' && IpUtils::checkIp($ip, $rule['ip_address'])) {
                    $isAllowed = true;
                    break;
                }
            }

            if (! $isAllowed) {
                $this->logDenied($request, $ip, 'not_allowlisted');
                abort(403, 'This device IP is not permitted to access Cavern of Gianne.');
            }
        }

        return $next($request);
    }

    private function logDenied(Request $request, string $ip, string $action): void
    {
        IpAccessLog::create([
            'ip_address' => $ip,
            'action' => $action,
            'method' => Str::limit($request->method(), 10, ''),
            'path' => Str::limit($request->path(), 255, ''),
            'user_agent' => Str::limit((string) $request->userAgent(), 500, ''),
            'user_id' => $request->user()?->id,
            'created_at' => now(),
        ]);
    }
}
