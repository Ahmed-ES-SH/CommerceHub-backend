<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Schema v6 vendor payouts and append-only ledger entries.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE TABLE vendor_payouts (
                id bigserial NOT NULL PRIMARY KEY,
                store_id bigint NOT NULL,
                amount_cents bigint NOT NULL CHECK (amount_cents > 0),
                reference varchar(100),
                note text,
                paid_by bigint,
                paid_at timestamptz NOT NULL DEFAULT now(),
                created_at timestamptz,
                updated_at timestamptz
            );

            CREATE TABLE vendor_ledger_entries (
                id bigserial NOT NULL PRIMARY KEY,
                store_id bigint NOT NULL,
                type varchar(20) NOT NULL CHECK (type IN ('sale_credit', 'refund_debit', 'payout_debit')),
                amount_cents bigint NOT NULL,
                order_id bigint,
                payout_id bigint,
                available_at timestamptz NOT NULL,
                created_at timestamptz NOT NULL DEFAULT now()
            );

            ALTER TABLE vendor_payouts ADD CONSTRAINT vendor_payouts_store_id_id_unique UNIQUE (store_id, id);
            ALTER TABLE vendor_ledger_entries ADD CONSTRAINT vendor_ledger_entries_sign_check CHECK ((type = 'sale_credit' AND amount_cents > 0) OR (type IN ('refund_debit', 'payout_debit') AND amount_cents < 0));
            ALTER TABLE vendor_ledger_entries ADD CONSTRAINT vendor_ledger_entries_reference_check CHECK ((type IN ('sale_credit', 'refund_debit') AND order_id IS NOT NULL AND payout_id IS NULL) OR (type = 'payout_debit' AND payout_id IS NOT NULL AND order_id IS NULL));

            ALTER TABLE vendor_payouts ADD CONSTRAINT vendor_payouts_store_id_foreign FOREIGN KEY (store_id) REFERENCES stores(id) ON DELETE RESTRICT;
            ALTER TABLE vendor_payouts ADD CONSTRAINT vendor_payouts_paid_by_foreign FOREIGN KEY (paid_by) REFERENCES users(id) ON DELETE SET NULL;
            ALTER TABLE vendor_ledger_entries ADD CONSTRAINT vendor_ledger_entries_store_id_foreign FOREIGN KEY (store_id) REFERENCES stores(id) ON DELETE RESTRICT;
            ALTER TABLE vendor_ledger_entries ADD CONSTRAINT vendor_ledger_entries_order_foreign FOREIGN KEY (store_id, order_id) REFERENCES orders (store_id, id) ON DELETE RESTRICT;
            ALTER TABLE vendor_ledger_entries ADD CONSTRAINT vendor_ledger_entries_payout_foreign FOREIGN KEY (store_id, payout_id) REFERENCES vendor_payouts (store_id, id) ON DELETE RESTRICT;

            CREATE UNIQUE INDEX vendor_ledger_entries_order_once ON vendor_ledger_entries (order_id, type) WHERE order_id IS NOT NULL;
            CREATE UNIQUE INDEX vendor_ledger_entries_payout_once ON vendor_ledger_entries (payout_id) WHERE payout_id IS NOT NULL;
            CREATE INDEX vendor_ledger_entries_store_available_index ON vendor_ledger_entries (store_id, available_at);
            CREATE INDEX vendor_payouts_store_paid_index ON vendor_payouts (store_id, paid_at);
            SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('vendor_ledger_entries');
        Schema::dropIfExists('vendor_payouts');
    }
};
