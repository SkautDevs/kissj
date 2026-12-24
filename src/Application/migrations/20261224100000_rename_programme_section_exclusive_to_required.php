<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

class RenameProgrammeSectionExclusiveToRequired extends AbstractMigration
{
    public function up(): void
    {
        $this->table('programme_section')
            ->renameColumn('is_exclusive', 'is_required')
            ->update();
        $this->renamePostgresConstraint(
            'programme_section_is_exclusive_not_null',
            'programme_section_is_required_not_null',
        );
    }

    public function down(): void
    {
        $this->renamePostgresConstraint(
            'programme_section_is_required_not_null',
            'programme_section_is_exclusive_not_null',
        );
        $this->table('programme_section')
            ->renameColumn('is_required', 'is_exclusive')
            ->update();
    }

    private function renamePostgresConstraint(string $from, string $to): void
    {
        if ($this->getAdapter()?->getAdapterType() !== 'pgsql') {
            return;
        }

        $this->execute(sprintf(
            'DO $$ BEGIN IF EXISTS (SELECT 1 FROM pg_constraint'
            . " WHERE conrelid = 'programme_section'::regclass AND conname = '%s')"
            . ' THEN ALTER TABLE programme_section RENAME CONSTRAINT %s TO %s; END IF; END $$',
            $from,
            $from,
            $to,
        ));
    }
}
