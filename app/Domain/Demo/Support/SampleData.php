<?php

namespace App\Domain\Demo\Support;

/**
 * The demo's sample data: plain arrays and photos under database/seeders/data/demo.
 */
final class SampleData
{
    /**
     * @return array<mixed>
     */
    public static function load(string $name): array
    {
        return require self::path("{$name}.php");
    }

    public static function path(string $file): string
    {
        return database_path("seeders/data/demo/{$file}");
    }
}
