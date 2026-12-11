<?php

declare(strict_types=1);

namespace PackioTest\Feature\Source;

use Packio\Identity\Api\IdentityApiFacadeInterface;
use Packio\Organization\Api\OrganizationApiFacadeInterface;
use Packio\Shared\Api\Dto\OrganizationDto;
use Packio\Shared\Api\Dto\UserDto;
use Packio\Shared\Domain\Organization\ActorContext;
use Packio\Source\Api\Dto\SourceProviderInstanceRequestDto;
use Packio\Source\Api\SourceApiFacadeInterface;
use Packio\Source\Application\Dto\OAuthTokenData;
use Packio\Source\Application\Dto\OAuthUserData;
use Packio\Source\Application\Port\OAuthProviderPort;
use Packio\Source\Domain\Entity\SourceOAuthAccount;
use Packio\Source\Domain\Repository\SourceOAuthAccountRepositoryInterface;
use PackioTest\Support\Base\FeatureTestCase;
use PHPUnit\Framework\Attributes\Test;

use function bin2hex;
use function getenv;
use function putenv;
use function random_bytes;
use function str_contains;

final class SourceOAuthCallbackFeatureTest extends FeatureTestCase
{
    private const string PASSWORD = 'Password1!';

    /** @var array<string, false|string> */
    private array $originalEnv = [];

    protected function setUp(): void
    {
        $this->serviceOverrides[OAuthProviderPort::class] = new FakeSourceOAuthProviderPort();

        // The OAuth config is built in parent::setUp(), so the enabled case is picked by test name.
        $this->setEnv('OAUTH_GITEA_SOURCE_ENABLED', str_contains($this->name(), 'WhenGiteaSourceOAuthIsEnabled') ? 'true' : 'false');
        $this->setEnv('OAUTH_GITEA_SOURCE_CLIENT_ID', 'gitea-source-client');
        $this->setEnv('OAUTH_GITEA_SOURCE_CLIENT_SECRET', 'gitea-source-secret');

        parent::setUp();
    }

    protected function tearDown(): void
    {
        parent::tearDown();

        foreach ($this->originalEnv as $key => $value) {
            if (false === $value) {
                putenv($key);
                unset($_ENV[$key], $_SERVER[$key]);

                continue;
            }

            putenv($key . '=' . $value);
            $_ENV[$key]    = $value;
            $_SERVER[$key] = $value;
        }
    }

    #[Test]
    public function itRefusesGiteaSourceOAuthWhenGiteaSourceOAuthIsDisabled(): void
    {
        [$owner, $organization] = $this->createOrganizationWithOwner();
        $this->logIn($owner->email);

        $this->get('/organization/' . $organization->slug . '/auth/oauth/gitea/source-redirect')->assertStatus(404);
        $this->get('/auth/oauth/gitea/source-callback?code=code&state=state')->assertStatus(404);
    }

    #[Test]
    public function itRedirectsGiteaSourceOAuthToGiteaComWithPkceWhenGiteaSourceOAuthIsEnabled(): void
    {
        [$owner, $organization] = $this->createOrganizationWithOwner();
        $this->logIn($owner->email);

        $location = $this->get('/organization/' . $organization->slug . '/auth/oauth/gitea/source-redirect')
            ->assertStatus(302)
            ->header('Location')
        ;

        self::assertStringStartsWith('https://gitea.com/login/oauth/authorize?', $location);
        self::assertStringContainsString('client_id=gitea-source-client', $location);
        self::assertStringContainsString('code_challenge=', $location);
    }

