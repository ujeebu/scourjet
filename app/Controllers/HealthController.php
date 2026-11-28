<?php

namespace App\Controllers;

class HealthController extends AppRestController
{
    public function index(): string
    {
        return $this->json(['status' => 'ok']);
    }
}
