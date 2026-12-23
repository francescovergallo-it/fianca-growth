<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * Il catalogo ha già bandi che sembrano lo stesso: decide una persona.
 */
class DuplicateGrantProgramException extends RuntimeException
{
    /**
     * @param  array<int, array<string, mixed>>  $duplicates
     */
    public function __construct(public readonly array $duplicates)
    {
        parent::__construct('Nel catalogo c\'è già: '.implode('; ', array_map(
            fn (array $d): string => '«'.$d['name'].'»'.($d['edition'] ? ' ('.$d['edition'].')' : '').' — '.$d['reason'],
            $duplicates
        )).'.');
    }
}
