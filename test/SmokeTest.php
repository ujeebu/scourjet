<?php
namespace App\Test;

use PHPUnit\Framework\TestCase;

class SmokeTest extends TestCase
{
    public function test_framework_classes_are_autoloadable(): void
    {
        $this->assertTrue(class_exists(\Taphra\Ai\AI::class));
        $this->assertTrue(class_exists(\Taphra\DataStore::class));
    }
}
