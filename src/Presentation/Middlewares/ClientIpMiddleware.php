<?php

declare(strict_types=1);

namespace Presentation\Middlewares;

use InvalidArgumentException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

final class ClientIpMiddleware implements MiddlewareInterface
{
    /**
     * @var string[] The trusted proxy headers
     */
    private array $proxyHeaders = [
        'Forwarded',
        'Forwarded-For',
        'X-Forwarded',
        'X-Forwarded-For',
        'X-Cluster-Client-Ip',
        'Client-Ip',
    ];

    /**
     * @var string[] The trusted proxy ips
     */
    private array $proxyIps;

    /**
     * @param null|string[] $trustedProxyIps Exact IPs or IPv4/IPv6 CIDRs.
     */
    public function __construct(?array $trustedProxyIps = null)
    {
        if ($trustedProxyIps === null) {
            $configured = (string) env('TRUSTED_PROXY_IPS', '');
            $trustedProxyIps = explode(',', $configured);
        }

        $this->proxyIps = [];
        foreach ($trustedProxyIps as $proxyIp) {
            $proxyIp = trim($proxyIp);
            if ($proxyIp === '') {
                continue;
            }

            if (!self::isValidProxyNetwork($proxyIp)) {
                throw new InvalidArgumentException(
                    'TRUSTED_PROXY_IPS contains an invalid IP or CIDR.'
                );
            }

            $this->proxyIps[] = $proxyIp;
        }
    }

    /**
     * Process a server request and return a response.
     */
    public function process(
        ServerRequestInterface $request,
        RequestHandlerInterface $handler
    ): ResponseInterface {
        $ip = $this->getIp($request);
        $request = $request->withAttribute(self::class, $ip);

        return $handler->handle($request);
    }

    /**
     * Detect and return the ip.
     */
    private function getIp(ServerRequestInterface $request): ?string
    {
        $localIp = $this->getLocalIp($request);

        // Forwarding headers are attacker-controlled unless the direct peer is
        // an explicitly trusted reverse proxy. With no allowlist configured,
        // always use REMOTE_ADDR.
        if ($localIp === null || !$this->isInProxiedIps($localIp)) {
            return $localIp;
        }

        $proxiedIp = $this->getProxiedIp($request);

        if (!empty($proxiedIp)) {
            // Found IP address via proxy-defined headers.
            return $proxiedIp;
        }

        return $localIp;
    }

    /**
     * Checks if the given ip address is in the list of proxied ips provided
     */
    private function isInProxiedIps(string $ip): bool
    {
        foreach ($this->proxyIps as $proxyIp) {
            if ($ip === $proxyIp || self::isInCIDR($ip, $proxyIp)) {
                return true;
            }
        }

        return false;
    }

    private static function isInCIDR(string $ip, string $cidr): bool
    {
        $tokens = explode('/', $cidr);
        if (
            count($tokens) !== 2
            || !self::isValid($ip)
            || !self::isValid($tokens[0])
            || filter_var($tokens[1], FILTER_VALIDATE_INT) === false
        ) {
            return false;
        }

        $address = inet_pton($ip);
        $network = inet_pton($tokens[0]);
        if (
            $address === false
            || $network === false
            || strlen($address) !== strlen($network)
        ) {
            return false;
        }

        $prefix = (int) $tokens[1];
        $maximum = strlen($address) * 8;
        if ($prefix < 0 || $prefix > $maximum) {
            return false;
        }

        $wholeBytes = intdiv($prefix, 8);
        if (
            $wholeBytes > 0
            && substr($address, 0, $wholeBytes) !== substr($network, 0, $wholeBytes)
        ) {
            return false;
        }

        $remainingBits = $prefix % 8;
        if ($remainingBits === 0) {
            return true;
        }

        $mask = (0xff << (8 - $remainingBits)) & 0xff;
        return (ord($address[$wholeBytes]) & $mask)
            === (ord($network[$wholeBytes]) & $mask);
    }

    /**
     * Returns the first valid proxied IP found.
     */
    private function getProxiedIp(ServerRequestInterface $request): ?string
    {
        foreach ($this->proxyHeaders as $name) {
            if ($request->hasHeader($name)) {
                if (substr($name, -9) === 'Forwarded') {
                    $ip = $this->getForwardedHeaderIp($request->getHeaderLine($name));
                } else {
                    $ip = $this->getHeaderIp($request->getHeaderLine($name));
                }

                if ($ip !== null) {
                    return $ip;
                }
            }
        }

        return null;
    }

    /**
     * Returns the remote address of the request, if valid.
     */
    private function getLocalIp(ServerRequestInterface $request): ?string
    {
        $server = $request->getServerParams();
        $ip = trim($server['REMOTE_ADDR'] ?? '', '[]');

        return self::isValid($ip) ? $ip : null;
    }

    /**
     * Returns the first valid ip found in the Forwarded or X-Forwarded header.
     */
    private function getForwardedHeaderIp(string $header): ?string
    {
        foreach (array_reverse(array_map('trim', explode(',', strtolower($header)))) as $values) {
            foreach (array_reverse(array_map('trim', explode(';', $values))) as $directive) {
                if (strpos($directive, 'for=') !== 0) {
                    continue;
                }

                $ip = trim(substr($directive, 4));

                if (self::isValid($ip) && !$this->isInProxiedIps($ip)) {
                    return $ip;
                }
            }
        }

        return null;
    }

    /**
     * Returns the first valid ip found in the header.
     */
    private function getHeaderIp(string $header): ?string
    {
        foreach (array_reverse(array_map('trim', explode(',', $header))) as $ip) {
            if (self::isValid($ip) && !$this->isInProxiedIps($ip)) {
                return $ip;
            }
        }

        return null;
    }

    /**
     * Check that a given string is a valid IP address.
     */
    private static function isValid(string $ip): bool
    {
        return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 | FILTER_FLAG_IPV6) !== false;
    }

    private static function isValidProxyNetwork(string $network): bool
    {
        if (!str_contains($network, '/')) {
            return self::isValid($network);
        }

        [$address, $prefix] = array_pad(explode('/', $network, 2), 2, '');
        if (!self::isValid($address) || !ctype_digit($prefix)) {
            return false;
        }

        $binary = inet_pton($address);
        return $binary !== false && (int) $prefix <= strlen($binary) * 8;
    }
}
