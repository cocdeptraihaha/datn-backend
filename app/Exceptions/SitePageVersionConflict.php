<?php

namespace App\Exceptions;

use RuntimeException;

class SitePageVersionConflict extends RuntimeException
{
    public function __construct(public readonly int $currentVersion)
    {
        parent::__construct('The site page draft has changed since it was loaded.');
    }
}
