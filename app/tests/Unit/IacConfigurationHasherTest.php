<?php

namespace Tests\Unit;

use App\Services\IacConfigurationHasher;
use PHPUnit\Framework\TestCase;

class IacConfigurationHasherTest extends TestCase
{
    public function test_object_key_order_does_not_change_hash(): void
    {
        $hasher = new IacConfigurationHasher;
        $this->assertSame(
            $hasher->hash(['provider' => 'gcp', 'inputs' => ['region' => 'europe-west2', 'size' => 2]]),
            $hasher->hash(['inputs' => ['size' => 2, 'region' => 'europe-west2'], 'provider' => 'gcp']),
        );
    }
}
