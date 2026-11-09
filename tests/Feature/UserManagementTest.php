<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * User Management API — 16 scenarios.
 *
 * Routes under test (admin_gudang only):
 *   GET  /api/v1/users
 *   POST /api/v1/users
 *   GET  /api/v1/users/{user}
 *   PUT  /api/v1/users/{user}
 *   POST /api/v1/users/{user}/deactivate
 *   POST /api/v1/users/{user}/activate
 */
class UserManagementTest extends TestCase
{
    use RefreshDatabase;

    private function gudang(): User
    {
        return User::factory()->adminGudang()->create();
    }

    private function kasir(): User
    {
        return User::factory()->adminKasir()->create();
    }

    private function newUserPayload(array $overrides = []): array
    {
        return array_merge([
            'name' => 'Budi Santoso',
            'username' => 'budi_kasir',
            'email' => 'budi@example.com',
            'password' => 'Password@123',
            'password_confirmation' => 'Password@123',
            'role' => 'admin_kasir',
        ], $overrides);
    }

    // ── 1. Tanpa autentikasi ditolak ─────────────────────────────────────

    public function test_tanpa_autentikasi_ditolak(): void
    {
        $this->getJson('/api/v1/users')->assertStatus(401);
        $this->postJson('/api/v1/users', [])->assertStatus(401);
    }

    // ── 2. admin_kasir tidak bisa kelola akun ────────────────────────────

    public function test_admin_kasir_tidak_bisa_kelola_akun(): void
    {
        $kasir = $this->kasir();

        $this->actingAs($kasir, 'sanctum')->getJson('/api/v1/users')->assertStatus(403);
        $this->actingAs($kasir, 'sanctum')->postJson('/api/v1/users', [])->assertStatus(403);
    }

    // ── 3. admin_gudang dapat list pengguna ──────────────────────────────

    public function test_admin_gudang_dapat_list_pengguna(): void
    {
        $gudang = $this->gudang();
        User::factory()->adminKasir()->count(3)->create();

        $response = $this->actingAs($gudang, 'sanctum')
            ->getJson('/api/v1/users')
            ->assertOk()
            ->assertJsonStructure(['data', 'links', 'meta']);

        // gudang + 3 kasir = 4 total
        $this->assertSame(4, $response->json('meta.total'));
    }

    // ── 4. Filter berdasarkan role ────────────────────────────────────────

    public function test_filter_pengguna_berdasarkan_role(): void
    {
        $gudang = $this->gudang();
        User::factory()->adminKasir()->count(3)->create();

        $this->actingAs($gudang, 'sanctum')
            ->getJson('/api/v1/users?role=admin_kasir')
            ->assertOk()
            ->assertJsonCount(3, 'data');

        $this->actingAs($gudang, 'sanctum')
            ->getJson('/api/v1/users?role=admin_gudang')
            ->assertOk()
            ->assertJsonCount(1, 'data');
    }

    // ── 5. Buat akun karyawan berhasil ───────────────────────────────────

    public function test_buat_akun_karyawan_berhasil(): void
    {
        $gudang = $this->gudang();

        $response = $this->actingAs($gudang, 'sanctum')
            ->postJson('/api/v1/users', $this->newUserPayload())
            ->assertStatus(201)
            ->assertJsonPath('user.username', 'budi_kasir')
            ->assertJsonPath('user.role', 'admin_kasir');

        // Password tidak boleh bocor ke response
        $this->assertArrayNotHasKey('password', $response->json('user') ?? []);

        // Password di DB harus ter-hash
        $created = User::where('username', 'budi_kasir')->first();
        $this->assertTrue(Hash::check('Password@123', $created->password));
    }

    // ── 6. Username duplikat ditolak ─────────────────────────────────────

    public function test_username_duplikat_ditolak(): void
    {
        $gudang = $this->gudang();
        User::factory()->create(['username' => 'budi_kasir']);

        $this->actingAs($gudang, 'sanctum')
            ->postJson('/api/v1/users', $this->newUserPayload())
            ->assertStatus(422)
            ->assertJsonValidationErrors(['username']);
    }

    // ── 7. Email duplikat ditolak ────────────────────────────────────────

    public function test_email_duplikat_ditolak(): void
    {
        $gudang = $this->gudang();
        User::factory()->create(['email' => 'budi@example.com']);

        $this->actingAs($gudang, 'sanctum')
            ->postJson('/api/v1/users', $this->newUserPayload())
            ->assertStatus(422)
            ->assertJsonValidationErrors(['email']);
    }

    // ── 8. Detail pengguna ────────────────────────────────────────────────

