<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            ALTER TABLE categories ADD COLUMN name_ar varchar(100);
            UPDATE categories SET name_ar = name;
            ALTER TABLE categories ALTER COLUMN name_ar SET NOT NULL;
            ALTER TABLE categories ADD CONSTRAINT categories_parent_name_ar_unique UNIQUE NULLS NOT DISTINCT (parent_id, name_ar);
            SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            ALTER TABLE categories DROP CONSTRAINT categories_parent_name_ar_unique;
            ALTER TABLE categories DROP COLUMN name_ar;
            SQL);
    }
};
