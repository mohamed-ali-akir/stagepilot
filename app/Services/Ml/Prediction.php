<?php

namespace App\Services\Ml;

use App\Enums\ReplyCategory;

/**
 * One prediction of the ML service: the most likely category, its probability and the model that gave it.
 */
final readonly class Prediction
{
    public function __construct(
        public ReplyCategory $category,
        public float $probability,
        public string $modelVersion,
    ) {}

    /**
     * Reads the answer of POST /predict, strictly: an unknown category, a probability outside [0, 1] or a
     * missing model version is refused rather than stored.
     *
     * @throws ClassifierException
     */
    public static function fromResponse(mixed $data): self
    {
        if (! is_array($data)) {
            throw new ClassifierException('réponse du service de classement illisible (JSON attendu)');
        }

        $label = $data['label'] ?? null;
        $category = is_string($label) ? ReplyCategory::tryFrom($label) : null;
        if ($category === null) {
            throw new ClassifierException('catégorie inconnue renvoyée par le service de classement : '.mb_substr((string) json_encode($label), 0, 50));
        }

        $probability = $data['probability'] ?? null;
        if ((! is_int($probability) && ! is_float($probability)) || ! is_finite((float) $probability) || $probability < 0 || $probability > 1) {
            throw new ClassifierException('probabilité invalide renvoyée par le service de classement : '.mb_substr((string) json_encode($probability), 0, 50));
        }

        $version = $data['model_version'] ?? null;
        if (! is_string($version) || trim($version) === '' || mb_strlen($version) > 100) {
            throw new ClassifierException('version du modèle absente ou invalide dans la réponse du service de classement');
        }

        return new self($category, (float) $probability, $version);
    }
}