    #[Test]
    public function itMapsBothSourceOAuthCallbackPathsIncludingExistingAccounts(): void
    {
        [$owner, $organization] = $this->createOrganizationWithOwner();

        /** @var SourceApiFacadeInterface $sourceApi */
        $sourceApi = $this->getService(SourceApiFacadeInterface::class);

        $sourceOAuthAccountDto = $sourceApi->handleSourceOAuthCallback(
            'github',
            'standard-code',
            $owner->id,
            $organization->slug,
            'standard-verifier',
        );
        $existingSourceOAuthAccountDto = $sourceApi->handleSourceOAuthCallback(
            'github',
            'standard-code-repeat',
            $owner->id,
            $organization->slug,
        );

        self::assertNotSame('', $sourceOAuthAccountDto->id);
        self::assertSame($sourceOAuthAccountDto->id, $existingSourceOAuthAccountDto->id);
        self::assertSame('github', $existingSourceOAuthAccountDto->provider);
        self::assertSame('standard-user', $existingSourceOAuthAccountDto->providerUsername);
        self::assertSame('standard@example.test', $existingSourceOAuthAccountDto->providerEmail);

        $providerInstanceId              = $this->createOAuthProviderInstance($organization, $owner);
        $providerInstanceOAuthAccountDto = $sourceApi->handleSourceProviderInstanceOAuthCallback(
            'gitlab_self_hosted',
            'instance-code',
            $owner->id,
            $organization->slug,
            $providerInstanceId,
            'instance-verifier',
        );
        $existingProviderInstanceOAuthAccountDto = $sourceApi->handleSourceProviderInstanceOAuthCallback(
            'gitlab_self_hosted',
            'instance-code-repeat',
            $owner->id,
            $organization->slug,
            $providerInstanceId,
        );

        self::assertNotSame('', $providerInstanceOAuthAccountDto->id);
        self::assertSame($providerInstanceOAuthAccountDto->id, $existingProviderInstanceOAuthAccountDto->id);
        self::assertSame('gitlab_self_hosted', $existingProviderInstanceOAuthAccountDto->provider);
        self::assertSame('instance-user', $existingProviderInstanceOAuthAccountDto->providerUsername);
        self::assertSame('instance@example.test', $existingProviderInstanceOAuthAccountDto->providerEmail);
    }

    #[Test]
    public function forgejoSelfHostedAccountIsBoundToInstanceAndSeparateFromCodeberg(): void
    {
        [$owner, $organization] = $this->createOrganizationWithOwner();

        /** @var SourceApiFacadeInterface $sourceApi */
        $sourceApi = $this->getService(SourceApiFacadeInterface::class);

        $codebergAccountDto = $sourceApi->handleSourceOAuthCallback('codeberg', 'codeberg-code', $owner->id, $organization->slug, 'codeberg-verifier');

        $providerInstanceId = $this->createOAuthProviderInstance($organization, $owner, 'forgejo_self_hosted');
        $forgejoAccountDto  = $sourceApi->handleSourceProviderInstanceOAuthCallback(
            'forgejo_self_hosted',
            'forgejo-code',
            $owner->id,
            $organization->slug,
            $providerInstanceId,
            'forgejo-verifier',
        );
        $existingForgejoAccountDto = $sourceApi->handleSourceProviderInstanceOAuthCallback(
            'forgejo_self_hosted',
            'forgejo-code-repeat',
            $owner->id,
            $organization->slug,
            $providerInstanceId,
        );

        self::assertSame('forgejo_self_hosted', $forgejoAccountDto->provider);
        self::assertSame($forgejoAccountDto->id, $existingForgejoAccountDto->id);
        self::assertNotSame($codebergAccountDto->id, $forgejoAccountDto->id);

        /** @var SourceOAuthAccountRepositoryInterface $accounts */
        $accounts       = $this->getService(SourceOAuthAccountRepositoryInterface::class);
        $forgejoAccount = $accounts->findByCredentialIdentity($owner->id, 'forgejo_self_hosted', 'standard-provider-user', $providerInstanceId);

        self::assertInstanceOf(SourceOAuthAccount::class, $forgejoAccount);
        self::assertSame($providerInstanceId, $forgejoAccount->providerInstanceId());
        $codebergAccount = $accounts->findByCredentialIdentity($owner->id, 'codeberg', 'standard-provider-user', null);

        self::assertInstanceOf(SourceOAuthAccount::class, $codebergAccount);
        self::assertSame($codebergAccountDto->id, $codebergAccount->getUuid()->toString());
        self::assertNotSame($forgejoAccount->getUuid()->toString(), $codebergAccount->getUuid()->toString());
        self::assertNull($codebergAccount->providerInstanceId());
    }

