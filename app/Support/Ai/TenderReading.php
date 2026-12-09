<?php

namespace App\Support\Ai;

use App\Support\Requirements\FoundRequirement;

/**
 * What Claude read in one tender document (docs/ai-plan.md, jobs 1 and 2).
 */
final readonly class TenderReading
{
    /**
     * @param  list<array{requirement: FoundRequirement, confidence: int, reason: string}>  $requirements
     * @param  array<string, mixed>  $summary  Saved on the document as `ai_reading`
     */
    public function __construct(
        public array $requirements,
        public array $summary,
    ) {}
}
