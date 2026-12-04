<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

class AddProgrammeSectionEventNameUniqueIndex extends AbstractMigration
{
    public function up(): void
    {
        $duplicates = $this->fetchAll(
            "SELECT 'event ' || CAST(event_id AS VARCHAR(20)) || ': \"' || name"
            . " || '\" x' || CAST(COUNT(*) AS VARCHAR(20)) AS line"
            . ' FROM programme_section GROUP BY event_id, name HAVING COUNT(*) > 1 ORDER BY event_id, name',
        );
        if ($duplicates !== []) {
            throw new RuntimeException(
                'Duplicate programme section names, rename them before migrating: '
                . implode('; ', array_filter(array_column($duplicates, 'line'), is_string(...))),
            );
        }

        $this->table('programme_section')
            ->addIndex(['event_id', 'name'], ['unique' => true, 'name' => 'programme_section_event_name_uidx'])
            ->update();
    }

    public function down(): void
    {
        $this->table('programme_section')
            ->removeIndexByName('programme_section_event_name_uidx')
            ->update();
    }
}
