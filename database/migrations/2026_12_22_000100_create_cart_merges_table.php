<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE TABLE cart_merges (
                id bigserial NOT NULL PRIMARY KEY,
                user_id bigint NOT NULL,
                merge_id uuid NOT NULL,
                created_at timestamptz NOT NULL DEFAULT now()
            );

            ALTER TABLE cart_merges ADD CONSTRAINT cart_merges_user_merge_unique UNIQUE (user_id, merge_id);
            ALTER TABLE cart_merges ADD CONSTRAINT cart_merges_user_id_foreign FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE;
            SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('cart_merges');
    }
};
