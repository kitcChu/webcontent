<?php

namespace Kit\WebContent\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * A single owner-editable setting (see DiscoveryTopics for the first user).
 * Values are stored as JSON so arrays and scalars share one column.
 */
class Setting extends Model
{
    protected $table = 'webcontent_settings';

    protected $primaryKey = 'key';

    public $incrementing = false;

    protected $keyType = 'string';

    public $timestamps = true;

    protected $fillable = ['key', 'value'];

    protected $casts = ['value' => 'json'];

    public static function get(string $key, mixed $default = null): mixed
    {
        $setting = static::query()->find($key);

        return $setting?->value ?? $default;
    }

    public static function put(string $key, mixed $value): void
    {
        static::query()->updateOrCreate(['key' => $key], ['value' => $value]);
    }

    public static function forget(string $key): void
    {
        static::query()->whereKey($key)->delete();
    }

    public static function has(string $key): bool
    {
        return static::query()->whereKey($key)->exists();
    }
}
