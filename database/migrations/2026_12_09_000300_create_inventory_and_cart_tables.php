<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Schema v5 `inventory_movements` and `cart_items`, ported verbatim (research R2). The
 * `inventory_movements_order_foreign` key is added with `orders` in the next migration.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE TABLE inventory_movements (
                id bigserial NOT NULL PRIMARY KEY,
                store_id bigint NOT NULL,
                variant_id bigint NOT NULL,
                order_id bigint,
                type varchar(20) NOT NULL CHECK (type IN ('adjustment', 'reserve', 'release', 'commit', 'restock')),
                on_hand_delta integer NOT NULL,
                reserved_delta integer NOT NULL,
                on_hand_after integer NOT NULL CHECK (on_hand_after >= 0),
                reserved_after integer NOT NULL CHECK (reserved_after >= 0),
                actor_type varchar(20) NOT NULL CHECK (actor_type IN ('customer', 'vendor', 'admin', 'system', 'stripe')),
                actor_id bigint,
                note varchar(255),
                created_at timestamptz NOT NULL DEFAULT now()
            );

            CREATE TABLE cart_items (
                id bigserial NOT NULL PRIMARY KEY,
                user_id bigint NOT NULL,
                store_id bigint NOT NULL,
                variant_id bigint NOT NULL,
                quantity smallint NOT NULL CHECK (quantity BETWEEN 1 AND 10),
                created_at timestamptz,
                updated_at timestamptz
            );

            ALTER TABLE inventory_movements ADD CONSTRAINT inventory_movements_delta_check CHECK ((type = 'reserve' AND on_hand_delta = 0 AND reserved_delta > 0) OR (type = 'release' AND on_hand_delta = 0 AND reserved_delta < 0) OR (type = 'commit' AND on_hand_delta < 0 AND reserved_delta = on_hand_delta) OR (type = 'restock' AND on_hand_delta > 0 AND reserved_delta = 0) OR (type = 'adjustment' AND on_hand_delta <> 0 AND reserved_delta = 0));
            ALTER TABLE inventory_movements ADD CONSTRAINT inventory_movements_order_check CHECK ((type = 'adjustment') = (order_id IS NULL));
            ALTER TABLE inventory_movements ADD CONSTRAINT inventory_movements_after_check CHECK (reserved_after <= on_hand_after);
            ALTER TABLE cart_items ADD CONSTRAINT cart_items_user_variant_unique UNIQUE (user_id, variant_id);

            ALTER TABLE inventory_movements ADD CONSTRAINT inventory_movements_actor_id_foreign FOREIGN KEY (actor_id) REFERENCES users(id) ON DELETE SET NULL;
            ALTER TABLE inventory_movements ADD CONSTRAINT inventory_movements_variant_foreign FOREIGN KEY (store_id, variant_id) REFERENCES product_variants (store_id, id) ON DELETE CASCADE;
            ALTER TABLE cart_items ADD CONSTRAINT cart_items_user_id_foreign FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE;
            ALTER TABLE cart_items ADD CONSTRAINT cart_items_variant_foreign FOREIGN KEY (store_id, variant_id) REFERENCES product_variants (store_id, id) ON DELETE CASCADE;

            CREATE UNIQUE INDEX inventory_movements_exactly_once ON inventory_movements (order_id, variant_id, type) WHERE order_id IS NOT NULL;
            CREATE INDEX inventory_movements_variant_created_index ON inventory_movements (variant_id, created_at DESC);
            CREATE INDEX inventory_movements_store_created_index ON inventory_movements (store_id, created_at DESC);
            CREATE INDEX cart_items_user_store_index ON cart_items (user_id, store_id);
            SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('cart_items');
        Schema::dropIfExists('inventory_movements');
    }
};
