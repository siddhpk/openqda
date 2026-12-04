<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SecurityHeadersTest extends TestCase
{
    use RefreshDatabase;

    public function test_every_page_has_the_basic_security_headers(): void
    {
        config(['security.csp' => false]);
        $response = $this->get('/login');

        $response->assertHeader('X-Content-Type-Options', 'nosniff');
        $response->assertHeader('X-Frame-Options', 'SAMEORIGIN');
        $response->assertHeader('Referrer-Policy', 'same-origin');
        $this->assertStringContainsString('camera=()', $response->headers->get('Permissions-Policy'));
        $response->assertHeaderMissing('Content-Security-Policy');
    }

    public function test_the_policy_allows_only_scripts_with_this_requests_nonce(): void
    {
        config(['security.csp' => true]);
        $response = $this->get('/login');
        $policy = $response->headers->get('Content-Security-Policy');

        $this->assertNotNull($policy);
        $this->assertMatchesRegularExpression("/script-src 'self' 'nonce-([A-Za-z0-9+\\/=]+)'/", $policy);
        preg_match("/'nonce-([^']+)'/", $policy, $m);
        $this->assertStringNotContainsString("'unsafe-eval'", $policy);
        $this->assertStringContainsString("object-src 'none'", $policy);
        $this->assertStringContainsString("frame-ancestors 'self'", $policy);
        $this->assertStringContainsString('ws://localhost', $policy);

        // every script tag of the page carries the nonce (Ziggy's inline routes, Vite's modules)
        $html = $response->getContent();
        preg_match_all('/<script\b[^>]*>/i', $html, $tags);
        $this->assertNotEmpty($tags[0]);
        foreach ($tags[0] as $tag) {
            $this->assertStringContainsString('nonce="'.$m[1].'"', $tag);
        }
    }

    public function test_the_laptop_edition_turns_the_policy_on_by_default(): void
    {
        config(['security.csp' => null, 'desktop.enabled' => true]);
        $this->get('/login')->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->assertNotNull($this->get('/login')->headers->get('Content-Security-Policy'));

        config(['desktop.enabled' => false]);
        $this->get('/login')->assertHeaderMissing('Content-Security-Policy');
    }
}
