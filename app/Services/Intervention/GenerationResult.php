<?php

namespace App\Services\Intervention;

class GenerationResult
{
    /**
     * @param  list<string>  $areaProgress
     * @param  list<string>  $errors
     */
    public function __construct(
        public int $created = 0,
        public int $preserved = 0,
        public int $removed = 0,
        public array $countsByLevel = [1 => 0, 2 => 0, 3 => 0, 4 => 0],
        public array $areaProgress = [],
        public array $errors = [],
    ) {}
}
