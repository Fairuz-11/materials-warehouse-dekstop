<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\StoreProductUnitRequest;
use App\Http\Requests\Api\V1\UpdateProductUnitRequest;
use App\Http\Resources\Api\V1\ProductUnitResource;
use App\Models\Product;
use App\Models\ProductUnit;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\DB;

/**
 * CRUD for product units of measure.
 *
 * Access rules:
 *   GET  — both admin_gudang and admin_kasir (shared middleware group)
 *   POST, PUT, DELETE — admin_gudang only (enforced in FormRequest authorize())
 *
 * Business rules:
 *   - Exactly one is_base_unit = true per product (enforced here).
 *   - conversion_factor must be > 0 (enforced by validation).
 *   - Hard-delete is blocked if the unit has transaction snapshots.
 *   - Editing a unit does not retroactively change snapshots.
 */
class ProductUnitController extends Controller
{
    /**
     * GET /api/v1/items/{item}/units
     * List all units for a product. Both roles can access.
     */
    public function index(Product $item): AnonymousResourceCollection
    {
        $units = $item->units()->get();

        return ProductUnitResource::collection($units);
    }

    /**
     * POST /api/v1/items/{item}/units
     * Admin gudang only (via StoreProductUnitRequest::authorize()).
     */
    public function store(StoreProductUnitRequest $request, Product $item): JsonResponse
    {
        $data = $request->validated();
        $data['product_id'] = $item->id;

        // If the new unit is marked as base unit, demote any existing base unit first
        if (! empty($data['is_base_unit'])) {
            $this->ensureSingleBaseUnit($item, null);
        }

        $unit = ProductUnit::create($data);

        return response()->json([
            'message' => 'Satuan berhasil ditambahkan.',
            'unit' => new ProductUnitResource($unit),
        ], 201);
    }

    /**
     * PUT /api/v1/items/{item}/units/{unit}
     * Admin gudang only (via UpdateProductUnitRequest::authorize()).
     */
    public function update(UpdateProductUnitRequest $request, Product $item, ProductUnit $unit): JsonResponse
    {
        $this->abortIfWrongProduct($item, $unit);

        $data = $request->validated();

        // If promoting this unit to base, demote the current base unit
        if (isset($data['is_base_unit']) && $data['is_base_unit']) {
            $this->ensureSingleBaseUnit($item, $unit->id);
        }

        $unit->update($data);

        return response()->json([
            'message' => 'Satuan berhasil diperbarui.',
            'unit' => new ProductUnitResource($unit->fresh()),
        ]);
    }

    /**
     * DELETE /api/v1/items/{item}/units/{unit}
     * Admin gudang only — checked directly on $request->user().
     *
     * Hard-delete is blocked when:
     *   (a) the unit is the base unit for this product, OR
     *   (b) the unit has existing transaction snapshots.
     */
    public function destroy(Request $request, Product $item, ProductUnit $unit): JsonResponse
    {
        if (! $request->user()->isAdminGudang()) {
            abort(403, 'Anda tidak memiliki izin untuk menghapus satuan.');
        }

        $this->abortIfWrongProduct($item, $unit);

        if ($unit->is_base_unit) {
            return response()->json([
                'message' => 'Satuan dasar tidak dapat dihapus. Jadikan satuan lain sebagai satuan dasar terlebih dahulu.',
            ], 422);
        }

        if ($unit->hasTransactionSnapshots()) {
            return response()->json([
                'message' => 'Satuan tidak dapat dihapus karena sudah digunakan dalam transaksi. Nonaktifkan satuan ini sebagai gantinya.',
            ], 422);
        }

        $unit->delete();

        return response()->json(['message' => 'Satuan berhasil dihapus.']);
    }

    /**
     * Ensure exactly one base unit per product.
     * Demotes the current base unit (if any), excluding $keepId.
     */
    private function ensureSingleBaseUnit(Product $item, ?int $keepId): void
    {
        DB::table('product_units')
            ->where('product_id', $item->id)
            ->where('is_base_unit', true)
            ->when($keepId !== null, fn ($q) => $q->where('id', '!=', $keepId))
            ->update(['is_base_unit' => false]);
    }

    /** Abort if the unit does not belong to the given product. */
    private function abortIfWrongProduct(Product $item, ProductUnit $unit): void
    {
        if ($unit->product_id !== $item->id) {
            abort(404);
        }
    }
}
