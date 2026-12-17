<?php

namespace App\Services\Search;

use App\Exceptions\ExternalApiException;
use Illuminate\Support\Facades\RateLimiter;

class ProviderRateLimiter
{
    private const OPEN_FACTS_PROVIDERS = [
        'openbeautyfacts',
        'openfoodfacts',
        'openproductsfacts',
    ];

    /**
     * Consume one outbound request slot for the provider group.
     *
     * @throws ExternalApiException when the local outbound rate limit is reached
     */
    public function hit(string $provider): void
    {
        $group = in_array($provider, self::OPEN_FACTS_PROVIDERS, true) ? 'openfacts' : $provider;

        $limit = match ($group) {
            'openfacts' => (int) config('snapcode.rate_limits.openfacts_per_minute', 15),
            'serper' => (int) config('snapcode.rate_limits.serper_per_minute', 60),
            'gemini' => (int) config('snapcode.rate_limits.gemini_per_minute', 15),
            default => 0,
        };

        if ($limit <= 0) {
            return;
        }

        $key = 'outbound-rate:'.$group;

        if (! RateLimiter::attempt($key, $limit, fn () => true, 60)) {
            $retryAfter = RateLimiter::availableIn($key);

            throw new ExternalApiException(
                sprintf('Local outbound rate limit reached for %s. Retry in %d seconds.', $group, $retryAfter),
                $provider,
                ExternalApiException::TYPE_LOCAL_RATE_LIMIT,
                429,
                $retryAfter,
                0
            );
        }
    }
}
