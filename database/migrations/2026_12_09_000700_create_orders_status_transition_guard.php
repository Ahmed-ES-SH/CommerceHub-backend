<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Schema v5 status-axis state machine in the database: defence in depth for
 * OrderStatus::canTransitionTo() (research R8). A rejected change raises SQLSTATE 23514 with
 * constraint name `orders_status_transition_guard`.
 *
 * The function uses CREATE OR REPLACE because `migrate:fresh` drops tables (and so the trigger)
 * but not functions.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION orders_guard_status_transition() RETURNS trigger
            LANGUAGE plpgsql AS $$
            BEGIN
                IF NEW.status IS DISTINCT FROM OLD.status AND NOT (
                    (OLD.status = 'pending_payment' AND NEW.status IN ('confirmed', 'expired', 'cancelled'))
                    OR (OLD.status = 'confirmed' AND NEW.status = 'cancelled')
                ) THEN
                    RAISE EXCEPTION 'illegal order status transition % -> % (order %)', OLD.status, NEW.status, OLD.id
                        USING ERRCODE = 'check_violation', CONSTRAINT = 'orders_status_transition_guard';
                END IF;
                RETURN NEW;
            END;
            $$;

            CREATE TRIGGER orders_status_transition_guard
                BEFORE UPDATE OF status ON orders
                FOR EACH ROW EXECUTE FUNCTION orders_guard_status_transition();
            SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            DROP TRIGGER IF EXISTS orders_status_transition_guard ON orders;
            DROP FUNCTION IF EXISTS orders_guard_status_transition();
            SQL);
    }
};
