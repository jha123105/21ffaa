<?php

namespace App\Support;

use App\Models\Setting;

class UploadLimits
{
    public const SETTING_KEY = 'max_upload_size_mb';

    public const DEFAULT_MB = 100;

    public const CHAT_SETTING_KEY = 'chat_max_upload_size_mb';

    public const CHAT_DEFAULT_MB = 50;

    public const MIN_MB = 1;

    public const MAX_MB = 51200; // 50 GB

    public static function configuredMb(): int
    {
        return self::configuredMbFor(self::SETTING_KEY, self::DEFAULT_MB);
    }

    public static function configuredBytes(): int
    {
        return self::configuredMb() * 1024 * 1024;
    }

    public static function chatConfiguredMb(): int
    {
        return self::configuredMbFor(self::CHAT_SETTING_KEY, self::CHAT_DEFAULT_MB);
    }

    public static function chatConfiguredBytes(): int
    {
        return self::chatConfiguredMb() * 1024 * 1024;
    }

    public static function phpUploadMaxRaw(): string
    {
        return trim((string) ini_get('upload_max_filesize'));
    }

    public static function phpPostMaxRaw(): string
    {
        return trim((string) ini_get('post_max_size'));
    }

    public static function phpMemoryLimitRaw(): string
    {
        return trim((string) ini_get('memory_limit'));
    }

    public static function phpUploadMaxBytes(): int
    {
        return self::iniBytes(self::phpUploadMaxRaw());
    }

    public static function phpPostMaxBytes(): int
    {
        return self::iniBytes(self::phpPostMaxRaw());
    }

    /**
     * Returns the smallest positive PHP upload/post ceiling in bytes, or 0 if both are unlimited.
     */
    public static function phpCeilingBytes(): int
    {
        $candidates = array_filter([
            self::phpUploadMaxBytes(),
            self::phpPostMaxBytes(),
        ], fn (int $b) => $b > 0);

        return $candidates === [] ? 0 : min($candidates);
    }

    public static function effectiveMaxBytes(): int
    {
        return self::effectiveBytesFor(self::configuredBytes());
    }

    public static function effectiveMaxKb(): int
    {
        return max(1, (int) floor(self::effectiveMaxBytes() / 1024));
    }

    public static function effectiveMaxMb(): float
    {
        return round(self::effectiveMaxBytes() / (1024 * 1024), 1);
    }

    public static function isCappedByPhp(): bool
    {
        return self::isBytesCappedByPhp(self::configuredBytes());
    }

    public static function effectiveLabel(): string
    {
        return self::formatBytes(self::effectiveMaxBytes());
    }

    public static function chatEffectiveMaxBytes(): int
    {
        return self::effectiveBytesFor(self::chatConfiguredBytes());
    }

    public static function chatEffectiveMaxKb(): int
    {
        return max(1, (int) floor(self::chatEffectiveMaxBytes() / 1024));
    }

    public static function chatEffectiveMaxMb(): float
    {
        return round(self::chatEffectiveMaxBytes() / (1024 * 1024), 1);
    }

    public static function chatIsCappedByPhp(): bool
    {
        return self::isBytesCappedByPhp(self::chatConfiguredBytes());
    }

    public static function chatEffectiveLabel(): string
    {
        return self::formatBytes(self::chatEffectiveMaxBytes());
    }

    public static function formatBytes(int $bytes): string
    {
        if ($bytes <= 0) {
            return 'Unlimited';
        }

        if ($bytes >= 1024 * 1024 * 1024) {
            $gb = $bytes / (1024 * 1024 * 1024);

            return (abs($gb - round($gb)) < 0.05 ? number_format($gb, 0) : number_format($gb, 1)).' GB';
        }

        if ($bytes >= 1024 * 1024) {
            $mb = $bytes / (1024 * 1024);

            return (abs($mb - round($mb)) < 0.05 ? number_format($mb, 0) : number_format($mb, 1)).' MB';
        }

        return max(1, (int) round($bytes / 1024)).' KB';
    }

    public static function iniBytes(string $val): int
    {
        $trimmed = trim($val);
        if ($trimmed === '' || $trimmed === '-1') {
            return 0;
        }

        $unit = strtolower($trimmed[strlen($trimmed) - 1]);
        $num = (float) $trimmed;
        if ($num <= 0) {
            return 0;
        }

        $bytes = match ($unit) {
            'g' => $num * 1024 * 1024 * 1024,
            'm' => $num * 1024 * 1024,
            'k' => $num * 1024,
            default => $num,
        };

        return $bytes >= PHP_INT_MAX ? PHP_INT_MAX : (int) $bytes;
    }

    private static function configuredMbFor(string $key, int $defaultMb): int
    {
        $raw = (int) (Setting::getValue($key, (string) $defaultMb) ?? $defaultMb);

        return max(self::MIN_MB, min(self::MAX_MB, $raw > 0 ? $raw : $defaultMb));
    }

    private static function effectiveBytesFor(int $configuredBytes): int
    {
        $ceiling = self::phpCeilingBytes();

        return $ceiling > 0 ? min($configuredBytes, $ceiling) : $configuredBytes;
    }

    private static function isBytesCappedByPhp(int $configuredBytes): bool
    {
        $ceiling = self::phpCeilingBytes();

        return $ceiling > 0 && $ceiling < $configuredBytes;
    }
}
