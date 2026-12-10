<?php

namespace APP\plugins\generic\vestnikDeadlines\classes;

use DateTimeImmutable;

class Clock
{
    public function __construct(private readonly ?DateTimeImmutable $fixedNow = null)
    {
    }

    public static function fromEnv(): self
    {
        $override = getenv('VESTNIK_DEADLINES_NOW');
        if (is_string($override) && $override !== '') {
            return new self(new DateTimeImmutable($override));
        }

        return new self(null);
    }

    public function now(): DateTimeImmutable
    {
        return $this->fixedNow ?? new DateTimeImmutable('now');
    }
}
