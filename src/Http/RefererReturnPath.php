<?php

declare(strict_types=1);

namespace App\Http;

/**
 * Turns the Referer of a request into a safe local redirect target (no open redirect).
 *
 * The Referer is honoured only when its host name equals the host the request was sent to
 * (Host, or X-Forwarded-Host behind a proxy; compared without the port, because a proxy may drop it).
 * Only its path + query are returned, always starting with a single "/" (never "//" or "/\",
 * which browsers treat as another host). Anything else gives the fallback "/".
 */
final class RefererReturnPath
{
    public const FALLBACK = '/';

    public function resolve(Request $request): string
    {
        $referer = $request->getHeader('Referer');
        if ($referer === null || $referer === '' || preg_match('/[\x00-\x20\x7F\\\\]/', $referer) === 1) {
            return self::FALLBACK;
        }

        $parts = parse_url($referer);
        if ($parts === false || !isset($parts['host']) || !in_array(strtolower($parts['scheme'] ?? ''), ['http', 'https'], true)) {
            return self::FALLBACK;
        }

        if (!in_array(strtolower($parts['host']), $this->requestHosts($request), true)) {
            return self::FALLBACK;
        }

        $path = $parts['path'] ?? '/';
        if (!str_starts_with($path, '/') || str_starts_with($path, '//')) {
            return self::FALLBACK;
        }

        return $path . (isset($parts['query']) ? '?' . $parts['query'] : '');
    }

    /** @return list<string> lower-case host names (without port) this request was addressed to */
    private function requestHosts(Request $request): array
    {
        $hosts = [];
        foreach ([$request->getHeader('Host'), $request->getHeader('X-Forwarded-Host')] as $header) {
            if ($header === null || trim($header) === '') {
                continue;
            }
            // X-Forwarded-Host may list several proxies; the first one is the host the browser used.
            $first = trim(explode(',', $header)[0]);
            $host = parse_url('http://' . $first, PHP_URL_HOST);
            if (is_string($host) && $host !== '') {
                $hosts[] = strtolower($host);
            }
        }

        return $hosts;
    }
}
