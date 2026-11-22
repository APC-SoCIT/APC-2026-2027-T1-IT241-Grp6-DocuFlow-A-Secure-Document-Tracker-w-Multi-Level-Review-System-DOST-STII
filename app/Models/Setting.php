<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;

/**
 * A system setting, stored as JSON under a key, e.g. working_days = [1,2,3,4].
 */
#[Fillable(['key', 'value'])]
class Setting extends Model
{
    public const WORKING_DAYS = 'working_days';

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'value' => 'json',
        ];
    }

    protected static function booted(): void
    {
        static::saved(fn (Setting $setting) => Cache::forget(self::cacheKey($setting->key)));
        static::deleted(fn (Setting $setting) => Cache::forget(self::cacheKey($setting->key)));
    }

    /**
     * A setting's value (cached), or $default when it isn't set.
     */
    public static function get(string $key, mixed $default = null): mixed
    {
        return Cache::rememberForever(self::cacheKey($key), fn () => static::where('key', $key)->first()?->value) ?? $default;
    }

    public static function put(string $key, mixed $value): void
    {
        static::updateOrCreate(['key' => $key], ['value' => $value]);
    }

    private static function cacheKey(string $key): string
    {
        return "settings.{$key}";
    }
}
