<?php

namespace App\Services\Ml;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;

/**
 * The FastAPI service of ml/service: POST {url}/predict {"text": "..."}, with a short timeout so that a slow
 * service never holds the queue. The token, when set, is sent as "Authorization: Bearer ...".
 */
class HttpReplyClassifier implements ReplyClassifier
{
    public function __construct(private string $url, private ?string $token = null, private float $timeout = 5) {}

    /**
     * The token and the replies (personal data) only travel encrypted: https, or plain http to this computer
     * (`make serve`, the CI). Any other address is refused before a request is made, token or not.
     */
    public static function acceptsUrl(string $url): bool
    {
        $parts = parse_url(trim($url));
        if (! is_array($parts) || ! isset($parts['scheme'], $parts['host'])) {
            return false;
        }
        $scheme = strtolower($parts['scheme']);
        $host = strtolower(trim($parts['host'], '[]'));

        return $scheme === 'https' || ($scheme === 'http' && in_array($host, ['localhost', '127.0.0.1', '::1'], true));
    }

    public function classify(string $text): Prediction
    {
        if (! self::acceptsUrl($this->url)) {
            throw new ClassifierException('adresse du service de classement refusée : https obligatoire hors de cet ordinateur');
        }

        $request = Http::acceptJson()->asJson()->timeout($this->timeout)->connectTimeout(min($this->timeout, 3));
        if ($this->token !== null && $this->token !== '') {
            $request = $request->withToken($this->token);
        }

        try {
            $response = $request->post(rtrim($this->url, '/').'/predict', ['text' => $text])->throw();
        } catch (ConnectionException $e) {
            throw new ClassifierException('service de classement injoignable ou trop lent ('.$this->timeout.' s)', previous: $e);
        } catch (RequestException $e) {
            throw new ClassifierException('erreur '.$e->response->status().' du service de classement', previous: $e);
        }

        return Prediction::fromResponse($response->json());
    }
}
