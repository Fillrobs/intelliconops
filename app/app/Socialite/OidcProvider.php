<?php

namespace App\Socialite;

use Illuminate\Support\Facades\Http;
use Laravel\Socialite\Two\AbstractProvider;
use Laravel\Socialite\Two\ProviderInterface;
use Laravel\Socialite\Two\User;

class OidcProvider extends AbstractProvider implements ProviderInterface
{
    /** OIDC Discovery document cache. */
    protected ?array $discovery = null;

    /** @var string */
    protected $scopeSeparator = ' ';

    protected function getAuthUrl($state): string
    {
        return $this->buildAuthUrlFromBase(
            $this->discovery('authorization_endpoint'),
            $state
        );
    }

    protected function getTokenUrl(): string
    {
        return $this->discovery('token_endpoint');
    }

    protected function getUserByToken($token): array
    {
        $response = Http::withToken($token)
            ->acceptJson()
            ->timeout(15)
            ->get($this->discovery('userinfo_endpoint'));

        $response->throw();

        return $response->json();
    }

    protected function mapUserToObject(array $user): User
    {
        return (new User)->setRaw($user)->map([
            'id' => $user['sub'] ?? $user['id'] ?? null,
            'name' => $user['name'] ?? null,
            'email' => $user['email'] ?? null,
            'nickname' => $user['preferred_username'] ?? $user['nickname'] ?? null,
        ]);
    }

    public static function additionalConfigKeys(): array
    {
        return ['base_url'];
    }

    /**
     * Perform OIDC Discovery to resolve endpoints from the issuer.
     */
    protected function discovery(string $key): string
    {
        if ($this->discovery === null) {
            $baseUrl = rtrim($this->getConfig('base_url', ''), '/');
            $wellKnown = $baseUrl.'/.well-known/openid-configuration';

            $response = Http::acceptJson()
                ->timeout(10)
                ->get($wellKnown);

            $response->throw();
            $this->discovery = $response->json();

            if (empty($this->discovery['issuer'])) {
                throw new \RuntimeException("OIDC discovery at {$wellKnown} did not return a valid issuer.");
            }
        }

        if (! isset($this->discovery[$key])) {
            throw new \RuntimeException("OIDC discovery document does not contain '{$key}'.");
        }

        return $this->discovery[$key];
    }

    /**
     * Get the configured scopes.
     */
    public function getScopes(): array
    {
        return $this->scopes;
    }
}
