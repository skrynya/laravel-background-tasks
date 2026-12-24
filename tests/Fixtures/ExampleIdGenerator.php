<?php

namespace Tests\Fixtures;

use Skrynya\Laravel\IdGenerator\Contracts\IdGenerator;

final class ExampleIdGenerator implements IdGenerator
{
    private int $value = 900000000000000;

    public function next(): int
    {
        return ++$this->value;
    }
}
