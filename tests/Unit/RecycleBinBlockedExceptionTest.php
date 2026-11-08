<?php

namespace Tests\Unit;

use App\Services\RecycleBinBlockedException;
use PHPUnit\Framework\TestCase;

class RecycleBinBlockedExceptionTest extends TestCase
{
    public function test_exception_exposes_references_and_message(): void
    {
        $references = [
            ['type' => 'user_test', 'count' => 3, 'action' => 'delete attempts first'],
        ];

        $exception = new RecycleBinBlockedException('Deletion blocked by references', $references);

        $this->assertSame('Deletion blocked by references', $exception->getMessage());
        $this->assertSame($references, $exception->references);
    }
}
