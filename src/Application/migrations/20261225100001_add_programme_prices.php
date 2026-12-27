<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

class AddProgrammePrices extends AbstractMigration
{
    public function change(): void
    {
        $this->table('programme')
            ->addColumn('prices', 'text', ['null' => false, 'default' => ''])
            ->update();
    }
}
