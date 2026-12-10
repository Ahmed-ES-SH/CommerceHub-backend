<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Schema v5 P2 tables `user_addresses` and `sandbox_sessions`, ported verbatim (research R2).
 * They get models only in this plan; no endpoint writes them yet.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE TABLE user_addresses (
                id bigserial NOT NULL PRIMARY KEY,
                user_id bigint NOT NULL,
                label varchar(50),
                recipient_name varchar(120) NOT NULL,
                phone varchar(30),
                line1 varchar(255) NOT NULL,
                line2 varchar(255),
                city varchar(120) NOT NULL,
                state varchar(120),
                postal_code varchar(20) NOT NULL,
                country char(2) NOT NULL CHECK (country ~ '^[A-Z]{2}$'),
                is_default boolean NOT NULL DEFAULT false,
                created_at timestamptz,
                updated_at timestamptz
            );

            CREATE TABLE sandbox_sessions (
                id uuid NOT NULL DEFAULT gen_random_uuid() PRIMARY KEY,
                user_id bigint NOT NULL UNIQUE,
                store_id bigint NOT NULL UNIQUE,
                template_store_id bigint NOT NULL,
                expires_at timestamptz NOT NULL,
                created_at timestamptz NOT NULL DEFAULT now()
            );

            ALTER TABLE sandbox_sessions ADD CONSTRAINT sandbox_sessions_template_check CHECK (store_id <> template_store_id);

            ALTER TABLE user_addresses ADD CONSTRAINT user_addresses_user_id_foreign FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE;
            ALTER TABLE sandbox_sessions ADD CONSTRAINT sandbox_sessions_user_id_foreign FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE;
            ALTER TABLE sandbox_sessions ADD CONSTRAINT sandbox_sessions_store_id_foreign FOREIGN KEY (store_id) REFERENCES stores(id) ON DELETE CASCADE;
            ALTER TABLE sandbox_sessions ADD CONSTRAINT sandbox_sessions_template_store_id_foreign FOREIGN KEY (template_store_id) REFERENCES stores(id) ON DELETE RESTRICT;

            CREATE UNIQUE INDEX user_addresses_one_default ON user_addresses (user_id) WHERE is_default;
            CREATE INDEX sandbox_sessions_expires_index ON sandbox_sessions (expires_at);
            SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('sandbox_sessions');
        Schema::dropIfExists('user_addresses');
    }
};
