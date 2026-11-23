<?php

namespace App\Enums;

enum PipelineStep: string
{
    case Intake = 'intake';
    case GenerateScript = 'generate_script';
    case ValidateScript = 'validate_script';
    case Review = 'review';
    case SubmitNarration = 'submit_narration';
    case AwaitNarration = 'await_narration';
    case RegisterAssets = 'register_assets';
    case Complete = 'complete';

    public function label(): string
    {
        return match ($this) {
            self::Intake => 'Detect source record',
            self::GenerateScript => 'Generate editorial script',
            self::ValidateScript => 'Apply validation rules',
            self::Review => 'Manual review',
            self::SubmitNarration => 'Submit narration',
            self::AwaitNarration => 'Generate audio',
            self::RegisterAssets => 'Register narration assets',
            self::Complete => 'Pipeline completed',
        };
    }
}
