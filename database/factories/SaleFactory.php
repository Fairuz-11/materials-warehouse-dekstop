<?php

namespace Database\Factories;

use App\Models\Sale;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Sale>
 */
class SaleFactory extends Factory
{
    private static int $seq = 0;

    public function definition(): array
    {
        self::$seq++;

        return [
            'sale_number' => 'SALE-TEST-'.str_pad((string) self::$seq, 5, '0', STR_PAD_LEFT),
            'cashier_id' => User::factory()->adminKasir(),
            'total_amount' => 0,
            'note' => null,
            'idempotency_key' => null,
        ];
    }
}
