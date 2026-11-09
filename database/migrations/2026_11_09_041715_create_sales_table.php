<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Sales table — records a completed POS transaction by admin_kasir.
     *
     * A sale is always immediately confirmed (no draft state).
     * Each confirmed sale produces stock_movements with movement_type = 'sale'
     * and source_type = App\Models\Sale.
     *
     * sale_number  — unique sequential reference (e.g. SALE-202611-00001)
     * cashier_id   — the admin_kasir who processed the sale
     * total_amount — sum of all item subtotals (DECIMAL to avoid float errors)
     * note         — optional customer/transaction note
     * idempotency_key — prevents duplicate sales from client retries
     */
    public function up(): void
    {
        Schema::create('sales', function (Blueprint $table) {
            $table->id();
            $table->string('sale_number', 50)->unique();
            $table->foreignId('cashier_id')->constrained('users')->restrictOnDelete();
            $table->decimal('total_amount', 15, 2)->default(0);
            $table->text('note')->nullable();
            $table->string('idempotency_key', 100)->nullable()->unique();
            $table->timestamps();

            $table->index('cashier_id');
            $table->index('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sales');
    }
};
