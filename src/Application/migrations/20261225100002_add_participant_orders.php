<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

class AddParticipantOrders extends AbstractMigration
{
    public function change(): void
    {
        $this->table('participant_order')
            ->addColumn('participant_id', 'integer', ['null' => false])
            ->addForeignKey(
                'participant_id',
                'participant',
                ['id'],
                ['constraint' => 'participant_order_participant_id_fk'],
            )
            ->addColumn('payment_id', 'integer', ['null' => false])
            ->addForeignKey('payment_id', 'payment', ['id'], ['constraint' => 'participant_order_payment_id_fk'])
            ->addColumn('cancelled_at', 'timestamp', ['null' => true, 'timezone' => true])
            ->addColumn('expired_at', 'timestamp', ['null' => true, 'timezone' => true])
            ->addColumn('refunded_at', 'timestamp', ['null' => true, 'timezone' => true])
            ->addColumn('created_at', 'timestamp', ['null' => false, 'timezone' => true])
            ->addColumn('updated_at', 'timestamp', ['null' => false, 'timezone' => true])
            ->addIndex(['participant_id'], ['name' => 'participant_order_participant_id_idx'])
            ->addIndex(['payment_id'], ['unique' => true, 'name' => 'participant_order_payment_id_idx'])
            ->create();

        $this->table('participant_order_line')
            ->addColumn('participant_order_id', 'integer', ['null' => false])
            ->addForeignKey(
                'participant_order_id',
                'participant_order',
                ['id'],
                ['constraint' => 'participant_order_line_participant_order_id_fk'],
            )
            ->addColumn('programme_enrolment_id', 'integer', ['null' => true])
            ->addForeignKey(
                'programme_enrolment_id',
                'programme_enrolment',
                ['id'],
                ['constraint' => 'participant_order_line_programme_enrolment_id_fk', 'delete' => 'SET_NULL'],
            )
            ->addColumn('name', 'text', ['null' => false])
            ->addColumn('payer_price', 'integer', ['null' => false])
            ->addColumn('member_price', 'integer', ['null' => false])
            ->addColumn('member_count', 'integer', ['null' => false])
            ->addColumn('created_at', 'timestamp', ['null' => false, 'timezone' => true])
            ->addColumn('updated_at', 'timestamp', ['null' => false, 'timezone' => true])
            ->addIndex(['participant_order_id'], ['name' => 'participant_order_line_participant_order_id_idx'])
            ->addIndex(['programme_enrolment_id'], ['name' => 'participant_order_line_programme_enrolment_id_idx'])
            ->create();
    }
}
