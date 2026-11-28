<?php

namespace App\Test\Http;

use Taphra\Testing\HttpTestCase;

class HealthControllerTest extends HttpTestCase
{
    public function test_health_returns_ok(): void
    {
        $this->get('/health')->assertOk()->assertJsonPath('status', 'ok');
    }

    public function test_unknown_route_404(): void
    {
        $this->get('/no-such-route')->assertNotFound();
    }
}
