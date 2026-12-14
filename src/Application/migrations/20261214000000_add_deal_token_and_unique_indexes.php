<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

class AddDealTokenAndUniqueIndexes extends AbstractMigration
{
    public function up(): void
    {
        $this->refuseMoreThanOneDealPerParticipantAndSlug();

        $this->table('deal')
            ->addColumn('token', 'string', ['null' => true, 'limit' => 64])
            ->addIndex(['token'], ['unique' => true, 'name' => 'deal_token_unique'])
            ->addIndex(['participant_id', 'slug'], ['unique' => true, 'name' => 'deal_participant_slug_unique'])
            ->update();

        $this->table('deal')
            ->dropForeignKey('participant_id')
            ->addForeignKey('participant_id', 'participant', ['id'], [
                'constraint' => 'deal_participant_id_fk',
                'delete' => 'CASCADE',
            ])
            ->update();
    }

    public function down(): void
    {
        $this->table('deal')
            ->dropForeignKey('participant_id')
            ->addForeignKey('participant_id', 'participant', ['id'], ['constraint' => 'deal_participant_id_fk'])
            ->update();

        $this->table('deal')
            ->removeIndexByName('deal_participant_slug_unique')
            ->removeIndexByName('deal_token_unique')
            ->removeColumn('token')
            ->update();
    }

    private function refuseMoreThanOneDealPerParticipantAndSlug(): void
    {
        $rows = $this->fetchAll(
            'SELECT participant_id FROM deal GROUP BY participant_id, slug HAVING COUNT(*) > 1 ORDER BY participant_id',
        );
        if ($rows === []) {
            return;
        }

        throw new RuntimeException(
            'more than one deal row for a participant and a slug, participant ids: '
            . implode(', ', array_map(
                static fn (mixed $id): string => is_scalar($id) ? (string)$id : throw new LogicException('Bad id'),
                array_column($rows, 'participant_id'),
            )),
        );
    }
}
