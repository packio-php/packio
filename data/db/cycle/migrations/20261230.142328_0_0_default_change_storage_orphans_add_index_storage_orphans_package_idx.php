<?php

declare(strict_types=1);

namespace Migration;

use Cycle\Migrations\Migration;

class OrmDefaultF342a4836c0be0248a35bf24b7de74be extends Migration
{
    protected const DATABASE = 'default';

    public function up(): void
    {
        $this->table('storage_orphans')
            ->addIndex(['organization_id', 'package_name'], [
                'name'   => 'storage_orphans_package_idx',
                'unique' => false,
            ])
            ->update()
        ;
    }

    public function down(): void
    {
        $this->table('storage_orphans')
            ->dropIndex(['organization_id', 'package_name'])
            ->update()
        ;
    }
}
