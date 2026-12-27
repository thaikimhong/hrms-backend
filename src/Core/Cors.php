<?php

declare(strict_types=1);

namespace App\Core;

use App\Core\Validation\Patterns;
use InvalidArgumentException;

/**
 * Tells a browser which pages on other origins may read this API.
 *
 * CORS is enforced by the browser, not here: it protects a signed-in person from
 * other web pages, and does nothing against curl or a script. Authentication and
 * permissions are still what protect the data.
 *
 * It runs before routing, so that error responses carry the headers too and a
 * preflight, which never has a token, is answered without authentication.
 */
final class Cors
{
    /** Every method some route uses. A test compares this with the routes. */
    public const METHODS = 'GET, POST, PUT, DELETE';

    /** Request headers a page may set. */
    private const REQUEST_HEADERS = 'Authorization, Content-Type';

    /** Response headers a page may read, besides the basic ones. */
    private const EXPOSED_HEADERS = 'Retry-After';

    /** How long a browser may reuse a preflight answer. */
    private const MAX_AGE_SECONDS = 600;

    /** @var list<string> */
    private readonly array $origins;

    /**
     * @param string $allowedOrigins Comma-separated, e.g. "http://localhost:5173". Empty turns CORS off.
     * @throws InvalidArgumentException for anything but exact origins, "*" included
     */
    public function __construct(string $allowedOrigins)
    {
        $origins = array_values(array_filter(array_map(trim(...), explode(',', $allowedOrigins))));

        foreach ($origins as $origin) {
            if (preg_match(Patterns::ORIGIN, $origin) !== 1) {
                throw new InvalidArgumentException(
                    "CORS_ALLOWED_ORIGINS has an invalid origin: $origin. Use scheme://host or scheme://host:port.",
                );
            }
        }

        $this->origins = $origins;
    }

    /** An OPTIONS request a browser sends on its own, to ask before the real one. */
    public function isPreflight(Request $request): bool
    {
        return $request->method === 'OPTIONS'
            && $request->header('Access-Control-Request-Method') !== null
            && $this->allows($request);
    }

    /** @return array<string, string> Headers to add to whatever the response turns out to be */
    public function headers(Request $request): array
    {
        if ($this->origins === []) {
            return [];
        }

        // The answer depends on who asks, so a cache must not reuse it for another origin.
        $headers = ['Vary' => 'Origin'];

        if (!$this->allows($request)) {
            return $headers;
        }

        $headers['Access-Control-Allow-Origin'] = $request->header('Origin');

        return $headers + ($this->isPreflight($request) ? [
            'Access-Control-Allow-Methods' => self::METHODS,
            'Access-Control-Allow-Headers' => self::REQUEST_HEADERS,
            'Access-Control-Max-Age' => (string) self::MAX_AGE_SECONDS,
        ] : ['Access-Control-Expose-Headers' => self::EXPOSED_HEADERS]);
    }

    private function allows(Request $request): bool
    {
        // Exact comparison: no prefixes, suffixes or patterns to get wrong.
        return in_array($request->header('Origin'), $this->origins, true);
    }
}
