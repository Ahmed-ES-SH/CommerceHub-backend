<?php

namespace App\Support\Casts;

use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Database\Eloquent\Model;

/**
 * A jsonb column that must hold a JSON object (schema v5 `jsonb_typeof(...) = 'object'`). The
 * plain `array` cast stores an empty PHP array as `[]`, which those CHECKs reject; this cast
 * always writes an object, `{}` when empty.
 *
 * @implements CastsAttributes<array<string, mixed>, array<string, mixed>>
 */
class JsonObject implements CastsAttributes
{
    /**
     * @param  array<string, mixed>  $attributes
     * @return array<string, mixed>|null
     */
    public function get(Model $model, string $key, mixed $value, array $attributes): ?array
    {
        return $value === null ? null : json_decode($value, true, flags: JSON_THROW_ON_ERROR);
    }

    /**
     * @param  array<string, mixed>|null  $value
     * @param  array<string, mixed>  $attributes
     */
    public function set(Model $model, string $key, mixed $value, array $attributes): ?string
    {
        return $value === null ? null : json_encode((object) $value, JSON_THROW_ON_ERROR);
    }
}
