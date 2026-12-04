<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

class RenameProgrammeSectionSubtitleToDescription extends AbstractMigration
{
    public function up(): void
    {
        $this->table('programme_section')
            ->renameColumn('subtitle', 'description')
            ->update();
    }

    public function down(): void
    {
        $this->table('programme_section')
            ->renameColumn('description', 'subtitle')
            ->update();
    }
}
