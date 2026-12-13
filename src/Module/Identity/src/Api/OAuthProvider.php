<?php

declare(strict_types=1);

namespace Packio\Identity\Api;

enum OAuthProvider: string
{
    case Github    = 'github';
    case Gitlab    = 'gitlab';
    case Bitbucket = 'bitbucket';
    case Codeberg  = 'codeberg';
    case Gitea     = 'gitea';

    public function label(): string
    {
        return match ($this) {
            self::Github    => 'GitHub',
            self::Gitlab    => 'GitLab',
            self::Bitbucket => 'Bitbucket',
            self::Codeberg  => 'Codeberg',
            self::Gitea     => 'Gitea',
        };
    }

    /** Providers whose OAuth client is the Forgejo-style one (CodebergOAuthClient), which requires PKCE. */
    public function usesPkce(): bool
    {
        return self::Codeberg === $this || self::Gitea === $this;
    }
}
