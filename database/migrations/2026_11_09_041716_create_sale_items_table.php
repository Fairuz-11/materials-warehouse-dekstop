<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Sale items — one row per product line in a sale.
     *
     * quantity      — DECIMAL(15,3) for fractional materials (e.g. 2.5 sak)
     * unit_price    — snapshot of selling_price at the time of sale
     * subtotal      — quantity × unit_price (stored for audit)
     * stock_before  — current_stock of the product before this sale item
     * stock_after   — current_stock after (stock_before - quantity)
     *
     * cascadeOnDelete: items belong to the parent sale
     * restrictOnDelete on product_id: history must survive product deactivation
     */
    public function up(): void
    {
        Schema::create('sale_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('sale_id')->constrained('sales')->cascadeOnDelete();
            $table->foreignId('product_id')->constrained('products')->restrictOnDelete();
            $table->decimal('quantity', 15, 3);
            $table->decimal('unit_price', 15, 2);
            $table->decimal('subtotal', 15, 2);
            $table->decimal('stock_before', 15, 3);
            $table->decimal('stock_after', 15, 3);

            $table->index(['sale_id', 'product_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sale_items');
    }
};
