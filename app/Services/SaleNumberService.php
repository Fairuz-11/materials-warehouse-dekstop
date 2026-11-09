<?php

namespace App\Services;

use App\Models\Sale;
use Illuminate\Support\Facades\DB;

/**
 * Generates unique sequential sale numbers with DB advisory lock.
 * Format: SALE-YYYYMM-NNNNN (e.g. SALE-202611-00001)
 */
class SaleNumberService
{
    private const LOCK_NAME = 'sale_number_generation';

    private const LOCK_TIMEOUT = 5;

    public function generate(): string
    {
        $prefix = 'SALE-'.now()->format('Ym').'-';

        $acquired = DB::selectOne('SELECT GET_LOCK(?, ?) AS acquired', [self::LOCK_NAME, self::LOCK_TIMEOUT]);

        if (! $acquired || ! $acquired->acquired) {
            return $prefix.now()->format('His').random_int(100, 999);
        }

        try {
            $last = Sale::withoutGlobalScopes()
                ->selectRaw("MAX(CAST(SUBSTRING_INDEX(sale_number, '-', -1) AS UNSIGNED)) AS max_seq")
                ->value('max_seq');

            return $prefix.str_pad((string) (($last ?? 0) + 1), 5, '0', STR_PAD_LEFT);
        } finally {
            DB::selectOne('SELECT RELEASE_LOCK(?)', [self::LOCK_NAME]);
        }
    }
}
