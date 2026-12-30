<?php

declare(strict_types=1);

namespace Migration;

use Cycle\Migrations\Migration;

class OrmDefaultD1ccfa6f49bb060f5c020342326194ce extends Migration
{
    protected const DATABASE = 'default';

    public function up(): void
    {
        $this->table('storage_maintenance')
            ->addColumn('scope', 'string', [
                'nullable'     => false,
                'defaultValue' => null,
                'size'         => 255,
                'comment'      => '',
            ])
            ->addColumn('run_id', 'uuid', [
                'nullable'     => false,
                'defaultValue' => null,
                'comment'      => '',
            ])
            ->addColumn('status', 'string', [
                'nullable'     => false,
                'defaultValue' => null,
                'size'         => 255,
                'comment'      => '',
            ])
            ->addColumn('job_id', 'string', [
                'nullable'     => true,
                'defaultValue' => null,
                'size'         => 255,
                'comment'      => '',
            ])
            ->addColumn('checked_at', 'datetime', [
                'nullable'     => true,
                'defaultValue' => null,
                'withTimezone' => false,
                'comment'      => '',
            ])
            ->addColumn('cleaned_at', 'datetime', [
                'nullable'     => true,
                'defaultValue' => null,
                'withTimezone' => false,
                'comment'      => '',
            ])
            ->addColumn('found_count', 'integer', [
                'nullable'     => false,
                'defaultValue' => null,
                'comment'      => '',
            ])
            ->addColumn('found_bytes', 'bigInteger', [
                'nullable'     => false,
                'defaultValue' => null,
                'comment'      => '',
            ])
            ->addColumn('unrecognized_count', 'integer', [
                'nullable'     => false,
                'defaultValue' => null,
                'comment'      => '',
            ])
            ->addColumn('deleted_count', 'integer', [
                'nullable'     => false,
                'defaultValue' => null,
                'comment'      => '',
            ])
            ->addColumn('deleted_bytes', 'bigInteger', [
                'nullable'     => false,
                'defaultValue' => null,
                'comment'      => '',
            ])
            ->addColumn('kept_count', 'integer', [
                'nullable'     => false,
                'defaultValue' => null,
                'comment'      => '',
            ])
            ->addColumn('failed_count', 'integer', [
                'nullable'     => false,
                'defaultValue' => null,
                'comment'      => '',
            ])
            ->setPrimaryKeys(['scope'])
            ->create()
        ;
        $this->table('storage_orphans')
            ->addColumn('storage_key', 'string', [
                'nullable'     => false,
                'defaultValue' => null,
                'size'         => 1024,
                'comment'      => '',
            ])
            ->addColumn('run_id', 'uuid', [
                'nullable'     => false,
                'defaultValue' => null,
                'comment'      => '',
            ])
            ->addColumn('organization_id', 'string', [
                'nullable'     => false,
                'defaultValue' => null,
                'size'         => 255,
                'comment'      => '',
            ])
            ->addColumn('package_name', 'string', [
                'nullable'     => false,
                'defaultValue' => null,
                'size'         => 1024,
                'comment'      => '',
            ])
            ->addColumn('size', 'bigInteger', [
                'nullable'     => false,
                'defaultValue' => null,
                'comment'      => '',
            ])
            ->setPrimaryKeys(['storage_key'])
            ->create()
        ;
    }

    public function down(): void
    {
        $this->table('storage_orphans')->drop();
        $this->table('storage_maintenance')->drop();
    }
}
