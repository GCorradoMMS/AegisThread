<?php

declare(strict_types=1);

namespace AegisThread\Tests\Support\Fakes;

use AegisThread\Application\Ingestion\IdGenerator;

final class SequentialIdGenerator implements IdGenerator
{
    private int $next = 0;

    public function generate(): string
    {
        ++$this->next;

        return \sprintf('%08d-0000-0000-0000-000000000000', $this->next);
    }
}
