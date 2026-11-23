<?php

namespace App\Enums;

/**
 * Phase of a narration job as reported by the Livliv narration module.
 * Mapped from the module's own status vocabulary by HttpNarrationGateway.
 */
enum NarrationPhase: string
{
    case Pending = 'pending';
    case Generating = 'generating';
    case Completed = 'completed';
    case Failed = 'failed';
    case Unknown = 'unknown';
}
