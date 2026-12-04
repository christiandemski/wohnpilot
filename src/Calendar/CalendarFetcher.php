<?php

declare(strict_types=1);

namespace Wohnpilot\Calendar;

use GuzzleHttp\Client;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\Psr7\Uri;
use GuzzleHttp\Psr7\UriResolver;
use GuzzleHttp\RequestOptions;
use RuntimeException;

/**
 * Loads a calendar from the internet, e.g. the municipal waste calendar.
 * Only public http(s) addresses: hosts that resolve to private or local
 * networks (IPv4 and IPv6) are refused, so the server cannot be used to
 * look inside them. The connection goes to exactly the address that was
 * checked, so a second DNS answer cannot swap in an internal one; redirects
 * are followed by hand and checked the same way.
 */
final class CalendarFetcher
{
    public const MAX_BYTES = 2 * 1024 * 1024;
    private const MAX_REDIRECTS = 3;
    /** Carrier-grade NAT, not covered by PHP's private and reserved ranges */
    private const SHARED_RANGE = ['100.64.0.0', 10];

    /** @param \Closure(string): list<string>|null $resolve host → IP addresses, replaceable in tests */
    public function __construct(
        private readonly ClientInterface $http = new Client([RequestOptions::TIMEOUT => 10, RequestOptions::CONNECT_TIMEOUT => 5]),
        private readonly ?\Closure $resolve = null,
    ) {
    }

    /** @throws RuntimeException with a short reason the app can show */
    public function fetch(string $url): string
    {
        for ($hops = 0; ; $hops++) {
            $uri = new Uri($url);
            $scheme = strtolower($uri->getScheme());
            $host = trim($uri->getHost(), '[]');
            if (!in_array($scheme, ['http', 'https'], true) || $host === '') {
                throw new RuntimeException('url');
            }
            $ip = $this->publicAddress($host);
            $port = $uri->getPort() ?? ($scheme === 'https' ? 443 : 80);
            try {
                $response = $this->http->request('GET', $uri, [
                    RequestOptions::HEADERS => ['Accept' => 'text/calendar, */*;q=0.5', 'User-Agent' => 'Wohnpilot'],
                    RequestOptions::ALLOW_REDIRECTS => false,
                    RequestOptions::HTTP_ERRORS => false,
                    // Connect to the checked address; TLS still checks the certificate for $host
                    'curl' => [CURLOPT_RESOLVE => ["$host:$port:" . (str_contains($ip, ':') ? "[$ip]" : $ip)]],
                ]);
            } catch (GuzzleException) {
                throw new RuntimeException('unreachable');
            }
            $status = $response->getStatusCode();
            if (in_array($status, [301, 302, 303, 307, 308], true) && $response->getHeaderLine('Location') !== '') {
                if ($hops >= self::MAX_REDIRECTS) {
                    throw new RuntimeException('unreachable');
                }
                $url = (string) UriResolver::resolve($uri, new Uri($response->getHeaderLine('Location')));
                continue;
            }
            if ($status !== 200) {
                throw new RuntimeException('http_' . $status);
            }
            $body = $response->getBody()->read(self::MAX_BYTES + 1);
            if (strlen($body) > self::MAX_BYTES) {
                throw new RuntimeException('too_large');
            }
            if (!str_contains($body, 'BEGIN:VCALENDAR')) {
                throw new RuntimeException('not_a_calendar');
            }
            return $body;
        }
    }

    /** The address to connect to, if every address of $host is public */
    private function publicAddress(string $host): string
    {
        $addresses = $this->resolve === null ? self::lookup($host) : ($this->resolve)($host);
        if ($addresses === []) {
            throw new RuntimeException('unreachable');
        }
        foreach ($addresses as $ip) {
            if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false || self::isShared($ip)) {
                throw new RuntimeException('private_address');
            }
        }
        // IPv4 first: not every webspace can connect over IPv6
        $ipv4 = array_filter($addresses, static fn (string $ip): bool => !str_contains($ip, ':'));
        return $ipv4 !== [] ? reset($ipv4) : $addresses[0];
    }

    /** @return list<string> IPv4 and IPv6 addresses of $host (or $host itself if it is one) */
    private static function lookup(string $host): array
    {
        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return [$host];
        }
        $records = @dns_get_record($host, DNS_A | DNS_AAAA) ?: [];
        return array_values(array_filter(array_map(static fn (array $r): ?string => $r['ip'] ?? $r['ipv6'] ?? null, $records)));
    }

    private static function isShared(string $ip): bool
    {
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false) {
            return false;
        }
        [$network, $bits] = self::SHARED_RANGE;
        $mask = -1 << (32 - $bits);
        return (ip2long($ip) & $mask) === (ip2long($network) & $mask);
    }
}