    public function test_detail_pengguna_dapat_dilihat(): void
    {
        $gudang = $this->gudang();
        $target = User::factory()->adminKasir()->create(['name' => 'Citra Kasir']);

        $this->actingAs($gudang, 'sanctum')
            ->getJson("/api/v1/users/{$target->id}")
            ->assertOk()
            ->assertJsonPath('user.name', 'Citra Kasir');
    }

    // ── 9. Update data pengguna ───────────────────────────────────────────

    public function test_update_data_pengguna(): void
    {
        $gudang = $this->gudang();
        $target = User::factory()->adminKasir()->create(['name' => 'Lama']);

        $this->actingAs($gudang, 'sanctum')
            ->putJson("/api/v1/users/{$target->id}", ['name' => 'Baru'])
            ->assertOk()
            ->assertJsonPath('user.name', 'Baru');

        $this->assertDatabaseHas('users', ['id' => $target->id, 'name' => 'Baru']);
    }

    // ── 10. Deaktivasi akun mencabut token ───────────────────────────────

    public function test_deaktivasi_akun_mencabut_token(): void
    {
        $gudang = $this->gudang();
        $kasir = $this->kasir();

        // Kasir punya token aktif
        $token = $kasir->createToken('t1', ['*'], now()->addHours(8))->plainTextToken;
        $this->assertDatabaseCount('personal_access_tokens', 1);

        $this->actingAs($gudang, 'sanctum')
            ->postJson("/api/v1/users/{$kasir->id}/deactivate")
            ->assertOk()
            ->assertJsonPath('message', fn ($v) => str_contains($v, 'dinonaktifkan'));

        $this->assertDatabaseHas('users', ['id' => $kasir->id, 'is_active' => false]);
        // Token harus sudah dicabut
        $this->assertDatabaseMissing('personal_access_tokens', ['tokenable_id' => $kasir->id]);
    }

    // ── 11. Akun dinonaktifkan tidak bisa login ──────────────────────────

    public function test_akun_nonaktif_tidak_bisa_login(): void
    {
        User::factory()->create([
            'username' => 'nonaktif',
            'password' => Hash::make('password123'),
            'is_active' => false,
        ]);

        $this->postJson('/api/v1/auth/login', [
            'username' => 'nonaktif',
            'password' => 'password123',
        ])->assertStatus(403);
    }

    // ── 12. Aktivasi akun kembali ─────────────────────────────────────────

    public function test_aktivasi_akun_kembali(): void
    {
        $gudang = $this->gudang();
        $kasir = User::factory()->adminKasir()->inactive()->create();

        $this->actingAs($gudang, 'sanctum')
            ->postJson("/api/v1/users/{$kasir->id}/activate")
            ->assertOk();

        $this->assertDatabaseHas('users', ['id' => $kasir->id, 'is_active' => true]);
    }

    // ── 13. Deaktivasi idempotent ─────────────────────────────────────────

    public function test_deaktivasi_akun_yang_sudah_nonaktif_idempotent(): void
    {
        $gudang = $this->gudang();
        $kasir = User::factory()->adminKasir()->inactive()->create();

        $this->actingAs($gudang, 'sanctum')
            ->postJson("/api/v1/users/{$kasir->id}/deactivate")
            ->assertOk()
            ->assertJsonPath('message', 'Akun sudah tidak aktif.');
    }

    // ── 14. Hard-delete ditolak ───────────────────────────────────────────

    public function test_hard_delete_akun_ditolak(): void
    {
        $gudang = $this->gudang();
        $kasir = $this->kasir();

        $this->actingAs($gudang, 'sanctum')
            ->deleteJson("/api/v1/users/{$kasir->id}")
            ->assertStatus(403);

        $this->assertDatabaseHas('users', ['id' => $kasir->id]);
    }

    // ── 15. Filter is_active bekerja ─────────────────────────────────────

    public function test_filter_is_active_bekerja(): void
    {
        $gudang = $this->gudang();
        User::factory()->adminKasir()->count(2)->create();
        User::factory()->adminKasir()->inactive()->count(3)->create();

        $this->actingAs($gudang, 'sanctum')
            ->getJson('/api/v1/users?is_active=false')
            ->assertOk()
            ->assertJsonCount(3, 'data');
    }

    // ── 16. Pagination bekerja ───────────────────────────────────────────

    public function test_pagination_pengguna_bekerja(): void
    {
        $gudang = $this->gudang();
        User::factory()->adminKasir()->count(20)->create();

        $response = $this->actingAs($gudang, 'sanctum')
            ->getJson('/api/v1/users?per_page=5')
            ->assertOk();

        $this->assertCount(5, $response->json('data'));
        // 1 gudang + 20 kasir = 21
        $this->assertSame(21, $response->json('meta.total'));
    }
}
