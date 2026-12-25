<?php

declare(strict_types=1);

namespace Migration;

use Cycle\Migrations\Migration;

/**
 * Organization deletion used to leave provider authorizations, provider instances and OAuth accounts behind.
 */
final class DeleteSourceAccessOfDeletedOrganizations extends Migration
{
    protected const DATABASE = 'default';

    public function up(): void
    {
        $database = $this->database();

        // Accounts go first: the other two tables are what links them to a deleted organization.
        $database->execute(
            <<<'SQL'
                DELETE FROM source_oauth_accounts account
                WHERE (
                    EXISTS (
                        SELECT 1 FROM provider_authorizations pa
                        WHERE pa.source_oauth_account_id = account.uuid::text
                    )
                    OR EXISTS (
                        SELECT 1 FROM source_provider_instances instance
                        WHERE instance.uuid::text = account.provider_instance_id
                          AND NOT EXISTS (SELECT 1 FROM organizations o WHERE o.uuid::text = instance.organization_id)
                    )
                )
                AND NOT EXISTS (
                    SELECT 1 FROM provider_authorizations pa
                    JOIN organizations o ON o.uuid::text = pa.organization_id
                    WHERE pa.source_oauth_account_id = account.uuid::text
                )
                SQL,
        );

        foreach (['provider_authorizations', 'source_provider_instances'] as $table) {
            $database->execute(
                "DELETE FROM {$table} t WHERE NOT EXISTS (SELECT 1 FROM organizations o WHERE o.uuid::text = t.organization_id)",
            );
        }
    }

    public function down(): void
    {
        // Deleted credentials cannot be restored.
    }
}
