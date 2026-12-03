<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Resend, Postmark, AWS, and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    // Gmail, Groq, Mistral, Claude and Ollama are in config/stagepilot.php.

    /*
     * ML service that classifies company replies (ml/service, FastAPI). Empty URL: replies are not classified
     * and the app works as before. The prediction is an aid shown as a badge, never a status change.
     */
    'ml' => [
        'url' => env('ML_SERVICE_URL'),
        // sent as "Authorization: Bearer ..." when the service asks for one
        'token' => env('ML_SERVICE_TOKEN'),
        // under this probability, the badge says « À vérifier »
        // an empty or out-of-range value falls back to 0.35 (0 would hide every doubt, above 1 flag every reply)
        'review_threshold' => (static function (mixed $value): float {
            $threshold = is_numeric($value) ? (float) $value : 0.35;

            return $threshold > 0 && $threshold <= 1 ? $threshold : 0.35;
        })(env('ML_REVIEW_THRESHOLD')),
        // seconds: a slow service must not hold the queue (the job tries again later)
        'timeout' => (float) env('ML_SERVICE_TIMEOUT', 5),
    ],

];
