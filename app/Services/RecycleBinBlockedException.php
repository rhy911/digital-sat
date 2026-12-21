<?php

namespace App\Services;

use RuntimeException;

class RecycleBinBlockedException extends RuntimeException
{
    /**
     * @param  array<int, array{code?:string, type:string, count:int, action:string, items?:array<int, string>, resolvable?:bool, can_unlink?:bool, tab?:?string}>  $references
     */
    public function __construct(string $message, public readonly array $references)
    {
        parent::__construct($message);
    }
}
