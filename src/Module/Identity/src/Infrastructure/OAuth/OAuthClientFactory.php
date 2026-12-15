<?php

declare(strict_types=1);

namespace Packio\Identity\Infrastructure\OAuth;

use Common\Branding\BrandingConfig;
use Packio\Identity\Domain\ValueObject\OAuthProvider;
use Packio\Identity\Domain\ValueObject\OAuthTokenResponse;
use Packio\Identity\Domain\ValueObject\OAuthUserData;
use Packio\Identity\Infrastructure\OAuth\Client\BitbucketOAuthClient;
use Packio\Identity\Infrastructure\OAuth\Client\CodebergOAuthClient;
use Packio\Identity\Infrastructure\OAuth\Client\GitHubOAuthClient;
use Packio\Identity\Infrastructure\OAuth\Client\GitLabOAuthClient;
use Packio\Identity\Infrastructure\OAuth\Client\OAuthHttpClient;
use Packio\Identity\Infrastructure\OAuth\Client\OAuthScopeResolver;
use Packio\Identity\Infrastructure\OAuth\Client\OAuthTokenResponseMapper;
use RuntimeException;

final readonly class OAuthClientFactory
{
    public const string GITEA_CLIENT = 'identity.oauth.client.gitea';

    public function __construct(
        private GitHubOAuthClient $gitHubOAuthClient,
        private GitLabOAuthClient $gitLabOAuthClient,
        private BitbucketOAuthClient $bitbucketOAuthClient,
        private CodebergOAuthClient $codebergOAuthClient,
        private CodebergOAuthClient $giteaOAuthClient,
        private BrandingConfig $brandingConfig,
        private OAuthClientConfigResolver $oauthClientConfigResolver,
        private OAuthHttpClient $oAuthHttpClient,
        private OAuthScopeResolver $oAuthScopeResolver,
        private OAuthTokenResponseMapper $oAuthTokenResponseMapper,
    ) {}

    public function getClient(OAuthProvider $oAuthProvider): OAuthClientInterface
    {
        return match ($oAuthProvider) {
            OAuthProvider::Github    => $this->gitHubOAuthClient,
            OAuthProvider::Gitlab    => $this->gitLabOAuthClient,
            OAuthProvider::Bitbucket => $this->bitbucketOAuthClient,
            OAuthProvider::Codeberg  => $this->codebergOAuthClient,
            OAuthProvider::Gitea     => $this->giteaOAuthClient,
        };
    }

    public function getSourceClient(OAuthProvider $oAuthProvider): OAuthClientInterface
    {
        $clientClass = match ($oAuthProvider) {
            OAuthProvider::Github                         => GitHubOAuthClient::class,
            OAuthProvider::Gitlab                         => GitLabOAuthClient::class,
            OAuthProvider::Bitbucket                      => BitbucketOAuthClient::class,
            OAuthProvider::Codeberg, OAuthProvider::Gitea => CodebergOAuthClient::class,
        };

        return $this->newClient($clientClass, $this->oauthClientConfigResolver->sourceConfig($oAuthProvider->value));
    }

    /**
     * @param list<string> $additionalScopes
     */
    public function getAuthorizationUrl(
        OAuthProvider $oAuthProvider,
        string $state,
        array $additionalScopes = [],
        ?string $codeChallenge = null
    ): string {
        return $this->getClient($oAuthProvider)->getAuthorizationUrl($state, $additionalScopes, $codeChallenge);
    }

    public function getSourceAuthorizationUrl(OAuthProvider $oAuthProvider, string $state, ?string $codeChallenge = null): string
    {
        $oAuthClient = $this->getSourceClient($oAuthProvider);

        return $oAuthClient->getAuthorizationUrlForScopes($state, $oAuthClient->sourceScopes(), $codeChallenge);
    }

    /**
     * @return list<string>
     */
    public function getSourceScopes(OAuthProvider $oAuthProvider): array
    {
        return $this->getSourceClient($oAuthProvider)->sourceScopes();
    }

    public function exchangeCodeForToken(OAuthProvider $oAuthProvider, string $code, ?string $codeVerifier = null): OAuthTokenResponse
    {
        return $this->getClient($oAuthProvider)->exchangeCodeForToken($code, $codeVerifier);
    }

    public function exchangeSourceCodeForToken(OAuthProvider $oAuthProvider, string $code, ?string $codeVerifier = null): OAuthTokenResponse
    {
        return $this->getSourceClient($oAuthProvider)->exchangeCodeForToken($code, $codeVerifier);
    }

    public function fetchUser(OAuthProvider $oAuthProvider, string $accessToken): OAuthUserData
    {
        return $this->getClient($oAuthProvider)->fetchUser($accessToken);
    }

    public function fetchSourceUser(OAuthProvider $oAuthProvider, string $accessToken): OAuthUserData
    {
        return $this->getSourceClient($oAuthProvider)->fetchUser($accessToken);
    }

    public function refreshSourceToken(OAuthProvider $oAuthProvider, string $refreshToken): OAuthTokenResponse
    {
        return $this->getSourceClient($oAuthProvider)->refreshToken($refreshToken);
    }

    public function verifySourceToken(OAuthProvider $oAuthProvider, string $accessToken): bool
    {
        return $this->getSourceClient($oAuthProvider)->verifyToken($accessToken);
    }

    /**
     * @param array<string, mixed> $providerInstanceConfig
     */
    public function getProviderInstanceClient(string $provider, array $providerInstanceConfig): OAuthClientInterface
    {
        $clientClass = match ($provider) {
            'gitlab_self_hosted'                       => GitLabOAuthClient::class,
            'forgejo_self_hosted', 'gitea_self_hosted' => CodebergOAuthClient::class,
            default                                    => throw new RuntimeException('OAuth provider instance is not supported.'),
        };

        return $this->newClient($clientClass, $providerInstanceConfig);
    }

    /**
     * @param class-string<BitbucketOAuthClient|CodebergOAuthClient|GitHubOAuthClient|GitLabOAuthClient> $clientClass
     * @param array<string, mixed>                                                                       $config
     */
    private function newClient(string $clientClass, array $config): OAuthClientInterface
    {
        return new $clientClass($this->brandingConfig, $config, $this->oAuthHttpClient, $this->oAuthScopeResolver, $this->oAuthTokenResponseMapper);
    }
}
