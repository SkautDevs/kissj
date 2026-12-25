<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

class MakeProgrammeCapacityOptional extends AbstractMigration
{
    public function up(): void
    {
        $this->table('programme')
            ->changeColumn('capacity', 'integer', ['null' => true])
            ->update();

        $this->execute(
            'UPDATE programme SET capacity = NULL WHERE is_autoenrolled = FALSE AND section_id IN'
            . ' (SELECT s.id FROM programme_section s WHERE s.is_required = FALSE)',
        );
    }

    public function down(): void
    {
        $this->execute('UPDATE programme SET capacity = 0 WHERE capacity IS NULL');

        $this->table('programme')
            ->changeColumn('capacity', 'integer', ['null' => false])
            ->update();
    }
}
