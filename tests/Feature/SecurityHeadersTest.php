<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class SecurityHeadersTest extends TestCase
{
    public function test_content_security_policy_is_report_only(): void
    {
        $response = $this->get('/up')->assertOk();

        $policy = $response->headers->get('Content-Security-Policy-Report-Only');

        $this->assertNotNull($policy);
        $this->assertStringContainsString("object-src 'none'", $policy);
        $this->assertStringContainsString("frame-ancestors 'self'", $policy);
        $this->assertMatchesRegularExpression("/(?:^|; )script-src [^;]*\\bwww\\.gstatic\\.com(?: |;|$)/", $policy);
        $this->assertStringNotContainsString("'unsafe-eval'", $policy);
        $this->assertFalse($response->headers->has('Content-Security-Policy'));
    }

    public function test_remote_preview_routes_are_disabled_without_making_outbound_requests(): void
    {
        Http::fake();

        foreach (['/ui-responsiveness', '/ui-responsiveness/proxy', '/ui-responsiveness/proxy-asset'] as $path) {
            $this->get($path.'?url='.urlencode('http://127.0.0.1/private'))->assertStatus(410);
        }

        Http::assertNothingSent();
    }
}
