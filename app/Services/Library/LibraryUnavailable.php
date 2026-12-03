<?php

namespace App\Services\Library;

use RuntimeException;

/** A Media Library source could not answer: reason is limit (daily quota), key (bad key) or network. */
class LibraryUnavailable extends RuntimeException
{
    public function __construct(public readonly string $reason)
    {
        parent::__construct('Media Library source unavailable: '.$reason);
    }
}
