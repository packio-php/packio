<?php

declare(strict_types=1);

namespace Packio\Source\Domain\ValueObject;

enum SourceProvider: string
{
    case Github            = 'github';
    case Gitlab            = 'gitlab';
    case GitlabSelfHosted  = 'gitlab_self_hosted';
    case GenericGit        = 'generic_git';
    case Bitbucket         = 'bitbucket';
    case Codeberg          = 'codeberg';
    case ForgejoSelfHosted = 'forgejo_self_hosted';
    case Gitea             = 'gitea';
    case GiteaSelfHosted   = 'gitea_self_hosted';

    public function enabledEnvName(): string
    {
        return match ($this) {
            self::Github            => 'SOURCE_PROVIDER_GITHUB_ENABLED',
            self::Gitlab            => 'SOURCE_PROVIDER_GITLAB_ENABLED',
            self::GitlabSelfHosted  => 'SOURCE_PROVIDER_GITLAB_SELF_HOSTED_ENABLED',
            self::GenericGit        => 'SOURCE_PROVIDER_GENERIC_GIT_ENABLED',
            self::Bitbucket         => 'SOURCE_PROVIDER_BITBUCKET_ENABLED',
            self::Codeberg          => 'SOURCE_PROVIDER_CODEBERG_ENABLED',
            self::ForgejoSelfHosted => 'SOURCE_PROVIDER_FORGEJO_SELF_HOSTED_ENABLED',
            self::Gitea             => 'SOURCE_PROVIDER_GITEA_ENABLED',
            self::GiteaSelfHosted   => 'SOURCE_PROVIDER_GITEA_SELF_HOSTED_ENABLED',
        };
    }
}
