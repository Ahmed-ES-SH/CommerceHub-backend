<?php

use App\Domain\Ledger\Models\VendorLedgerEntry;
use App\Domain\Ledger\Models\VendorPayout;
use App\Domain\Orders\Models\Order;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/*
 * Every named object in ../docs/CommerceHub-schema-v6.sql must exist in the migrated database under
 * the exact same name (NFR-DATA-1..4, PRD R9). The lists mirror the schema file one to one; when the
 * schema gets a new version, these lists change with it.
 */

dataset('schema v6 check constraints', [
    ['users', 'users_demo_role_flag_check'],
    ['stores', 'stores_rejection_reason_check'],
    ['stores', 'stores_reviewed_check'],
    ['categories', 'categories_not_self_parent_check'],
    ['products', 'products_featured_at_check'],
    ['products', 'products_archived_at_check'],
    ['product_images', 'product_images_object_key_check'],
    ['product_variants', 'product_variants_reserved_check'],
    ['product_variants', 'product_variants_compare_at_check'],
    ['product_variants', 'product_variants_simple_signature_check'],
    ['inventory_movements', 'inventory_movements_delta_check'],
    ['inventory_movements', 'inventory_movements_order_check'],
    ['inventory_movements', 'inventory_movements_after_check'],
    ['coupons', 'coupons_type_value_check'],
    ['coupons', 'coupons_window_check'],
    ['coupons', 'coupons_usage_check'],
    ['orders', 'orders_total_equation_check'],
    ['orders', 'orders_discount_check'],
    ['orders', 'orders_platform_fee_check'],
    ['orders', 'orders_coupon_snapshot_check'],
    ['orders', 'orders_axes_consistency_check'],
    ['orders', 'orders_fulfillment_check'],
    ['orders', 'orders_pending_reservation_check'],
    ['orders', 'orders_paid_at_check'],
    ['orders', 'orders_refunded_at_check'],
    ['order_items', 'order_items_line_total_check'],
    ['order_status_history', 'order_status_history_values_check'],
    ['order_status_history', 'order_status_history_status_transition_check'],
    ['order_status_history', 'order_status_history_actor_check'],
    ['payment_events', 'payment_events_outcome_processed_check'],
    ['store_status_history', 'store_status_history_transition_check'],
    ['admin_alerts', 'admin_alerts_order_required_check'],
    ['sandbox_sessions', 'sandbox_sessions_template_check'],
    ['vendor_ledger_entries', 'vendor_ledger_entries_sign_check'],
    ['vendor_ledger_entries', 'vendor_ledger_entries_reference_check'],
]);

dataset('schema v6 unique constraints', [
    ['categories', 'categories_id_level_unique'],
    ['categories', 'categories_parent_name_unique'],
    ['categories', 'categories_parent_name_ar_unique'],
    ['products', 'products_store_id_id_unique'],
    ['products', 'products_store_id_slug_unique'],
    ['product_variants', 'product_variants_store_id_id_unique'],
    ['product_variants', 'product_variants_product_id_id_unique'],
    ['product_variants', 'product_variants_product_signature_unique'],
    ['product_variants', 'product_variants_store_sku_unique'],
    ['cart_items', 'cart_items_user_variant_unique'],
    ['cart_merges', 'cart_merges_user_merge_unique'],
    ['coupons', 'coupons_store_code_unique'],
    ['coupons', 'coupons_store_id_id_unique'],
    ['orders', 'orders_store_id_id_unique'],
    ['order_items', 'order_items_order_variant_unique'],
    ['store_newsletter_subscribers', 'store_newsletter_subscribers_store_email_unique'],
    ['vendor_payouts', 'vendor_payouts_store_id_id_unique'],
]);

