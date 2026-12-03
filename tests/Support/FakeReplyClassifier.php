<?php

namespace Tests\Support;

use App\Services\Ml\Prediction;
use App\Services\Ml\ReplyClassifier;

/**
 * ML service stand-in for tests: returns a prepared prediction (or throws), records the texts it was given.
 */
class FakeReplyClassifier implements ReplyClassifier
{
    /** @var list<string> */
    public array $texts = [];

    public function __construct(public ?Prediction $prediction = null, public ?\Throwable $failure = null) {}

    public function classify(string $text): ?Prediction
    {
        $this->texts[] = $text;
        if ($this->failure !== null) {
            throw $this->failure;
        }

        return $this->prediction;
    }
}
