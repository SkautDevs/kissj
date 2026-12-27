<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

class AddPaymentKind extends AbstractMigration
{
    public function up(): void
    {
        $this->table('payment')
            ->addColumn('kind', 'text', ['null' => false, 'default' => 'registration'])
            ->addIndex(['kind', 'status'], ['name' => 'idx_payment_kind_status'])
            ->update();
    }

    public function down(): void
    {
        $this->table('payment')
            ->removeIndexByName('idx_payment_kind_status')
            ->removeColumn('kind')
            ->update();
    }
}
