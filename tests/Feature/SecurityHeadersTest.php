<?php

namespace Tests\Feature;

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
}
