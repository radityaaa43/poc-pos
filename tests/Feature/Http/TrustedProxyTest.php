<?php

namespace Tests\Feature\Http;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Http\Request;
use Tests\TestCase;

class TrustedProxyTest extends TestCase
{
    use RefreshDatabase;

    public function test_links_use_https_when_the_proxy_ended_tls(): void
    {
        $response = $this->get('/dashboard', [
            'X-Forwarded-Proto' => 'https',
            'X-Forwarded-Host' => 'pos.example.com',
            'X-Forwarded-Port' => '443',
        ]);

        $response->assertRedirect();
        $this->assertStringStartsWith('https://pos.example.com/', $response->headers->get('Location'));
    }

    public function test_a_client_cannot_choose_its_ip_through_x_forwarded_for(): void
    {
        // The proxy (a private address) appends the address it saw; the client prepended a fake one.
        $request = Request::create('/', 'GET', server: [
            'REMOTE_ADDR' => '10.0.0.5',
            'HTTP_X_FORWARDED_FOR' => '1.2.3.4, 203.0.113.9',
        ]);

        app(TrustProxies::class)->handle($request, fn () => response(''));

        $this->assertSame('203.0.113.9', $request->ip());
    }
}
