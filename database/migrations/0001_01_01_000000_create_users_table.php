<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Schema v5 `users` and `password_reset_tokens`. Tables are ported verbatim from
 * docs/CommerceHub-schema-v5.sql (research R2, constitution VI): the schema builder cannot express
 * timestamptz columns with the schema's precision, inline CHECKs or partial unique indexes. There is
 * no `sessions` table: the API authenticates with Sanctum tokens only (research R3).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE TABLE users (
                id bigserial NOT NULL PRIMARY KEY,
                name varchar(120) NOT NULL,
                email varchar(255) NOT NULL UNIQUE CHECK (email = lower(email)),
                email_verified_at timestamptz,
                password varchar(255) NOT NULL,
                is_platform_admin boolean NOT NULL DEFAULT false,
                is_demo boolean NOT NULL DEFAULT false,
                demo_role varchar(20) CHECK (demo_role IN ('customer', 'vendor', 'admin')),
                is_sandbox boolean NOT NULL DEFAULT false,
                created_at timestamptz,
                updated_at timestamptz
            );

            CREATE TABLE password_reset_tokens (
                email varchar(255) NOT NULL PRIMARY KEY,
                token varchar(255) NOT NULL,
                created_at timestamp(0)
            );

            ALTER TABLE users ADD CONSTRAINT users_demo_role_flag_check CHECK (is_demo OR demo_role IS NULL);

            CREATE UNIQUE INDEX users_demo_role_unique ON users (demo_role) WHERE demo_role IS NOT NULL;
            SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('password_reset_tokens');
        Schema::dropIfExists('users');
    }
};
