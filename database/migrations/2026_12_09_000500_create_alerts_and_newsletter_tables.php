<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Schema v5 `admin_alerts` and `store_newsletter_subscribers`, ported verbatim (research R2).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE TABLE admin_alerts (
                id bigserial NOT NULL PRIMARY KEY,
                type varchar(40) NOT NULL CHECK (type IN ('refund_failed', 'auto_refund_amount_mismatch', 'auto_refund_order_not_payable', 'webhook_processing_failed')),
                order_id bigint,
                store_id bigint,
                payment_event_id bigint,
                message varchar(500) NOT NULL,
                context jsonb,
                resolved_at timestamptz,
                resolved_by bigint,
                resolution_note text,
                created_at timestamptz,
                updated_at timestamptz
            );

            CREATE TABLE store_newsletter_subscribers (
                id bigserial NOT NULL PRIMARY KEY,
                store_id bigint NOT NULL,
                email varchar(255) NOT NULL CHECK (email = lower(email)),
                user_id bigint,
                subscribed_at timestamptz NOT NULL DEFAULT now(),
                unsubscribed_at timestamptz,
                created_at timestamptz,
                updated_at timestamptz
            );

            ALTER TABLE admin_alerts ADD CONSTRAINT admin_alerts_order_required_check CHECK (type = 'webhook_processing_failed' OR order_id IS NOT NULL);
            ALTER TABLE store_newsletter_subscribers ADD CONSTRAINT store_newsletter_subscribers_store_email_unique UNIQUE (store_id, email);

            ALTER TABLE admin_alerts ADD CONSTRAINT admin_alerts_order_id_foreign FOREIGN KEY (order_id) REFERENCES orders(id) ON DELETE CASCADE;
            ALTER TABLE admin_alerts ADD CONSTRAINT admin_alerts_store_id_foreign FOREIGN KEY (store_id) REFERENCES stores(id) ON DELETE CASCADE;
            ALTER TABLE admin_alerts ADD CONSTRAINT admin_alerts_payment_event_id_foreign FOREIGN KEY (payment_event_id) REFERENCES payment_events(id) ON DELETE SET NULL;
            ALTER TABLE admin_alerts ADD CONSTRAINT admin_alerts_resolved_by_foreign FOREIGN KEY (resolved_by) REFERENCES users(id) ON DELETE SET NULL;
            ALTER TABLE store_newsletter_subscribers ADD CONSTRAINT store_newsletter_subscribers_store_id_foreign FOREIGN KEY (store_id) REFERENCES stores(id) ON DELETE CASCADE;
            ALTER TABLE store_newsletter_subscribers ADD CONSTRAINT store_newsletter_subscribers_user_id_foreign FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL;

            CREATE UNIQUE INDEX admin_alerts_open_unique ON admin_alerts (type, order_id) WHERE resolved_at IS NULL AND order_id IS NOT NULL;
            CREATE INDEX admin_alerts_open_index ON admin_alerts (created_at DESC) WHERE resolved_at IS NULL;
            SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('store_newsletter_subscribers');
        Schema::dropIfExists('admin_alerts');
    }
};
