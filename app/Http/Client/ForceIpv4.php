<?php

declare(strict_types=1);

namespace App\Http\Client;

use Closure;
use GuzzleHttp\Promise\PromiseInterface;
use Psr\Http\Message\RequestInterface;

/**
 * Sends the calls to some hosts over IPv4 only. Google places the IPv6
 * address of the server in a country where the Gemini API is not offered
 * ("User location is not supported"), while its IPv4 address is fine.
 */
class ForceIpv4
{
    /**
     * A middleware for the HTTP client that resolves the configured hosts to
     * their IPv4 addresses, also for the calls sent in a pool.
     */
    public static function middleware(): Closure
    {
        return fn (callable $handler) => function (RequestInterface $request, array $options) use ($handler): PromiseInterface {
            if (in_array(strtolower($request->getUri()->getHost()), self::hosts(), true)) {
                $options['force_ip_resolve'] = 'v4';
            }

            return $handler($request, $options);
        };
    }

    /**
     * @return list<string>
     */
    private static function hosts(): array
    {
        return array_values(array_filter(array_map(
            fn (string $host) => strtolower(trim($host)),
            explode(',', (string) config('services.ipv4_only_hosts')),
        )));
    }
}
