<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * Adds the direct source licence retained for an occurrence.
 */
class AddOccurrenceLicense extends Migration
{
    /**
     * Add the nullable direct occurrence licence column.
     */
    public function up(): void
    {
        $this->forge->addColumn('occurrences', [
            'license' => [
                'type' => 'TEXT',
                'null' => true,
            ],
        ]);
    }

    /**
     * Remove the direct occurrence licence column.
     *
     * @return void
     */
    public function down(): void
    {
        if ($this->db->DBDriver === 'SQLite3') {
            $occurrences = $this->db->protectIdentifiers('occurrences', true);
            $this->db->query("ALTER TABLE {$occurrences} DROP COLUMN license");
        } else {
            $this->forge->dropColumn('occurrences', 'license');
        }
    }
}
