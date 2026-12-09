<?php

declare(strict_types=1);

use kissj\Application\DateTimeUtils;
use Phinx\Migration\AbstractMigration;

class MoveApiKeysToApiClient extends AbstractMigration
{
    private const array CLIENT_TYPE_BY_COLUMN = [
        'api_key_entry' => 'entry',
        'api_key_vendor' => 'security',
        'api_key_vendor_health' => 'medical',
        'api_key_event' => 'event',
    ];

    public function up(): void
    {
        foreach (array_keys(self::CLIENT_TYPE_BY_COLUMN) as $column) {
            $this->refuseKeySharedByEvents($column);
        }

        $this->table('api_client')
            ->addColumn('event_id', 'integer', ['null' => false])
            ->addForeignKey('event_id', 'event', ['id'], ['constraint' => 'api_client_event_id_fk'])
            ->addColumn('client_type', 'string', ['null' => false])
            ->addColumn('key', 'string', ['null' => false])
            ->addColumn('valid_until', 'timestamp', ['null' => true, 'timezone' => true])
            ->addColumn('created_at', 'timestamp', ['null' => false, 'timezone' => true])
            ->addColumn('updated_at', 'timestamp', ['null' => false, 'timezone' => true])
            ->addIndex(
                ['event_id', 'client_type'],
                ['unique' => true, 'name' => 'api_client_event_id_client_type_uindex'],
            )
            ->addIndex(['key', 'client_type'], ['unique' => true, 'name' => 'api_client_key_client_type_uindex'])
            ->create();

        if ($this->getAdapter()?->getAdapterType() === 'pgsql') {
            $this->execute(
                'ALTER TABLE api_client ADD CONSTRAINT api_client_client_type_check'
                . " CHECK (client_type IN ('entry', 'security', 'medical', 'event'))",
            );
        }

        foreach (self::CLIENT_TYPE_BY_COLUMN as $column => $clientType) {
            $this->execute(
                'INSERT INTO api_client (event_id, client_type, key, valid_until, created_at, updated_at)'
                . sprintf(" SELECT id, ?, %s, NULL, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP FROM event", $column)
                . sprintf(" WHERE %s IS NOT NULL AND %s <> ''", $column, $column),
                [$clientType],
            );
        }

        $this->table('event')
            ->removeIndexByName('event_api_key_event_unique')
            ->update();
        $this->table('event')
            ->removeColumn('api_key_deals')
            ->removeColumn('api_key_entry')
            ->removeColumn('api_key_vendor')
            ->removeColumn('api_key_vendor_health')
            ->removeColumn('api_key_event')
            ->update();
    }

    public function down(): void
    {
        $this->table('event')
            ->addColumn('api_key_deals', 'string', ['null' => true, 'default' => null])
            ->addColumn('api_key_entry', 'string', ['null' => true, 'default' => null])
            ->addColumn('api_key_vendor', 'string', ['null' => true, 'default' => null])
            ->addColumn('api_key_vendor_health', 'string', ['null' => true, 'default' => null])
            ->addColumn('api_key_event', 'string', ['null' => true, 'default' => null])
            ->addIndex(['api_key_event'], ['unique' => true, 'name' => 'event_api_key_event_unique'])
            ->update();

        $now = DateTimeUtils::formatAtom(DateTimeUtils::getDateTime());
        foreach (self::CLIENT_TYPE_BY_COLUMN as $column => $clientType) {
            $this->execute(
                sprintf('UPDATE event SET %s = (SELECT key FROM api_client', $column)
                . ' WHERE api_client.event_id = event.id AND api_client.client_type = ?'
                . ' AND (api_client.valid_until IS NULL OR api_client.valid_until > ?))',
                [$clientType, $now],
            );
        }

        $this->table('api_client')->drop()->save();
    }

    private function refuseKeySharedByEvents(string $column): void
    {
        $eventIdsByKey = [];
        $rows = $this->fetchAll(
            sprintf("SELECT id, %s AS api_key FROM event WHERE %s <> '' ORDER BY id", $column, $column),
        );
        foreach ($rows as $row) {
            if (is_array($row) === false) {
                throw new LogicException('Unexpected event row shape');
            }
            $eventId = $row['id'] ?? null;
            $key = $row['api_key'] ?? null;
            if ((is_int($eventId) === false && is_string($eventId) === false) || is_string($key) === false) {
                throw new LogicException('Unexpected event row types');
            }
            $eventIdsByKey[$key][] = (int)$eventId;
        }

        foreach ($eventIdsByKey as $eventIds) {
            if (count($eventIds) > 1) {
                throw new RuntimeException(sprintf(
                    'Key in event.%s is shared by events %s, give each event its own key before migrating',
                    $column,
                    implode(', ', $eventIds),
                ));
            }
        }
    }
}
