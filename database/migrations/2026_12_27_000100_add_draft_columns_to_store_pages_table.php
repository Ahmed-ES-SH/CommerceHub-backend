<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            ALTER TABLE store_pages ADD COLUMN draft_version integer NOT NULL DEFAULT 1 CHECK (draft_version >= 1);
            ALTER TABLE store_pages ADD COLUMN draft_saved_at timestamptz;
            UPDATE store_pages SET draft_saved_at = updated_at;
            SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            ALTER TABLE store_pages DROP COLUMN draft_version;
            ALTER TABLE store_pages DROP COLUMN draft_saved_at;
            SQL);
    }
};
