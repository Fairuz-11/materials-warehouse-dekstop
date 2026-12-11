<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * Backfills a base product_unit row for every existing product.
 *
 * Rules:
 *   - Only insert if the product does not already have a base unit row.
 *   - name       = products.unit  (the existing string value)
 *   - factor     = 1              (base unit by definition)
 *   - is_base_unit = true
 *   - selling_price / purchase_price copied from products row
 *
 * Safe to run multiple times (idempotent via the unique constraint check).
 * Does NOT touch any existing transaction data.
 */
class ProductUnitBackfillSeeder extends Seeder
{
    public function run(): void
    {
        $products = DB::table('products')->get(['id', 'unit', 'selling_price', 'purchase_price']);

        $now = now()->toDateTimeString();

        foreach ($products as $product) {
            // Skip if a base unit already exists for this product
            $exists = DB::table('product_units')
                ->where('product_id', $product->id)
                ->where('is_base_unit', true)
                ->exists();

            if ($exists) {
                continue;
            }

            DB::table('product_units')->insert([
                'product_id' => $product->id,
                'name' => $product->unit,
                'conversion_factor' => '1.000000',
                'is_base_unit' => true,
                'selling_price' => $product->selling_price,
                'purchase_price' => $product->purchase_price,
                'is_active' => true,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        $this->command->info('ProductUnit backfill complete: '.count($products).' products processed.');
    }
}
