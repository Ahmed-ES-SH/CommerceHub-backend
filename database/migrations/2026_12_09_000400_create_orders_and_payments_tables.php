<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Schema v6 `coupons`, `orders` (with `order_number_seq`), `order_items`, `payment_events` and
 * `order_status_history`, in foreign-key order, ported verbatim (research R2). Also adds
 * `inventory_movements_order_foreign`, which needs `orders`.
 *
 * One addition to the original schema: `order_number_seq` is OWNED BY `orders.number`, so dropping the
 * table drops the sequence too and `migrate:fresh` can run again (it drops tables, not sequences).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE SEQUENCE order_number_seq AS bigint START WITH 1 INCREMENT BY 1;

            CREATE TABLE coupons (
                id bigserial NOT NULL PRIMARY KEY,
                store_id bigint NOT NULL,
                code varchar(40) NOT NULL CHECK (code = upper(code) AND code ~ '^[A-Z0-9_-]{3,40}$'),
                type varchar(20) NOT NULL CHECK (type IN ('fixed', 'percentage')),
                amount_cents bigint,
                percent_bps integer,
                min_subtotal_cents bigint CHECK (min_subtotal_cents >= 0),
                starts_at timestamptz,
                expires_at timestamptz,
                usage_limit integer CHECK (usage_limit > 0),
                used_count integer NOT NULL DEFAULT 0 CHECK (used_count >= 0),
                is_active boolean NOT NULL DEFAULT true,
                created_at timestamptz,
                updated_at timestamptz
            );

            CREATE TABLE orders (
                id bigserial NOT NULL PRIMARY KEY,
                number varchar(20) NOT NULL DEFAULT 'CH-' || to_char(nextval('order_number_seq'), 'FM9999999999000000') UNIQUE,
                user_id bigint NOT NULL,
                store_id bigint NOT NULL,
                status varchar(20) NOT NULL DEFAULT 'pending_payment' CHECK (status IN ('pending_payment', 'confirmed', 'expired', 'cancelled')),
                payment_status varchar(20) NOT NULL DEFAULT 'unpaid' CHECK (payment_status IN ('unpaid', 'paid', 'failed', 'refund_pending', 'refunded', 'refund_failed')),
                fulfillment_status varchar(20) NOT NULL DEFAULT 'unfulfilled' CHECK (fulfillment_status IN ('unfulfilled', 'processing', 'shipped', 'delivered')),
                currency char(3) NOT NULL DEFAULT 'USD' CHECK (currency = 'USD'),
                subtotal_cents bigint NOT NULL CHECK (subtotal_cents >= 0),
                discount_cents bigint NOT NULL DEFAULT 0 CHECK (discount_cents >= 0),
                shipping_cents bigint NOT NULL CHECK (shipping_cents >= 0),
                tax_cents bigint NOT NULL CHECK (tax_cents >= 0),
                grand_total_cents bigint NOT NULL CHECK (grand_total_cents > 0),
                platform_fee_cents bigint NOT NULL CHECK (platform_fee_cents >= 0),
                tax_rate_bps integer NOT NULL CHECK (tax_rate_bps BETWEEN 0 AND 10000),
                platform_fee_bps integer NOT NULL CHECK (platform_fee_bps BETWEEN 0 AND 10000),
                coupon_id bigint,
                coupon_code varchar(40),
                shipping_address jsonb NOT NULL CHECK (jsonb_typeof(shipping_address) = 'object' AND shipping_address ?& array['recipient_name', 'line1', 'city', 'postal_code', 'country']),
                cart_hash char(64) CHECK (cart_hash ~ '^[0-9a-f]{64}$'),
                reserved_until timestamptz,
                stripe_checkout_session_id varchar(255) UNIQUE,
                checkout_url text,
                stripe_payment_intent_id varchar(255) UNIQUE,
                stripe_charge_id varchar(255),
                stripe_refund_id varchar(255) UNIQUE,
                refund_failure_reason text,
                paid_at timestamptz,
                expired_at timestamptz,
                cancelled_at timestamptz,
                refund_requested_at timestamptz,
                refunded_at timestamptz,
                shipped_at timestamptz,
                delivered_at timestamptz,
                created_at timestamptz,
                updated_at timestamptz
            );

            CREATE TABLE order_items (
                id bigserial NOT NULL PRIMARY KEY,
                order_id bigint NOT NULL,
                store_id bigint NOT NULL,
                variant_id bigint NOT NULL,
                product_name varchar(200) NOT NULL,
                variant_label varchar(255) NOT NULL DEFAULT '',
                sku varchar(64) NOT NULL,
                unit_price_cents bigint NOT NULL CHECK (unit_price_cents >= 0),
                quantity smallint NOT NULL CHECK (quantity BETWEEN 1 AND 10),
                line_total_cents bigint NOT NULL,
                created_at timestamptz NOT NULL DEFAULT now()
            );

            CREATE TABLE payment_events (
                id bigserial NOT NULL PRIMARY KEY,
                stripe_event_id varchar(255) NOT NULL UNIQUE,
                type varchar(100) NOT NULL,
                api_version varchar(40),
                livemode boolean NOT NULL DEFAULT false CHECK (livemode = false),
                object_type varchar(60),
                object_id varchar(255),
                order_id bigint,
                store_id bigint,
                payload jsonb NOT NULL,
                stripe_created_at timestamptz NOT NULL,
                received_at timestamptz NOT NULL DEFAULT now(),
                processed_at timestamptz,
                outcome varchar(20) CHECK (outcome IN ('processed', 'ignored', 'failed')),
                attempts smallint NOT NULL DEFAULT 0 CHECK (attempts >= 0),
                error text
            );

            CREATE TABLE order_status_history (
                id bigserial NOT NULL PRIMARY KEY,
                order_id bigint NOT NULL,
                axis varchar(20) NOT NULL CHECK (axis IN ('status', 'payment_status', 'fulfillment_status')),
                from_value varchar(30),
                to_value varchar(30) NOT NULL,
                actor_type varchar(20) NOT NULL CHECK (actor_type IN ('customer', 'vendor', 'admin', 'system', 'stripe')),
                actor_id bigint,
                reason varchar(40) CHECK (reason IN ('SESSION_EXPIRED', 'ASYNC_PAYMENT_FAILED', 'CUSTOMER_ABANDONED', 'STORE_SUSPENDED', 'CUSTOMER_CANCELLED', 'VENDOR_CANCELLED', 'ADMIN_CANCELLED', 'AMOUNT_MISMATCH', 'ORDER_NOT_PAYABLE')),
                payment_event_id bigint,
                metadata jsonb,
                created_at timestamptz NOT NULL DEFAULT now()
            );

            ALTER TABLE coupons ADD CONSTRAINT coupons_store_code_unique UNIQUE (store_id, code);
            ALTER TABLE coupons ADD CONSTRAINT coupons_store_id_id_unique UNIQUE (store_id, id);
            ALTER TABLE coupons ADD CONSTRAINT coupons_type_value_check CHECK ((type = 'fixed' AND amount_cents > 0 AND percent_bps IS NULL) OR (type = 'percentage' AND percent_bps BETWEEN 1 AND 10000 AND amount_cents IS NULL));
            ALTER TABLE coupons ADD CONSTRAINT coupons_window_check CHECK (starts_at IS NULL OR expires_at IS NULL OR expires_at > starts_at);
            ALTER TABLE coupons ADD CONSTRAINT coupons_usage_check CHECK (usage_limit IS NULL OR used_count <= usage_limit);
            ALTER TABLE orders ADD CONSTRAINT orders_store_id_id_unique UNIQUE (store_id, id);
            ALTER TABLE orders ADD CONSTRAINT orders_total_equation_check CHECK (grand_total_cents = subtotal_cents - discount_cents + shipping_cents + tax_cents);
            ALTER TABLE orders ADD CONSTRAINT orders_discount_check CHECK (discount_cents <= subtotal_cents);
            ALTER TABLE orders ADD CONSTRAINT orders_platform_fee_check CHECK (platform_fee_cents <= subtotal_cents - discount_cents);
            ALTER TABLE orders ADD CONSTRAINT orders_coupon_snapshot_check CHECK ((coupon_id IS NULL) = (coupon_code IS NULL));
            ALTER TABLE orders ADD CONSTRAINT orders_axes_consistency_check CHECK ((status = 'pending_payment' AND payment_status = 'unpaid') OR (status = 'expired' AND payment_status IN ('unpaid', 'failed', 'refund_pending', 'refunded', 'refund_failed')) OR (status = 'confirmed' AND payment_status = 'paid') OR (status = 'cancelled' AND payment_status IN ('refund_pending', 'refunded', 'refund_failed')));
            ALTER TABLE orders ADD CONSTRAINT orders_fulfillment_check CHECK (fulfillment_status = 'unfulfilled' OR status = 'confirmed');
            ALTER TABLE orders ADD CONSTRAINT orders_pending_reservation_check CHECK (status <> 'pending_payment' OR reserved_until IS NOT NULL);
            ALTER TABLE orders ADD CONSTRAINT orders_paid_at_check CHECK (payment_status NOT IN ('paid', 'refund_pending', 'refunded', 'refund_failed') OR paid_at IS NOT NULL);
            ALTER TABLE orders ADD CONSTRAINT orders_refunded_at_check CHECK (payment_status <> 'refunded' OR refunded_at IS NOT NULL);
            ALTER TABLE order_items ADD CONSTRAINT order_items_line_total_check CHECK (line_total_cents = unit_price_cents * quantity);
            ALTER TABLE order_items ADD CONSTRAINT order_items_order_variant_unique UNIQUE (order_id, variant_id);
            ALTER TABLE order_status_history ADD CONSTRAINT order_status_history_values_check CHECK ((axis = 'status' AND to_value IN ('pending_payment', 'confirmed', 'expired', 'cancelled') AND (from_value IS NULL OR from_value IN ('pending_payment', 'confirmed', 'expired', 'cancelled'))) OR (axis = 'payment_status' AND to_value IN ('unpaid', 'paid', 'failed', 'refund_pending', 'refunded', 'refund_failed') AND (from_value IS NULL OR from_value IN ('unpaid', 'paid', 'failed', 'refund_pending', 'refunded', 'refund_failed'))) OR (axis = 'fulfillment_status' AND to_value IN ('unfulfilled', 'processing', 'shipped', 'delivered') AND (from_value IS NULL OR from_value IN ('unfulfilled', 'processing', 'shipped', 'delivered'))));
            ALTER TABLE order_status_history ADD CONSTRAINT order_status_history_status_transition_check CHECK (axis <> 'status' OR (from_value IS NULL AND to_value = 'pending_payment') OR (from_value = 'pending_payment' AND to_value IN ('confirmed', 'expired', 'cancelled')) OR (from_value = 'confirmed' AND to_value = 'cancelled'));
            ALTER TABLE order_status_history ADD CONSTRAINT order_status_history_actor_check CHECK (actor_type NOT IN ('system', 'stripe') OR actor_id IS NULL);
            ALTER TABLE payment_events ADD CONSTRAINT payment_events_outcome_processed_check CHECK (outcome NOT IN ('processed', 'ignored') OR processed_at IS NOT NULL);

            ALTER TABLE inventory_movements ADD CONSTRAINT inventory_movements_order_foreign FOREIGN KEY (store_id, order_id) REFERENCES orders (store_id, id) ON DELETE CASCADE;
            ALTER TABLE coupons ADD CONSTRAINT coupons_store_id_foreign FOREIGN KEY (store_id) REFERENCES stores(id) ON DELETE CASCADE;
            ALTER TABLE orders ADD CONSTRAINT orders_user_id_foreign FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE RESTRICT;
            ALTER TABLE orders ADD CONSTRAINT orders_store_id_foreign FOREIGN KEY (store_id) REFERENCES stores(id) ON DELETE RESTRICT;
            ALTER TABLE orders ADD CONSTRAINT orders_coupon_foreign FOREIGN KEY (store_id, coupon_id) REFERENCES coupons (store_id, id) ON DELETE RESTRICT;
            ALTER TABLE order_items ADD CONSTRAINT order_items_order_foreign FOREIGN KEY (store_id, order_id) REFERENCES orders (store_id, id) ON DELETE CASCADE;
            ALTER TABLE order_items ADD CONSTRAINT order_items_variant_foreign FOREIGN KEY (store_id, variant_id) REFERENCES product_variants (store_id, id) ON DELETE RESTRICT;
            ALTER TABLE order_status_history ADD CONSTRAINT order_status_history_order_id_foreign FOREIGN KEY (order_id) REFERENCES orders(id) ON DELETE CASCADE;
            ALTER TABLE order_status_history ADD CONSTRAINT order_status_history_actor_id_foreign FOREIGN KEY (actor_id) REFERENCES users(id) ON DELETE SET NULL;
            ALTER TABLE order_status_history ADD CONSTRAINT order_status_history_payment_event_id_foreign FOREIGN KEY (payment_event_id) REFERENCES payment_events(id) ON DELETE SET NULL;
            ALTER TABLE payment_events ADD CONSTRAINT payment_events_order_id_foreign FOREIGN KEY (order_id) REFERENCES orders(id) ON DELETE SET NULL;
            ALTER TABLE payment_events ADD CONSTRAINT payment_events_store_id_foreign FOREIGN KEY (store_id) REFERENCES stores(id) ON DELETE SET NULL;

            CREATE UNIQUE INDEX orders_one_pending_per_store ON orders (user_id, store_id) WHERE status = 'pending_payment';
            CREATE UNIQUE INDEX orders_coupon_once_per_customer ON orders (coupon_id, user_id) WHERE coupon_id IS NOT NULL AND status <> 'expired';
            ALTER SEQUENCE order_number_seq OWNED BY orders.number;

            CREATE INDEX orders_store_created_index ON orders (store_id, created_at DESC);
            CREATE INDEX orders_store_filter_index ON orders (store_id, status, fulfillment_status);
            CREATE INDEX orders_user_created_index ON orders (user_id, created_at DESC);
            CREATE INDEX orders_pending_expiry_index ON orders (reserved_until) WHERE status = 'pending_payment';
            CREATE INDEX order_items_variant_index ON order_items (variant_id);
            CREATE INDEX order_status_history_order_created_index ON order_status_history (order_id, created_at);
            CREATE INDEX payment_events_type_received_index ON payment_events (type, received_at);
            CREATE INDEX payment_events_object_index ON payment_events (object_id);
            CREATE INDEX payment_events_order_index ON payment_events (order_id);
            CREATE INDEX payment_events_unprocessed_index ON payment_events (received_at) WHERE processed_at IS NULL;
            SQL);
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE inventory_movements DROP CONSTRAINT IF EXISTS inventory_movements_order_foreign');
        Schema::dropIfExists('order_status_history');
        Schema::dropIfExists('payment_events');
        Schema::dropIfExists('order_items');
        Schema::dropIfExists('orders');
        Schema::dropIfExists('coupons');
    }
};
