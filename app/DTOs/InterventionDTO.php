<?php

namespace App\DTOs;

class InterventionDTO
{
    public function __construct(
        public string $processCodes,
        public int $priorityLevel,
        public string $functionalArea,
        public string $areaCode,
        public ?string $operatorName,
        public string $title,
        public string $body,
        public ?string $rationale,
        public int $aiConfidence = 80,
    ) {}
}
