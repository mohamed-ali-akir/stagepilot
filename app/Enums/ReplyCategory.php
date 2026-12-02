<?php

namespace App\Enums;

/**
 * What a company reply says, as predicted by the ML service (or corrected by the student).
 * Same classes, in the same order, as the model (ml/SPEC.md). Bounces are never classified.
 */
enum ReplyCategory: string
{
    case Interview = 'entretien';
    case Positive = 'positive';
    case Refusal = 'refus';
    case AutoReply = 'auto_reply';
    case Other = 'autre';

    public function label(): string
    {
        return match ($this) {
            self::Interview => 'Entretien',
            self::Positive => 'Intérêt',
            self::Refusal => 'Refus',
            self::AutoReply => 'Réponse automatique',
            self::Other => 'Autre',
        };
    }

    /** Flux badge color, consistent with ApplicationStatus::color(). */
    public function color(): string
    {
        return match ($this) {
            self::Interview, self::Positive => 'lime',
            self::Refusal => 'red',
            self::AutoReply => 'zinc',
            self::Other => 'sky',
        };
    }
}
