<?php

namespace App\Console\Commands;

use App\Models\IpRule;
use App\Models\Setting;
use Illuminate\Console\Command;

class AllowTailscaleIpCommand extends Command
{
    protected $signature = 'ip:allow
        {ip : IPv4, IPv6, or CIDR address to allow}
        {--label=Rescue access : Friendly device label}
        {--mode= : Optionally switch ip_mode to allowlist or blocklist}';

    protected $description = 'Add or restore an allowed IP address in the Cavern of Gianne IP Controller';

    public function handle(): int
    {
        $ip = trim((string) $this->argument('ip'));

        if (! $this->isValidIpOrCidr($ip)) {
            $this->error("Invalid IP or CIDR address: {$ip}");
            return self::FAILURE;
        }

        IpRule::updateOrCreate(
            ['ip_address' => $ip],
            [
                'label' => (string) $this->option('label'),
                'status' => 'allowed',
                'expires_at' => null,
                'reason' => 'Added via artisan ip:allow',
            ]
        );

        $mode = $this->option('mode');
        if ($mode !== null) {
            if (! in_array($mode, ['allowlist', 'blocklist'], true)) {
                $this->error('Mode must be either "allowlist" or "blocklist".');
                return self::FAILURE;
            }
            Setting::setValue('ip_mode', $mode);
            $this->info("IP Controller mode set to: {$mode}");
        }

        $this->info("Allowed IP saved: {$ip}");

        return self::SUCCESS;
    }

    private function isValidIpOrCidr(string $value): bool
    {
        if (filter_var($value, FILTER_VALIDATE_IP) !== false) {
            return true;
        }

        if (! str_contains($value, '/')) {
            return false;
        }

        [$subnet, $prefix] = explode('/', $value, 2);

        if (! ctype_digit($prefix)) {
            return false;
        }

        $prefixInt = (int) $prefix;

        if (filter_var($subnet, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
            return $prefixInt >= 0 && $prefixInt <= 32;
        }

        if (filter_var($subnet, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false) {
            return $prefixInt >= 0 && $prefixInt <= 128;
        }

        return false;
    }
}
