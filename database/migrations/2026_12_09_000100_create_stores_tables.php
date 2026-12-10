<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Schema v6 `stores` and `store_status_history`, ported from the schema source (research R2).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE TABLE stores (
                id bigserial NOT NULL PRIMARY KEY,
                owner_id bigint NOT NULL UNIQUE,
                name varchar(120) NOT NULL,
                slug varchar(80) NOT NULL UNIQUE CHECK (slug ~ '^[a-z0-9]+(-[a-z0-9]+)*$'),
                description text,
                logo_object_key varchar(255) CHECK (logo_object_key ~ '^stores/[0-9]+/[0-9a-f-]{36}$'),
                theme jsonb NOT NULL DEFAULT '{}'::jsonb CHECK (jsonb_typeof(theme) = 'object' AND (NOT theme ? 'primary_color' OR theme->>'primary_color' ~ '^#[0-9A-Fa-f]{6}$')),
                status varchar(20) NOT NULL DEFAULT 'pending' CHECK (status IN ('pending', 'active', 'suspended', 'rejected')),
                rejection_reason text,
                submitted_at timestamptz NOT NULL DEFAULT now(),
                reviewed_at timestamptz,
                reviewed_by bigint,
                is_demo boolean NOT NULL DEFAULT false,
                is_sandbox boolean NOT NULL DEFAULT false,
                created_at timestamptz,
                updated_at timestamptz
            );

            CREATE TABLE store_status_history (
                id bigserial NOT NULL PRIMARY KEY,
                store_id bigint NOT NULL,
                from_status varchar(20) CHECK (from_status IN ('pending', 'active', 'suspended', 'rejected')),
                to_status varchar(20) NOT NULL CHECK (to_status IN ('pending', 'active', 'suspended', 'rejected')),
                actor_type varchar(20) NOT NULL CHECK (actor_type IN ('vendor', 'admin', 'system')),
                actor_id bigint,
                reason text,
                created_at timestamptz NOT NULL DEFAULT now()
            );

            ALTER TABLE stores ADD CONSTRAINT stores_rejection_reason_check CHECK (status <> 'rejected' OR rejection_reason IS NOT NULL);
            ALTER TABLE stores ADD CONSTRAINT stores_reviewed_check CHECK (status = 'pending' OR reviewed_at IS NOT NULL);
            ALTER TABLE store_status_history ADD CONSTRAINT store_status_history_transition_check CHECK ((from_status IS NULL AND to_status = 'pending') OR (from_status = 'pending' AND to_status IN ('active', 'rejected')) OR (from_status = 'rejected' AND to_status = 'pending') OR (from_status = 'active' AND to_status = 'suspended') OR (from_status = 'suspended' AND to_status = 'active'));

            ALTER TABLE stores ADD CONSTRAINT stores_owner_id_foreign FOREIGN KEY (owner_id) REFERENCES users(id) ON DELETE RESTRICT;
            ALTER TABLE stores ADD CONSTRAINT stores_reviewed_by_foreign FOREIGN KEY (reviewed_by) REFERENCES users(id) ON DELETE SET NULL;
            ALTER TABLE store_status_history ADD CONSTRAINT store_status_history_store_id_foreign FOREIGN KEY (store_id) REFERENCES stores(id) ON DELETE CASCADE;
            ALTER TABLE store_status_history ADD CONSTRAINT store_status_history_actor_id_foreign FOREIGN KEY (actor_id) REFERENCES users(id) ON DELETE SET NULL;

            CREATE INDEX stores_review_queue_index ON stores (status, submitted_at);
            CREATE INDEX stores_sellable_index ON stores (name) WHERE status = 'active';
            CREATE INDEX store_status_history_store_created_index ON store_status_history (store_id, created_at);
            SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('store_status_history');
        Schema::dropIfExists('stores');
    }
};
