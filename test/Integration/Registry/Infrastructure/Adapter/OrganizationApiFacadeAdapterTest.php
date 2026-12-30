<?php

declare(strict_types=1);

namespace PackioTest\Integration\Registry\Infrastructure\Adapter;

use Cycle\Database\DatabaseInterface;
use Packio\Organization\Api\OrganizationApiFacadeInterface;
use Packio\Registry\Application\Port\OrganizationStatusPort;
use PackioTest\Support\Base\IntegrationTestCase;
use PHPUnit\Framework\Attributes\Test;

final class OrganizationApiFacadeAdapterTest extends IntegrationTestCase
{
    #[Test]
    public function itSeesADeletionStartedByAnotherProcess(): void
    {
        $organizations = $this->getService(OrganizationApiFacadeInterface::class);
        self::assertInstanceOf(OrganizationApiFacadeInterface::class, $organizations);
        $port = $this->getService(OrganizationStatusPort::class);
        self::assertInstanceOf(OrganizationStatusPort::class, $port);
        $database = $this->getService(DatabaseInterface::class);
        self::assertInstanceOf(DatabaseInterface::class, $database);

        $id = $organizations->registerOrganization('Acme')->id;
        self::assertFalse($port->isDeleting($id));

        // Past the ORM, like another process.
        $database->update('organizations')->values([
            'status' => 'deleting',
        ])->where('uuid', $id)->run();
        self::assertTrue($port->isDeleting($id));

        $database->delete('organizations')->where('uuid', $id)->run();
        self::assertFalse($port->isDeleting($id));
    }
}
