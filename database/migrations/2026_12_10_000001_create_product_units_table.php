<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * product_units — defines available units of measure per product.
     *
     * DESIGN RULES:
     *   - Each product must have exactly one base unit (is_base_unit = 1,
     *     conversion_factor = 1). This is enforced by the service layer.
     *   - conversion_factor = how many base units make one of this unit.
     *       e.g. "dus" with factor 4 means 1 dus = 4 keping (base unit).
     *   - selling_price and purchase_price here take priority over
     *     products.selling_price when a unit is explicitly selected.
     *   - restrictOnDelete on product_id: unit definitions must survive
     *     product deactivation. Hard-delete of a unit is blocked if it
     *     has been referenced by any transaction snapshot (enforced at
     *     service layer by checking snapshot FK before delete).
     *
     * BACKWARD COMPATIBILITY:
     *   Every existing product gets a backfill row (see seeder) with
     *   name = products.unit, factor = 1, is_base_unit = true.
     *   New transactions without a unit_id fall back to this base unit.
     */
    public function up(): void
    {
        Schema::create('product_units', function (Blueprint $table) {
            $table->id();
            $table->foreignId('product_id')
                ->constrained('products')
                ->restrictOnDelete();
            $table->string('name', 30);
            $table->decimal('conversion_factor', 15, 6);       // must be > 0
            $table->boolean('is_base_unit')->default(false);    // exactly one per product
            $table->decimal('selling_price', 15, 2)->nullable();
            $table->decimal('purchase_price', 15, 2)->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            // Unit name must be unique within a product
            $table->unique(['product_id', 'name'], 'product_units_product_id_name_unique');
            $table->index(['product_id', 'is_active'], 'product_units_product_id_active_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('product_units');
    }
};
