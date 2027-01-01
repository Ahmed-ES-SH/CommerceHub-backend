<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Schema v6 `normalize_search_text()`, and `products_name_trgm_index` built on it (research R16), so
 * Arabic spellings that differ only in diacritics, tatweel or interchangeable letters find each other.
 *
 * The function uses CREATE OR REPLACE because `migrate:fresh` drops tables but not functions.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION normalize_search_text(text) RETURNS text
            LANGUAGE sql IMMUTABLE STRICT PARALLEL SAFE AS $$
                SELECT translate(
                    regexp_replace($1, '[\u064B-\u0652\u0670\u0640]', '', 'g'),
                    'أإآٱةى',
                    'ااااهي'
                )
            $$;

            DROP INDEX products_name_trgm_index;
            CREATE INDEX products_name_trgm_index ON products USING gin (normalize_search_text(name) gin_trgm_ops);
            SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            DROP INDEX products_name_trgm_index;
            CREATE INDEX products_name_trgm_index ON products USING gin (name gin_trgm_ops);

            DROP FUNCTION normalize_search_text(text);
            SQL);
    }
};
