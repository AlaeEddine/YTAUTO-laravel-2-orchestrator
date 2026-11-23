<?php

namespace App\Enums;

enum PipelineStatus: string
{
    case Pending = 'new';
    case GeneratingScript = 'generating_script';
    case ValidatingScript = 'validating_script';
    case AwaitingReview = 'awaiting_review';
    case SubmittingNarration = 'submitting_narration';
    case GeneratingNarration = 'generating_narration';
    case RegisteringAssets = 'registering_assets';
    case Completed = 'completed';
    case Failed = 'failed';
    case Cancelled = 'cancelled';

    public function label(): string
    {
        return match ($this) {
            self::Pending => 'New',
            self::GeneratingScript => 'Generating script',
            self::ValidatingScript => 'Validating script',
            self::AwaitingReview => 'Awaiting review',
            self::SubmittingNarration => 'Submitting narration',
            self::GeneratingNarration => 'Generating narration',
            self::RegisteringAssets => 'Registering assets',
            self::Completed => 'Completed',
            self::Failed => 'Failed',
            self::Cancelled => 'Cancelled',
        };
    }

    public function cssClass(): string
    {
        return match ($this) {
            self::Pending => 'pill--neutral',
            self::GeneratingScript, self::ValidatingScript, self::SubmittingNarration, self::GeneratingNarration, self::RegisteringAssets => 'pill--processing',
            self::AwaitingReview => 'pill--review',
            self::Completed => 'pill--done',
            self::Failed => 'pill--fail',
            self::Cancelled => 'pill--cancelled',
        };
    }

    public function isTerminal(): bool
    {
        return in_array($this, [self::Completed, self::Failed, self::Cancelled], true);
    }

    public function isBusy(): bool
    {
        return in_array($this, [
            self::GeneratingScript,
            self::ValidatingScript,
            self::SubmittingNarration,
            self::GeneratingNarration,
            self::RegisteringAssets,
        ], true);
    }

    public static function busyStatuses(): array
    {
        $busy = [];

        foreach (self::cases() as $case) {
            if ($case->isBusy()) {
                $busy[] = $case->value;
            }
        }

        return $busy;
    }
}
