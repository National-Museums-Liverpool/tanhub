<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/** Store Atlas attribution independently of occurrence ownership. */
class AddNbnOccurrenceAttribution extends Migration
{
    /** Create the provider and resource identities and link occurrences to them. */
    public function up(): void
    {
        $id = ['type' => 'BIGINT', 'unsigned' => true];
        $uid = ['type' => 'VARCHAR', 'constraint' => 100];
        $name = ['type' => 'TEXT', 'null' => true];
        $attributes = $this->db->DBDriver === 'MySQLi' ? ['ENGINE' => 'InnoDB'] : [];

        $this->forge->addField(['id' => $id + ['auto_increment' => true], 'uid' => $uid, 'name' => $name]);
        $this->forge->addPrimaryKey('id');
        $this->forge->addUniqueKey('uid');
        $this->forge->createTable('nbn_providers', false, $attributes);

        $this->forge->addField(['id' => $id + ['auto_increment' => true], 'uid' => $uid, 'name' => $name]);
        $this->forge->addPrimaryKey('id');
        $this->forge->addUniqueKey('uid');
        $this->forge->createTable('nbn_resources', false, $attributes);

        $links = ['nbn_resource_id' => 'nbn_resources', 'nbn_provider_id' => 'nbn_providers'];
        $occurrences = $this->db->protectIdentifiers('occurrences', true);
        foreach ($links as $column => $table) {
            $reference = $this->db->protectIdentifiers($table, true);
            $index = $this->db->protectIdentifiers("occurrences_{$column}", true);
            if ($this->db->DBDriver === 'SQLite3') {
                $this->db->query("ALTER TABLE {$occurrences} ADD COLUMN {$column} INTEGER REFERENCES {$reference}(id)");
            } else {
                $this->forge->addColumn('occurrences', [$column => $id + ['null' => true]]);
            }
            $this->db->query("CREATE INDEX {$index} ON {$occurrences} ({$column})");
            if ($this->db->DBDriver !== 'SQLite3') {
                $this->db->query("ALTER TABLE {$occurrences} ADD CONSTRAINT {$index} FOREIGN KEY ({$column}) REFERENCES {$reference}(id)");
            }
        }
        $this->forge->addColumn('occurrences', ['nbn_license' => $name]);
    }

    /** Drop attribution links before dropping the lookup tables. */
    public function down(): void
    {
        $occurrences = $this->db->protectIdentifiers('occurrences', true);
        foreach (['nbn_resource_id', 'nbn_provider_id'] as $column) {
            $name = $this->db->prefixTable("occurrences_{$column}");
            $index = $this->db->escapeIdentifiers($name);
            if ($this->db->DBDriver === 'SQLite3') {
                $this->db->query("DROP INDEX {$index}");
                $this->db->query("ALTER TABLE {$occurrences} DROP COLUMN {$column}");
            } else {
                $this->forge->dropForeignKey('occurrences', $name);
                $this->forge->dropColumn('occurrences', $column);
            }
        }
        if ($this->db->DBDriver === 'SQLite3') {
            $this->db->query("ALTER TABLE {$occurrences} DROP COLUMN nbn_license");
        } else {
            $this->forge->dropColumn('occurrences', 'nbn_license');
        }
        $this->forge->dropTable('nbn_resources');
        $this->forge->dropTable('nbn_providers');
    }
}