dataset('schema v6 foreign keys', [
    ['stores', 'stores_owner_id_foreign'],
    ['stores', 'stores_reviewed_by_foreign'],
    ['store_pages', 'store_pages_store_id_foreign'],
    ['categories', 'categories_parent_level_foreign'],
    ['products', 'products_store_id_foreign'],
    ['products', 'products_category_id_foreign'],
    ['products', 'products_featured_reviewed_by_foreign'],
    ['product_images', 'product_images_product_foreign'],
    ['product_images', 'product_images_variant_foreign'],
    ['product_variants', 'product_variants_product_foreign'],
    ['inventory_movements', 'inventory_movements_actor_id_foreign'],
    ['inventory_movements', 'inventory_movements_variant_foreign'],
    ['inventory_movements', 'inventory_movements_order_foreign'],
    ['cart_items', 'cart_items_user_id_foreign'],
    ['cart_items', 'cart_items_variant_foreign'],
    ['cart_merges', 'cart_merges_user_id_foreign'],
    ['coupons', 'coupons_store_id_foreign'],
    ['orders', 'orders_user_id_foreign'],
    ['orders', 'orders_store_id_foreign'],
    ['orders', 'orders_coupon_foreign'],
    ['order_items', 'order_items_order_foreign'],
    ['order_items', 'order_items_variant_foreign'],
    ['order_status_history', 'order_status_history_order_id_foreign'],
    ['order_status_history', 'order_status_history_actor_id_foreign'],
    ['order_status_history', 'order_status_history_payment_event_id_foreign'],
    ['payment_events', 'payment_events_order_id_foreign'],
    ['payment_events', 'payment_events_store_id_foreign'],
    ['store_status_history', 'store_status_history_store_id_foreign'],
    ['store_status_history', 'store_status_history_actor_id_foreign'],
    ['admin_alerts', 'admin_alerts_order_id_foreign'],
    ['admin_alerts', 'admin_alerts_store_id_foreign'],
    ['admin_alerts', 'admin_alerts_payment_event_id_foreign'],
    ['admin_alerts', 'admin_alerts_resolved_by_foreign'],
    ['store_newsletter_subscribers', 'store_newsletter_subscribers_store_id_foreign'],
    ['store_newsletter_subscribers', 'store_newsletter_subscribers_user_id_foreign'],
    ['user_addresses', 'user_addresses_user_id_foreign'],
    ['sandbox_sessions', 'sandbox_sessions_user_id_foreign'],
    ['sandbox_sessions', 'sandbox_sessions_store_id_foreign'],
    ['sandbox_sessions', 'sandbox_sessions_template_store_id_foreign'],
    ['vendor_payouts', 'vendor_payouts_store_id_foreign'],
    ['vendor_payouts', 'vendor_payouts_paid_by_foreign'],
    ['vendor_ledger_entries', 'vendor_ledger_entries_store_id_foreign'],
    ['vendor_ledger_entries', 'vendor_ledger_entries_order_foreign'],
    ['vendor_ledger_entries', 'vendor_ledger_entries_payout_foreign'],
]);

dataset('schema v6 indexes', [
    ['users', 'users_demo_role_unique'],
    ['stores', 'stores_review_queue_index'],
    ['stores', 'stores_sellable_index'],
    ['categories', 'categories_parent_sort_index'],
    ['products', 'products_name_trgm_index'],
    ['products', 'products_featured_index'],
    ['products', 'products_featured_queue_index'],
    ['products', 'products_store_status_index'],
    ['products', 'products_category_index'],
    ['product_images', 'product_images_product_sort_index'],
    ['product_variants', 'product_variants_product_position_index'],
    ['inventory_movements', 'inventory_movements_exactly_once'],
    ['inventory_movements', 'inventory_movements_variant_created_index'],
    ['inventory_movements', 'inventory_movements_store_created_index'],
    ['cart_items', 'cart_items_user_store_index'],
    ['orders', 'orders_one_pending_per_store'],
    ['orders', 'orders_coupon_once_per_customer'],
    ['orders', 'orders_store_created_index'],
    ['orders', 'orders_store_filter_index'],
    ['orders', 'orders_user_created_index'],
    ['orders', 'orders_pending_expiry_index'],
    ['order_items', 'order_items_variant_index'],
    ['order_status_history', 'order_status_history_order_created_index'],
    ['payment_events', 'payment_events_type_received_index'],
    ['payment_events', 'payment_events_object_index'],
    ['payment_events', 'payment_events_order_index'],
    ['payment_events', 'payment_events_unprocessed_index'],
    ['store_status_history', 'store_status_history_store_created_index'],
    ['admin_alerts', 'admin_alerts_open_unique'],
    ['admin_alerts', 'admin_alerts_open_index'],
    ['user_addresses', 'user_addresses_one_default'],
    ['sandbox_sessions', 'sandbox_sessions_expires_index'],
    ['personal_access_tokens', 'personal_access_tokens_tokenable_type_tokenable_id_index'],
    ['personal_access_tokens', 'personal_access_tokens_expires_at_index'],
    ['jobs', 'jobs_queue_index'],
    ['vendor_ledger_entries', 'vendor_ledger_entries_order_once'],
    ['vendor_ledger_entries', 'vendor_ledger_entries_payout_once'],
    ['vendor_ledger_entries', 'vendor_ledger_entries_store_available_index'],
    ['vendor_payouts', 'vendor_payouts_store_paid_index'],
]);

dataset('schema v6 partial unique indexes', [
    ['users_demo_role_unique', 'demo_role IS NOT NULL'],
    ['inventory_movements_exactly_once', 'order_id IS NOT NULL'],
    ['orders_one_pending_per_store', "status)::text = 'pending_payment'"],
    ['orders_coupon_once_per_customer', "status)::text <> 'expired'"],
    ['admin_alerts_open_unique', 'resolved_at IS NULL'],
    ['user_addresses_one_default', 'WHERE is_default'],
    ['vendor_ledger_entries_order_once', 'order_id IS NOT NULL'],
    ['vendor_ledger_entries_payout_once', 'payout_id IS NOT NULL'],
]);

