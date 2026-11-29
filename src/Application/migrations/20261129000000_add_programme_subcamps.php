<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

class AddProgrammeSubcamps extends AbstractMigration
{
    public function change(): void
    {
        $this->table('programme')
            ->addColumn('subcamps', 'text', ['null' => false, 'default' => ''])
            ->update();
    }
}
