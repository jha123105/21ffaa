<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;

class Setting extends Model
{
    protected $fillable = ['key', 'value'];

    protected static function booted(): void
    {
        static::saved(fn (self $setting) => Cache::forget("gog.setting.{$setting->key}"));
        static::deleted(fn (self $setting) => Cache::forget("gog.setting.{$setting->key}"));
    }

    public static function getValue(string $key, ?string $default = null): ?string
    {
        return Cache::remember("gog.setting.{$key}", now()->addMinutes(5), function () use ($key, $default) {
            return static::query()->where('key', $key)->value('value') ?? $default;
        });
    }

    public static function setValue(string $key, ?string $value): self
    {
        return static::query()->updateOrCreate(
            ['key' => $key],
            ['value' => $value]
        );
    }
}
