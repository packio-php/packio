<?php

declare(strict_types=1);

namespace Migration;

use Cycle\Migrations\Migration;

class OrmDefault5bb06de9f82765eae0c4f0be536e0063 extends Migration
{
    protected const DATABASE = 'default';

    public function up(): void
    {
        $this->table('user_sign_ins')
            ->addColumn('geolocation', 'json', [
                'nullable'     => true,
                'defaultValue' => null,
                'comment'      => '',
            ])
            ->update()
        ;
    }

    public function down(): void
    {
        $this->table('user_sign_ins')
            ->dropColumn('geolocation')
            ->update()
        ;
    }
}
