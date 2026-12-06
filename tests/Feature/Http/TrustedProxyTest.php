<?php

namespace Tests\Feature\Http;

use Illuminate\Foundation\Testing\RefreshDatabase;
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
}
