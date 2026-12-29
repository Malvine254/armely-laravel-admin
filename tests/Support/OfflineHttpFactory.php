<?php

namespace Tests\Support;

use Illuminate\Http\Client\Factory;
use RuntimeException;

final class OfflineHttpFactory extends Factory
{
    protected function newPendingRequest()
    {
        return parent::newPendingRequest()->setHandler(static function (): never {
            throw new RuntimeException('Unexpected outbound HTTP request during a test.');
        });
    }
}
