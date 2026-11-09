<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\StoreUserRequest;
use App\Http\Requests\Api\V1\UpdateUserRequest;
use App\Http\Resources\Api\V1\UserListResource;
use App\Http\Resources\Api\V1\UserResource;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

/**
 * User/employee account management — admin_gudang only.
 *
 * No public registration. Accounts are created by admin_gudang.
 * Deactivation uses is_active = false; hard-delete is never exposed.
 * When a user is deactivated, all their Sanctum tokens are revoked.
 */
class UserController extends Controller
{
    /** GET /api/v1/users */
    public function index(Request $request): AnonymousResourceCollection
    {
        $this->authorize('viewAny', User::class);

        $request->validate([
            'role' => ['sometimes', 'string', 'in:admin_gudang,admin_kasir'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);

        $query = User::orderBy('name');

        if ($request->filled('role')) {
            $query->where('role', $request->role);
        }
        if ($request->has('is_active')) {
            $boolValue = filter_var($request->is_active, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
            if ($boolValue !== null) {
                $query->where('is_active', $boolValue);
            }
        }

        $perPage = min((int) $request->input('per_page', 15), 100);

        return UserListResource::collection($query->paginate($perPage));
    }

    /** POST /api/v1/users */
    public function store(StoreUserRequest $request): JsonResponse
    {
        $user = User::create($request->validated());

        return response()->json([
            'message' => 'Akun karyawan berhasil dibuat.',
            'user' => new UserResource($user),
        ], 201);
    }

    /** GET /api/v1/users/{user} */
    public function show(Request $request, User $user): JsonResponse
    {
        $this->authorize('view', $user);

        return response()->json(['user' => new UserResource($user)]);
    }

    /** PUT /api/v1/users/{user} */
    public function update(UpdateUserRequest $request, User $user): JsonResponse
    {
        $user->update($request->validated());

        return response()->json([
            'message' => 'Data karyawan berhasil diperbarui.',
            'user' => new UserResource($user->fresh()),
        ]);
    }

    /**
     * DELETE /api/v1/users/{user}
     * Deactivates the account and revokes all tokens.
     * Hard-delete is never permitted (UserPolicy::delete returns false).
     */
    public function destroy(Request $request, User $user): JsonResponse
    {
        $this->authorize('delete', $user);

        // Policy returns false — this will always 403.
        // Deactivation is done via PUT /users/{user} with is_active=false.
        // This endpoint exists only to return a clear error for DELETE attempts.
        abort(403, 'Akun tidak dapat dihapus. Gunakan nonaktifkan (is_active = false).');
    }

    /**
     * POST /api/v1/users/{user}/deactivate
     * Deactivates the account and revokes all remaining tokens.
     */
    public function deactivate(Request $request, User $user): JsonResponse
    {
        $this->authorize('update', $user);

        if (! $user->is_active) {
            return response()->json(['message' => 'Akun sudah tidak aktif.']);
        }

        $user->update(['is_active' => false]);
        $user->tokens()->delete();

        return response()->json(['message' => "Akun '{$user->name}' berhasil dinonaktifkan dan seluruh token dicabut."]);
    }

    /**
     * POST /api/v1/users/{user}/activate
     * Reactivates a deactivated account.
     */
    public function activate(Request $request, User $user): JsonResponse
    {
        $this->authorize('update', $user);

        $user->update(['is_active' => true]);

        return response()->json(['message' => "Akun '{$user->name}' berhasil diaktifkan kembali."]);
    }
}
