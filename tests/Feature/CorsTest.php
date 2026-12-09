<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * CORS configuration tests — 5 scenarios.
 *
 * Verifies that the HandleCors middleware correctly processes
 * OPTIONS preflight requests and sets response headers for
 * allowed and disallowed origins.
 *
 * Origin under test:
 *   Allowed  — http://localhost:5173 (React/Vite default)
 *   Allowed  — http://localhost:3000 (React CRA default)
 *   Allowed  — tauri://localhost     (Tauri desktop)
 *   Rejected — https://evil.example.com (not in allowed list)
 */
class CorsTest extends TestCase
{
    use RefreshDatabase;

    // ── 1. Preflight dari origin React (Vite) diterima ───────────────────

    public function test_preflight_dari_react_vite_diterima(): void
    {
        $response = $this->options('/api/v1/auth/login', [], [
            'Origin' => 'http://localhost:5173',
            'Access-Control-Request-Method' => 'POST',
        ]);

        $response->assertStatus(204);
        $this->assertSame(
            'http://localhost:5173',
            $response->headers->get('Access-Control-Allow-Origin')
        );
    }

    // ── 2. Preflight dari origin Tauri diterima ──────────────────────────

    public function test_preflight_dari_tauri_diterima(): void
    {
        $response = $this->options('/api/v1/auth/login', [], [
            'Origin' => 'tauri://localhost',
            'Access-Control-Request-Method' => 'POST',
        ]);

        $response->assertStatus(204);
        $this->assertSame(
            'tauri://localhost',
            $response->headers->get('Access-Control-Allow-Origin')
        );
    }

    // ── 3. Preflight dari origin React CRA diterima ──────────────────────

    public function test_preflight_dari_react_cra_diterima(): void
    {
        $response = $this->options('/api/v1/auth/login', [], [
            'Origin' => 'http://localhost:3000',
            'Access-Control-Request-Method' => 'POST',
        ]);

        $response->assertStatus(204);
        $this->assertSame(
            'http://localhost:3000',
            $response->headers->get('Access-Control-Allow-Origin')
        );
    }

    // ── 4. Origin tidak diizinkan tidak mendapat CORS header ─────────────

    public function test_origin_tidak_diizinkan_tidak_mendapat_cors_header(): void
    {
        $response = $this->options('/api/v1/auth/login', [], [
            'Origin' => 'https://evil.example.com',
            'Access-Control-Request-Method' => 'POST',
        ]);

        $this->assertNotSame(
            'https://evil.example.com',
            $response->headers->get('Access-Control-Allow-Origin', '')
        );
    }

    // ── 5. Response actual request menyertakan CORS header ───────────────

    public function test_actual_request_menyertakan_cors_header(): void
    {
        $response = $this->postJson('/api/v1/auth/login', [
            'username' => 'tidak_ada',
            'password' => 'salah',
        ], [
            'Origin' => 'http://localhost:5173',
        ]);

        // Meskipun login gagal (422), CORS header harus ada
        $response->assertStatus(422);
        $this->assertSame(
            'http://localhost:5173',
            $response->headers->get('Access-Control-Allow-Origin')
        );
    }
}
