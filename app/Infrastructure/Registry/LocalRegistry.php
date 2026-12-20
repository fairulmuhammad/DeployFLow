<?php

declare(strict_types=1);

namespace App\Infrastructure\Registry;

use App\Infrastructure\Registry\Exceptions\RegistryAuthFailed;
use App\Infrastructure\Registry\Exceptions\RegistryUnavailable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Local/private registry (registry:2 in dev) verification via the Docker
 * Registry HTTP API v2 manifest endpoint. Basic auth is sent only when
 * username/password are configured (deployflow.registry).
 *
 * Scheme (deployflow.registry.scheme / REGISTRY_SCHEME): an explicit
 * http/https value wins; an invalid non-empty value fails safe to
 * https. When unset, derivation allows http only for localhost,
 * *.local, *.test, *.internal, and loopback/private IP literals —
 * ports (e.g. :5000) and public IPs never imply http. Redirects are
 * disabled; a 3xx response is RegistryUnavailable.
 */
final class LocalRegistry implements RegistryGateway
{
    /** @var list<string> */
    private array $allowedHosts;

    /**
     * @param  list<string>|null  $allowedHosts
     */
    public function __construct(
        private readonly ?string $username = null,
        private readonly ?string $password = null,
        ?array $allowedHosts = null,
        private readonly ?string $scheme = null,
    ) {
        $this->allowedHosts = $allowedHosts ?? self::configStringList('deployflow.registry.allowed_hosts');
    }

    public function resolveDigest(string $imageReference): ?string
    {
        $parsed = RegistryReference::parse($imageReference, $this->allowedHosts);

        $scheme = $this->resolveScheme($parsed->host);
        $url = $scheme.'://'.$parsed->host.'/v2/'.$parsed->repository.'/manifests/'.$parsed->reference();

        $request = Http::timeout(10)
            ->withOptions(['allow_redirects' => false])
            ->acceptJson()
            ->withHeaders([
                'Accept' => 'application/vnd.oci.image.manifest.v1+json, application/vnd.docker.distribution.manifest.v2+json, application/vnd.docker.distribution.manifest.list.v2+json, application/vnd.oci.image.index.v1+json',
            ]);

        $username = $this->username ?? self::configNullableString('deployflow.registry.username');
        $password = $this->password ?? self::configNullableString('deployflow.registry.password');

        if ($username !== null && $username !== '' && $password !== null && $password !== '') {
            $request = $request->withBasicAuth($username, $password);
        }

        try {
            $response = $request->get($url);
        } catch (ConnectionException $exception) {
            throw new RegistryUnavailable('Registry is unavailable.', $exception);
        } catch (Throwable $exception) {
            throw new RegistryUnavailable('Registry is unavailable.', $exception);
        }

        return self::digestFromResponse($response);
    }

    /**
     * Configured scheme wins when it is http/https; an invalid
     * non-empty configured value fails safe to https; unset derives.
     */
    private function resolveScheme(string $host): string
    {
        $configured = $this->scheme;

        if ($configured === null) {
            $value = config('deployflow.registry.scheme');
            $configured = is_string($value) && trim($value) !== '' ? trim($value) : null;
        }

        if ($configured !== null) {
            $normalized = strtolower(trim($configured));

            return in_array($normalized, ['http', 'https'], true) ? $normalized : 'https';
        }

        return self::schemeForHost($host);
    }

    /**
     * http only for localhost, *.local, *.test, *.internal, and
     * loopback/private IP literals; https otherwise. The port (if any)
     * never influences the scheme.
     */
    public static function schemeForHost(string $host): string
    {
        $hostname = $host;

        if (preg_match('/^(\[[^\]]+\])(?::([0-9]+))?$/', $host, $matches) === 1) {
            $hostname = trim($matches[1], '[]');
        } elseif (substr_count($host, ':') === 1) {
            [$hostname] = explode(':', $host, 2);
        }

        $lower = strtolower($hostname);

        if ($lower === 'localhost'
            || str_ends_with($lower, '.local')
            || str_ends_with($lower, '.test')
            || str_ends_with($lower, '.internal')) {
            return 'http';
        }

        if (self::isLoopbackOrPrivateIp($hostname)) {
            return 'http';
        }

        return 'https';
    }

    private static function isLoopbackOrPrivateIp(string $hostname): bool
    {
        if (filter_var($hostname, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
            $long = ip2long($hostname);

            if ($long === false) {
                return false;
            }

            $ranges = [
                [ip2long('127.0.0.0'), ip2long('127.255.255.255')],
                [ip2long('10.0.0.0'), ip2long('10.255.255.255')],
                [ip2long('172.16.0.0'), ip2long('172.31.255.255')],
                [ip2long('192.168.0.0'), ip2long('192.168.255.255')],
            ];

            foreach ($ranges as [$from, $to]) {
                if ($from !== false && $to !== false && $long >= $from && $long <= $to) {
                    return true;
                }
            }

            return false;
        }

        if (filter_var($hostname, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false) {
            $lower = strtolower($hostname);

            // ::1 loopback, fe80::/10 link-local, fc00::/7 unique-local.
            return $lower === '::1'
                || str_starts_with($lower, 'fe8')
                || str_starts_with($lower, 'fe9')
                || str_starts_with($lower, 'fea')
                || str_starts_with($lower, 'feb')
                || str_starts_with($lower, 'fc')
                || str_starts_with($lower, 'fd');
        }

        return false;
    }

    private static function digestFromResponse(Response $response): ?string
    {
        if ($response->status() === 404) {
            return null;
        }

        if ($response->status() === 401 || $response->status() === 403) {
            throw new RegistryAuthFailed;
        }

        if ($response->status() >= 300 && $response->status() < 400) {
            throw new RegistryUnavailable('Registry is unavailable.');
        }

        if (! $response->successful()) {
            throw new RegistryUnavailable('Registry is unavailable.');
        }

        $header = trim((string) $response->header('Docker-Content-Digest'));

        if (preg_match('/^sha256:[0-9a-f]{64}$/', $header) === 1) {
            return $header;
        }

        return 'sha256:'.hash('sha256', $response->body());
    }

    private static function configNullableString(string $key): ?string
    {
        $value = config($key);

        return is_string($value) && $value !== '' ? $value : null;
    }

    /**
     * @return list<string>
     */
    private static function configStringList(string $key): array
    {
        $value = config($key);

        if (! is_array($value)) {
            return [];
        }

        $list = [];

        foreach ($value as $item) {
            if (is_string($item) && trim($item) !== '') {
                $list[] = trim($item);
            }
        }

        return $list;
    }
}
