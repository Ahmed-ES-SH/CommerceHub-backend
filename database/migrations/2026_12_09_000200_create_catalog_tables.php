<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Schema v5 catalog: `categories`, `store_pages`, `products`, `product_variants`,
 * `product_images`, ported verbatim (research R2). Needs `pg_trgm` for the product name index.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE EXTENSION IF NOT EXISTS pg_trgm;

            CREATE TABLE categories (
                id bigserial NOT NULL PRIMARY KEY,
                parent_id bigint,
                name varchar(100) NOT NULL,
                slug varchar(120) NOT NULL UNIQUE CHECK (slug ~ '^[a-z0-9]+(-[a-z0-9]+)*$'),
                level smallint GENERATED ALWAYS AS (CASE WHEN parent_id IS NULL THEN 1 ELSE 2 END) STORED NOT NULL,
                parent_level smallint GENERATED ALWAYS AS (CASE WHEN parent_id IS NULL THEN NULL ELSE 1 END) STORED,
                sort_order integer NOT NULL DEFAULT 0,
                is_active boolean NOT NULL DEFAULT true,
                created_at timestamptz,
                updated_at timestamptz
            );

            CREATE TABLE store_pages (
                id bigserial NOT NULL PRIMARY KEY,
                store_id bigint NOT NULL UNIQUE,
                draft_sections jsonb NOT NULL DEFAULT '[]'::jsonb CHECK (jsonb_typeof(draft_sections) = 'array'),
                published_sections jsonb NOT NULL DEFAULT '[]'::jsonb CHECK (jsonb_typeof(published_sections) = 'array'),
                schema_version smallint NOT NULL DEFAULT 1 CHECK (schema_version >= 1),
                published_at timestamptz,
                created_at timestamptz,
                updated_at timestamptz
            );

            CREATE TABLE products (
                id bigserial NOT NULL PRIMARY KEY,
                store_id bigint NOT NULL,
                category_id bigint NOT NULL,
                name varchar(200) NOT NULL,
                slug varchar(220) NOT NULL CHECK (slug ~ '^[a-z0-9]+(-[a-z0-9]+)*$'),
                description text,
                status varchar(20) NOT NULL DEFAULT 'draft' CHECK (status IN ('draft', 'active', 'archived')),
                featured_status varchar(20) NOT NULL DEFAULT 'none' CHECK (featured_status IN ('none', 'nominated', 'approved', 'rejected')),
                featured_nominated_at timestamptz,
                featured_at timestamptz,
                featured_reviewed_by bigint,
                archived_at timestamptz,
                created_at timestamptz,
                updated_at timestamptz
            );

            CREATE TABLE product_images (
                id bigserial NOT NULL PRIMARY KEY,
                store_id bigint NOT NULL,
                product_id bigint NOT NULL,
                variant_id bigint,
                object_key varchar(255) NOT NULL UNIQUE,
                alt_text varchar(255),
                width integer NOT NULL CHECK (width > 0),
                height integer NOT NULL CHECK (height > 0),
                sort_order smallint NOT NULL DEFAULT 0,
                created_at timestamptz,
                updated_at timestamptz
            );

            CREATE TABLE product_variants (
                id bigserial NOT NULL PRIMARY KEY,
                store_id bigint NOT NULL,
                product_id bigint NOT NULL,
                sku varchar(64) NOT NULL,
                attributes jsonb NOT NULL DEFAULT '{}'::jsonb CHECK (jsonb_typeof(attributes) = 'object'),
                options_signature varchar(255) NOT NULL DEFAULT '',
                price_cents bigint NOT NULL CHECK (price_cents >= 0),
                compare_at_price_cents bigint,
                on_hand integer NOT NULL DEFAULT 0 CHECK (on_hand >= 0),
                reserved integer NOT NULL DEFAULT 0,
                status varchar(20) NOT NULL DEFAULT 'active' CHECK (status IN ('active', 'archived')),
                position smallint NOT NULL DEFAULT 0,
                created_at timestamptz,
                updated_at timestamptz
            );

            ALTER TABLE categories ADD CONSTRAINT categories_id_level_unique UNIQUE (id, level);
            ALTER TABLE categories ADD CONSTRAINT categories_parent_name_unique UNIQUE NULLS NOT DISTINCT (parent_id, name);
            ALTER TABLE categories ADD CONSTRAINT categories_not_self_parent_check CHECK (parent_id IS NULL OR parent_id <> id);
            ALTER TABLE products ADD CONSTRAINT products_store_id_id_unique UNIQUE (store_id, id);
            ALTER TABLE products ADD CONSTRAINT products_store_id_slug_unique UNIQUE (store_id, slug);
            ALTER TABLE products ADD CONSTRAINT products_featured_at_check CHECK (featured_status <> 'approved' OR featured_at IS NOT NULL);
            ALTER TABLE products ADD CONSTRAINT products_archived_at_check CHECK ((status = 'archived') = (archived_at IS NOT NULL));
            ALTER TABLE product_images ADD CONSTRAINT product_images_object_key_check CHECK (object_key ~ '^products/[0-9]+/[0-9a-f-]{36}$' AND split_part(object_key, '/', 2) = store_id::text);
            ALTER TABLE product_variants ADD CONSTRAINT product_variants_store_id_id_unique UNIQUE (store_id, id);
            ALTER TABLE product_variants ADD CONSTRAINT product_variants_product_id_id_unique UNIQUE (product_id, id);
            ALTER TABLE product_variants ADD CONSTRAINT product_variants_product_signature_unique UNIQUE (product_id, options_signature);
            ALTER TABLE product_variants ADD CONSTRAINT product_variants_store_sku_unique UNIQUE (store_id, sku);
            ALTER TABLE product_variants ADD CONSTRAINT product_variants_reserved_check CHECK (reserved >= 0 AND reserved <= on_hand);
            ALTER TABLE product_variants ADD CONSTRAINT product_variants_compare_at_check CHECK (compare_at_price_cents IS NULL OR compare_at_price_cents > price_cents);
            ALTER TABLE product_variants ADD CONSTRAINT product_variants_simple_signature_check CHECK ((options_signature = '') = (attributes = '{}'::jsonb));

            ALTER TABLE store_pages ADD CONSTRAINT store_pages_store_id_foreign FOREIGN KEY (store_id) REFERENCES stores(id) ON DELETE CASCADE;
            ALTER TABLE categories ADD CONSTRAINT categories_parent_level_foreign FOREIGN KEY (parent_id, parent_level) REFERENCES categories (id, level) ON DELETE RESTRICT;
            ALTER TABLE products ADD CONSTRAINT products_store_id_foreign FOREIGN KEY (store_id) REFERENCES stores(id) ON DELETE CASCADE;
            ALTER TABLE products ADD CONSTRAINT products_category_id_foreign FOREIGN KEY (category_id) REFERENCES categories(id) ON DELETE RESTRICT;
            ALTER TABLE products ADD CONSTRAINT products_featured_reviewed_by_foreign FOREIGN KEY (featured_reviewed_by) REFERENCES users(id) ON DELETE SET NULL;
            ALTER TABLE product_images ADD CONSTRAINT product_images_product_foreign FOREIGN KEY (store_id, product_id) REFERENCES products (store_id, id) ON DELETE CASCADE;
            ALTER TABLE product_images ADD CONSTRAINT product_images_variant_foreign FOREIGN KEY (product_id, variant_id) REFERENCES product_variants (product_id, id) ON DELETE SET NULL (variant_id);
            ALTER TABLE product_variants ADD CONSTRAINT product_variants_product_foreign FOREIGN KEY (store_id, product_id) REFERENCES products (store_id, id) ON DELETE CASCADE;

            CREATE INDEX categories_parent_sort_index ON categories (parent_id, sort_order);
            CREATE INDEX products_name_trgm_index ON products USING gin (name gin_trgm_ops);
            CREATE INDEX products_featured_index ON products (featured_at DESC) WHERE featured_status = 'approved';
            CREATE INDEX products_featured_queue_index ON products (featured_nominated_at) WHERE featured_status = 'nominated';
            CREATE INDEX products_store_status_index ON products (store_id, status);
            CREATE INDEX products_category_index ON products (category_id);
            CREATE INDEX product_images_product_sort_index ON product_images (product_id, sort_order);
            CREATE INDEX product_variants_product_position_index ON product_variants (product_id, position);
            SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('product_images');
        Schema::dropIfExists('product_variants');
        Schema::dropIfExists('products');
        Schema::dropIfExists('store_pages');
        Schema::dropIfExists('categories');
    }
};
