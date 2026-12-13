<?php

declare(strict_types=1);

namespace Common\Provider;

use function array_filter;
use function array_find;
use function array_values;

final readonly class SourceProviderMetadataCatalog
{
    /**
     * @return list<SourceProviderMetadata>
     */
    public function all(): array
    {
        return [
            new SourceProviderMetadata(
                key: 'github',
                label: 'GitHub',
                oauthProvider: 'github',
            ),
            new SourceProviderMetadata(
                key: 'gitlab',
                label: 'GitLab',
                oauthProvider: 'gitlab',
            ),
            new SourceProviderMetadata(
                key: 'gitlab_self_hosted',
                label: 'GitLab Self-Hosted',
                oauthProvider: 'gitlab',
                supportsSelfHostedInstances: true,
            ),
            new SourceProviderMetadata(
                key: 'generic_git',
                label: 'Generic Git',
            ),
            new SourceProviderMetadata(
                key: 'bitbucket',
                label: 'Bitbucket',
                oauthProvider: 'bitbucket',
            ),
            new SourceProviderMetadata(
                key: 'codeberg',
                label: 'Codeberg',
                oauthProvider: 'codeberg',
                forgejoCompatible: true,
            ),
            new SourceProviderMetadata(
                key: 'forgejo_self_hosted',
                label: 'Forgejo Self-Hosted',
                oauthProvider: 'codeberg',
                supportsSelfHostedInstances: true,
                forgejoCompatible: true,
            ),
            new SourceProviderMetadata(
                key: 'gitea',
                label: 'Gitea',
                oauthProvider: 'gitea',
                forgejoCompatible: true,
            ),
            new SourceProviderMetadata(
                key: 'gitea_self_hosted',
                label: 'Gitea Self-Hosted',
                oauthProvider: 'gitea',
                supportsSelfHostedInstances: true,
                forgejoCompatible: true,
            ),
        ];
    }

    public function get(string $key): ?SourceProviderMetadata
    {
        return array_find($this->all(), fn ($sourceProviderMetadatum) => $sourceProviderMetadatum->key === $key);
    }

    public function isSelfHosted(string $key): bool
    {
        return true === $this->get($key)?->supportsSelfHostedInstances;
    }

    public function isForgejoCompatible(string $key): bool
    {
        return true === $this->get($key)?->forgejoCompatible;
    }

    /**
     * @return list<SourceProviderMetadata>
     */
    public function loginOAuthBackedSourceProviders(): array
    {
        return array_values(array_filter(
            $this->all(),
            static fn (SourceProviderMetadata $sourceProviderMetadata): bool => null !== $sourceProviderMetadata->oauthProvider
                && ! $sourceProviderMetadata->supportsSelfHostedInstances,
        ));
    }
}
