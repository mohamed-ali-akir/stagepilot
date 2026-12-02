<?php

namespace App\Services\Ml;

/**
 * No ML service configured (ML_SERVICE_URL empty): replies are not classified, the app works as before.
 */
class NullReplyClassifier implements ReplyClassifier
{
    public function classify(string $text): ?Prediction
    {
        return null;
    }
}