/**
 * Looks up a named constraint on a table and returns its pg_constraint type letter
 * (c = check, u = unique, f = foreign key), or null when it does not exist.
 */
function constraintType(string $table, string $constraint): ?string
{
    return DB::scalar(
        'SELECT contype FROM pg_constraint WHERE conname = ? AND conrelid = ?::regclass',
        [$constraint, $table],
    );
}

describe('NFR-DATA-1..4 schema v6 parity', function () {
    it('has the named check constraint', function (string $table, string $constraint) {
        expect(constraintType($table, $constraint))->toBe('c');
    })->with('schema v6 check constraints');

    it('has the named unique constraint', function (string $table, string $constraint) {
        expect(constraintType($table, $constraint))->toBe('u');
    })->with('schema v6 unique constraints');

    it('has the named foreign key', function (string $table, string $constraint) {
        expect(constraintType($table, $constraint))->toBe('f');
    })->with('schema v6 foreign keys');

    it('has the named index', function (string $table, string $index) {
        $exists = DB::table('pg_indexes')
            ->where('schemaname', 'public')
            ->where('tablename', $table)
            ->where('indexname', $index)
            ->exists();

        expect($exists)->toBeTrue();
    })->with('schema v6 indexes');

    it('keeps the partial predicate of a unique index', function (string $index, string $predicate) {
        $definition = DB::scalar('SELECT indexdef FROM pg_indexes WHERE indexname = ?', [$index]);

        expect($definition)->toStartWith('CREATE UNIQUE INDEX')->toContain($predicate);
    })->with('schema v6 partial unique indexes');

    it('builds products_name_trgm_index as a GIN trigram index', function () {
        $definition = DB::scalar('SELECT indexdef FROM pg_indexes WHERE indexname = ?', ['products_name_trgm_index']);

        expect($definition)->toContain('USING gin')->toContain('gin_trgm_ops');
    });

    it('builds products_name_trgm_index on the search form of the name', function () {
        $definition = DB::scalar('SELECT indexdef FROM pg_indexes WHERE indexname = ?', ['products_name_trgm_index']);

        expect($definition)->toContain('(normalize_search_text((name)::text)');
    });

    it('has normalize_search_text() as an immutable, strict and parallel safe function', function () {
        $function = DB::selectOne(
            "SELECT provolatile, proisstrict, proparallel FROM pg_proc WHERE oid = 'normalize_search_text(text)'::regprocedure",
        );

        expect((array) $function)->toBe(['provolatile' => 'i', 'proisstrict' => true, 'proparallel' => 's']);
    });

    it('generates the category level columns', function () {
        $generated = DB::table('information_schema.columns')
            ->where('table_name', 'categories')
            ->where('is_generated', 'ALWAYS')
            ->orderBy('column_name')
            ->pluck('column_name')
            ->all();

        expect($generated)->toBe(['level', 'parent_level']);
    });

    it('has the orders_status_transition_guard trigger on orders', function () {
        $trigger = DB::table('pg_trigger')
            ->where('tgname', 'orders_status_transition_guard')
            ->where('tgrelid', DB::raw("'orders'::regclass"))
            ->exists();

        expect($trigger)->toBeTrue();
    });

    it('generates order numbers from order_number_seq', function () {
        $default = DB::scalar(
            "SELECT column_default FROM information_schema.columns WHERE table_name = 'orders' AND column_name = 'number'",
        );

        expect($default)->toContain("nextval('order_number_seq'");
    });
});

describe('vendor ledger database checks', function () {
    it('rejects a sale credit with a negative amount', function () {
        $order = Order::factory()->create();

        VendorLedgerEntry::factory()->saleCredit($order)->create(['amount_cents' => -100]);
    })->throws(QueryException::class, 'vendor_ledger_entries_sign_check');

    it('rejects an order reference on a payout debit', function () {
        $order = Order::factory()->create();
        $payout = VendorPayout::factory()->create(['store_id' => $order->store_id]);

        VendorLedgerEntry::factory()->payoutDebit($payout)->create(['order_id' => $order->id]);
    })->throws(QueryException::class, 'vendor_ledger_entries_reference_check');

    it('allows only one sale credit for an order', function () {
        $order = Order::factory()->create();

        VendorLedgerEntry::factory()->saleCredit($order)->create();
        VendorLedgerEntry::factory()->saleCredit($order)->create();
    })->throws(QueryException::class, 'vendor_ledger_entries_order_once');
});
