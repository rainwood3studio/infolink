<?php

namespace App\Domain\Infra\Health;

use RuntimeException;

/**
 * Thrown by {@see ServerHealthCollector::collect()} when at least one SSM target failed; carries the stats of the
 * targets that did succeed so the runner can still record them.
 */
class PartialCollectionFailure extends RuntimeException
{
    /**
     * @param  array<string, int>  $stats
     */
    public function __construct(string $message, public readonly array $stats)
    {
        parent::__construct($message);
    }
}
