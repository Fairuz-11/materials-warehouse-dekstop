<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Add cash payment fields to the sales table.
     *
     * amount_paid   — the cash amount handed by the customer (nullable:
     *                 old sales before this migration have no payment info)
     * change_amount — computed change = amount_paid - total_amount
     *                 (nullable for the same reason)
     * cancelled_at  — timestamp set when a sale is voided; null = active
     * cancelled_by  — FK to the kasir who cancelled the sale
     *
     * Both payment columns are nullable so existing confirmed sales are
     * not broken and no synthetic data is fabricated.
     */
    public function up(): void
    {
        Schema::table('sales', function (Blueprint $table) {
            $table->decimal('amount_paid', 15, 2)->nullable()->after('total_amount');
            $table->decimal('change_amount', 15, 2)->nullable()->after('amount_paid');
            $table->timestamp('cancelled_at')->nullable()->after('idempotency_key');
            $table->foreignId('cancelled_by')->nullable()->after('cancelled_at')
                ->constrained('users')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('sales', function (Blueprint $table) {
            $table->dropForeign(['cancelled_by']);
            $table->dropColumn(['amount_paid', 'change_amount', 'cancelled_at', 'cancelled_by']);
        });
    }
};
