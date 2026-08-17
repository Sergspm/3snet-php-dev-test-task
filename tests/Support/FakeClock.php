<?php

declare(strict_types=1);

namespace Tests\Support;

/**
 * Управляемые монотонные часы в секундах. Без них тест на длительности либо флакает,
 * либо не проверяет ничего.
 */
final class FakeClock
{
    public function __construct(public float $now = 0.0)
    {
    }

    public function advance(float $seconds): self
    {
        $this->now += $seconds;

        return $this;
    }

    public function __invoke(): float
    {
        return $this->now;
    }
}
