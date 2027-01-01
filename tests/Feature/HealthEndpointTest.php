<?php

namespace Tests\Feature;

use App\Models\ApiRequestLog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class HealthEndpointTest extends TestCase
{
    use RefreshDatabase;

    public function test_api_health_responds_ok_with_no_store_headers_for_mobile_and_wifi_probes(): void
    {
        $res = $this->getJson('/api/health');

        $res->assertOk()
            ->assertJson([
                'ok'     => true,
                'status' => 'ok',
            ]);

        $cacheControl = strtolower((string) $res->headers->get('Cache-Control'));
        $this->assertStringContainsString('no-store', $cacheControl);

        // HEAD requests also succeed cleanly
        $this->head('/api/health')->assertOk();

        // Health probes must not pollute developer telemetry logs
        $this->assertSame(0, ApiRequestLog::where('endpoint', '/api/health')->count());
    }

    public function test_api_health_is_exempt_from_global_ip_flood_protection_on_shared_carrier_ips(): void
    {
        config(['ratelimit.global_per_minute' => 2]);

        for ($i = 0; $i < 5; $i++) {
            $this->getJson('/api/health')->assertOk();
        }
    }
}
