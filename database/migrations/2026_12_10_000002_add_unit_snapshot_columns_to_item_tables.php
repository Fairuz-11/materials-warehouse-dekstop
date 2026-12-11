<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Add unit-conversion snapshot columns to the three item tables.
     *
     * ALL columns are nullable so that:
     *   1. Existing rows remain valid without backfill.
     *   2. Legacy requests that omit unit_id are treated as base-unit
     *      (factor = 1) in the application layer.
     *
     * SEMANTICS (same across all three tables):
     *   unit_id                   — FK to product_units (nullable = legacy row)
     *   quantity_base             — quantity expressed in the base unit
     *                               = quantity × conversion_factor_snapshot
     *                               (NULL for legacy rows)
     *   conversion_factor_snapshot — factor at the time of the transaction;
     *                               immutable after creation; protects cancel/void
     *   unit_name_snapshot        — human-readable unit name at time of tx;
     *                               survives unit rename or delete
     *
     * sale_items also gets:
     *   unit_price_snapshot       — selling_price from product_units at time of sale
     *
     * stock_transaction_items does NOT get unit_price_snapshot because
     * purchase_price already serves that role.
     *
     * stock_movements does NOT get unit_price_snapshot because movements
     * never carry price information.
     *
     * FK POLICY on unit_id:
     *   restrictOnDelete — a unit cannot be hard-deleted while snapshot rows
     *   still reference it. The service layer checks this before allowing delete.
     */
    public function up(): void
    {
        // ── sale_items ────────────────────────────────────────────────────
        Schema::table('sale_items', function (Blueprint $table) {
            $table->foreignId('unit_id')
                ->nullable()
                ->after('product_id')
                ->constrained('product_units')
                ->restrictOnDelete();
            $table->decimal('quantity_base', 15, 3)->nullable()->after('quantity');
            $table->decimal('conversion_factor_snapshot', 15, 6)->nullable()->after('quantity_base');
            $table->string('unit_name_snapshot', 30)->nullable()->after('conversion_factor_snapshot');
            $table->decimal('unit_price_snapshot', 15, 2)->nullable()->after('unit_name_snapshot');
        });

        // ── stock_transaction_items ───────────────────────────────────────
        Schema::table('stock_transaction_items', function (Blueprint $table) {
            $table->foreignId('unit_id')
                ->nullable()
                ->after('product_id')
                ->constrained('product_units')
                ->restrictOnDelete();
            $table->decimal('quantity_base', 15, 3)->nullable()->after('quantity');
            $table->decimal('conversion_factor_snapshot', 15, 6)->nullable()->after('quantity_base');
            $table->string('unit_name_snapshot', 30)->nullable()->after('conversion_factor_snapshot');
        });

        // ── stock_movements ───────────────────────────────────────────────
        Schema::table('stock_movements', function (Blueprint $table) {
            $table->foreignId('unit_id')
                ->nullable()
                ->after('product_id')
                ->constrained('product_units')
                ->restrictOnDelete();
            $table->decimal('quantity_base', 15, 3)->nullable()->after('quantity');
            $table->string('unit_name_snapshot', 30)->nullable()->after('quantity_base');
        });
    }

    public function down(): void
    {
        Schema::table('sale_items', function (Blueprint $table) {
            $table->dropForeign(['unit_id']);
            $table->dropColumn(['unit_id', 'quantity_base', 'conversion_factor_snapshot', 'unit_name_snapshot', 'unit_price_snapshot']);
        });

        Schema::table('stock_transaction_items', function (Blueprint $table) {
            $table->dropForeign(['unit_id']);
            $table->dropColumn(['unit_id', 'quantity_base', 'conversion_factor_snapshot', 'unit_name_snapshot']);
        });

        Schema::table('stock_movements', function (Blueprint $table) {
            $table->dropForeign(['unit_id']);
            $table->dropColumn(['unit_id', 'quantity_base', 'unit_name_snapshot']);
        });
    }
};
