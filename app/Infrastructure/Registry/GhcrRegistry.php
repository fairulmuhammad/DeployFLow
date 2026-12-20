<?php

declare(strict_types=1);

namespace App\Infrastructure\Registry;

use App\Infrastructure\Registry\Exceptions\RegistryAuthFailed;
use App\Infrastructure\Registry\Exceptions\RegistryNotAllowed;
use App\Infrastructure\Registry\Exceptions\RegistryUnavailable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * GHCR verification: exchange configured credentials (or an anonymous
 * pull where permitted) for a bearer token via
 * GET https://ghcr.io/token?service=ghcr.io&scope=repository:{repo}:pull,
 * then read the manifest with that token. Same digest rules as
 * LocalRegistry: Docker-Content-Digest header, else sha256 of the body.
 * Token 401/403 -> RegistryAuthFailed; any other token failure ->
 * RegistryUnavailable.
 *
 * This gateway only ever talks to ghcr.io: a parsed host other than
 * ghcr.io is rejected with RegistryNotAllowed before any network call,
 * even if it appears in the allow-list (which only gates which
 * registries the control plane may contact at all). Redirects are
 * disabled; a 3xx response is RegistryUnavailable.
 */
final class GhcrRegistry implements RegistryGateway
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
    ) {
        $this->allowedHosts = $allowedHosts ?? self::configStringList('deployflow.registry.allowed_hosts');
    }

    public function resolveDigest(string $imageReference): ?string
    {
        $parsed = RegistryReference::parse($imageReference, $this->allowedHosts);

        if ($parsed->host !== 'ghcr.io') {
            throw new RegistryNotAllowed('The registry host is not allowed for the GHCR gateway.');
        }

        $token = $this->fetchToken($parsed->repository);

        $url = 'https://ghcr.io/v2/'.$parsed->repository.'/manifests/'.$parsed->reference();

        try {
            $response = Http::timeout(10)
                ->withOptions(['allow_redirects' => false])
                ->acceptJson()
                ->withHeaders([
                    'Accept' => 'application/vnd.oci.image.manifest.v1+json, application/vnd.docker.distribution.manifest.v2+json, application/vnd.docker.distribution.manifest.list.v2+json, application/vnd.oci.image.index.v1+json',
                    'Authorization' => 'Bearer '.$token,
                ])
                ->get($url);
        } catch (ConnectionException $exception) {
            throw new RegistryUnavailable('Registry is unavailable.', $exception);
        } catch (Throwable $exception) {
            throw new RegistryUnavailable('Registry is unavailable.', $exception);
        }

        return self::digestFromResponse($response);
    }

    private function fetchToken(string $repository): string
    {
        $request = Http::timeout(10)->withOptions(['allow_redirects' => false])->acceptJson();

        $username = $this->username ?? self::configNullableString('deployflow.registry.username');
        $password = $this->password ?? self::configNullableString('deployflow.registry.password');

        if ($username !== null && $username !== '' && $password !== null && $password !== '') {
            $request = $request->withBasicAuth($username, $password);
        }

        try {
            $response = $request->get('https://ghcr.io/token', [
                'service' => 'ghcr.io',
                'scope' => 'repository:'.$repository.':pull',
            ]);
        } catch (ConnectionException $exception) {
            throw new RegistryUnavailable('Registry is unavailable.', $exception);
        } catch (Throwable $exception) {
            throw new RegistryUnavailable('Registry is unavailable.', $exception);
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

        $token = $response->json('token');

        if (! is_string($token) || $token === '') {
            $accessToken = $response->json('access_token');
            $token = is_string($accessToken) ? $accessToken : '';
        }

        if ($token === '') {
            throw new RegistryUnavailable('Registry is unavailable.');
        }

        return $token;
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