    private function logIn(string $email): void
    {
        $this->withCsrf()->post('/auth/login', [
            'email'    => $email,
            'password' => self::PASSWORD,
        ])->assertRedirect('/organizations');
    }

    private function setEnv(string $key, string $value): void
    {
        $this->originalEnv[$key] ??= getenv($key);
        putenv($key . '=' . $value);
        $_ENV[$key]    = $value;
        $_SERVER[$key] = $value;
    }

    /** @return array{0: UserDto, 1: OrganizationDto} */
    private function createOrganizationWithOwner(): array
    {
        /** @var IdentityApiFacadeInterface $identity */
        $identity = $this->getService(IdentityApiFacadeInterface::class);
        $userDto  = $identity->createUser(
            'source-oauth-owner-' . bin2hex(random_bytes(4)) . '@example.test',
            'Source OAuth Owner',
            self::PASSWORD,
        );
        $identity->markUserEmailAsVerified($userDto->id);

        /** @var OrganizationApiFacadeInterface $organizations */
        $organizations = $this->getService(OrganizationApiFacadeInterface::class);

        return [
            $userDto,
            $organizations->registerOrganization(
                'source-oauth-org-' . bin2hex(random_bytes(4)),
                $userDto->id,
            ),
        ];
    }

    private function createOAuthProviderInstance(
        OrganizationDto $organizationDto,
        UserDto $userDto,
        string $providerType = 'gitlab_self_hosted'
    ): string {
        /** @var SourceApiFacadeInterface $sourceApi */
        $sourceApi = $this->getService(SourceApiFacadeInterface::class);

        return $sourceApi->createSourceProviderInstanceInContext(
            new ActorContext($organizationDto->id, $userDto->id, 'owner'),
            new SourceProviderInstanceRequestDto(
                $providerType,
                'Feature OAuth instance',
                'https://instance-' . bin2hex(random_bytes(4)) . '.example.test',
                'feature-client-id',
                'feature-client-secret',
                'oauth2',
            ),
        )->id;
    }
}

final readonly class FakeSourceOAuthProviderPort implements OAuthProviderPort
{
    public function exchangeCodeForToken(string $provider, string $code, ?string $codeVerifier = null): OAuthTokenData
    {
        return new OAuthTokenData('standard-access-token', 'standard-refresh-token');
    }

    public function exchangeCodeForTokenForProviderInstance(
        string $provider,
        array $providerInstanceConfig,
        string $code,
        ?string $codeVerifier = null,
    ): OAuthTokenData {
        return new OAuthTokenData('instance-access-token', 'instance-refresh-token');
    }

    public function fetchUser(string $provider, string $accessToken): OAuthUserData
    {
        return new OAuthUserData('standard-provider-user', 'standard@example.test', 'standard-user');
    }

    public function fetchUserForProviderInstance(string $provider, array $providerInstanceConfig, string $accessToken): OAuthUserData
    {
        // Forgejo reuses the Codeberg user id so the test proves accounts stay apart by provider.
        $providerUserId = 'forgejo_self_hosted' === $provider ? 'standard-provider-user' : 'instance-provider-user';

        return new OAuthUserData($providerUserId, 'instance@example.test', 'instance-user');
    }

    public function sourceScopes(string $provider): array
    {
        return ['read:user'];
    }

    public function verifyToken(string $provider, string $accessToken): bool
    {
        return true;
    }

    public function refreshAccessToken(string $provider, string $refreshToken): OAuthTokenData
    {
        return new OAuthTokenData('refreshed-access-token');
    }

    public function refreshAccessTokenForProviderInstance(
        string $provider,
        array $providerInstanceConfig,
        string $refreshToken,
    ): OAuthTokenData {
        return new OAuthTokenData('refreshed-instance-access-token');
    }

    public function getAuthorizationUrlForProviderInstance(
        string $provider,
        array $providerInstanceConfig,
        string $state,
        array $scopes,
        ?string $codeChallenge = null,
    ): string {
        return 'https://oauth.example.test/authorize';
    }

    public function sourceConnectAvailability(): array
    {
        return [];
    }
}
