<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

class AddDeviceLoginToken extends AbstractMigration
{
    public function up(): void
    {
        $this->table('device_login_token')
            ->addColumn('participant_id', 'integer', ['null' => false])
            ->addForeignKey(
                'participant_id',
                'participant',
                ['id'],
                ['constraint' => 'device_login_token_participant_id_fk', 'delete' => 'CASCADE'],
            )
            ->addColumn('token_hash', 'string', [
                'limit' => 64,
                'null' => false,
                'comment' => 'SHA-256 hex of the token in the login link, the token itself is never stored',
            ])
            ->addColumn('expires_at', 'timestamp', ['null' => false, 'timezone' => true])
            ->addColumn('used_at', 'timestamp', ['null' => true, 'timezone' => true])
            ->addColumn('created_at', 'timestamp', ['null' => false, 'timezone' => true])
            ->addColumn('updated_at', 'timestamp', ['null' => false, 'timezone' => true])
            ->addIndex(['token_hash'], ['unique' => true, 'name' => 'device_login_token_token_hash_idx'])
            ->addIndex(['participant_id'], ['name' => 'device_login_token_participant_id_idx'])
            ->create();
    }

    public function down(): void
    {
        $this->table('device_login_token')->drop()->save();
    }
}
