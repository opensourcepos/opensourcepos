<?php

declare(strict_types=1);

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

class Migration_PaymentTransactions extends Migration
{
    public function up(): void
    {
        if ($this->db->tableExists('payment_transactions')) {
            return;
        }

        $this->forge->addField([
            'id' => [
                'type' => 'INT',
                'constraint' => 11,
                'unsigned' => true,
                'auto_increment' => true
            ],
            'provider_id' => [
                'type' => 'VARCHAR',
                'constraint' => 100,
                'null' => false
            ],
            'sale_id' => [
                'type' => 'INT',
                'constraint' => 11,
                'unsigned' => true,
                'null' => true
            ],
            'transaction_id' => [
                'type' => 'VARCHAR',
                'constraint' => 255,
                'null' => false
            ],
            'amount' => [
                'type' => 'DECIMAL',
                'constraint' => '15,2',
                'null' => false
            ],
            'currency' => [
                'type' => 'VARCHAR',
                'constraint' => 3,
                'default' => 'USD',
                'null' => false
            ],
            'status' => [
                'type' => 'ENUM',
                'constraint' => ['pending', 'authorized', 'completed', 'failed', 'refunded', 'cancelled'],
                'default' => 'pending',
                'null' => false
            ],
            'metadata' => [
                'type' => 'JSON',
                'null' => true
            ],
            'created_at' => [
                'type' => 'TIMESTAMP',
                'null' => true
            ],
            'updated_at' => [
                'type' => 'TIMESTAMP',
                'null' => true
            ]
        ]);
        
        $this->forge->addKey('id', true);
        $this->forge->addKey(['provider_id', 'transaction_id'], false, true, 'payment_transactions_provider_transaction_unique');
        $this->forge->addKey('sale_id');
        $this->forge->addKey('transaction_id');
        $this->forge->addKey('status');

        $this->forge->createTable('payment_transactions', true);
    }

    public function down(): void
    {
        $this->forge->dropTable('payment_transactions', true);
    }
}
