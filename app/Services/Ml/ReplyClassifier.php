<?php

namespace App\Services\Ml;

/**
 * Classifies the text of a company reply (strategy pattern, bound in AppServiceProvider):
 * the ML service over HTTP when ML_SERVICE_URL is set, nothing otherwise; tests use a fake.
 */
interface ReplyClassifier
{
    /**
     * @param  string  $text  subject, line break, body
     * @return Prediction|null null when no classifier is configured
     *
     * @throws ClassifierException when the service cannot be reached or answers something unexpected
     */
    public function classify(string $text): ?Prediction;
}
