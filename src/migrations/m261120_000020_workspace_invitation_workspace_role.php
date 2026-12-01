<?php

use portalium\workspace\Module;
use yii\db\Migration;

class m261120_000020_workspace_invitation_workspace_role extends Migration
{
    public function safeUp()
    {
        $prefix = Module::$tablePrefix;
        if ($this->db->getTableSchema($prefix . 'invitation_workspace_role', true) !== null) {
            return;
        }
        $options = $this->db->driverName === 'mysql' ? 'CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci ENGINE=InnoDB' : null;
        $this->createTable($prefix . 'invitation_workspace_role', [
            'id_invitation_workspace_role' => $this->primaryKey(11),
            'id_invitation' => $this->integer(11)->notNull(),
            'id_workspace_role' => $this->integer(11)->notNull(),
        ], $options);
        $this->createIndex('ux_invitation_workspace_role', $prefix . 'invitation_workspace_role', ['id_invitation', 'id_workspace_role'], true);
        $this->createIndex('idx_invitation_workspace_role_role', $prefix . 'invitation_workspace_role', 'id_workspace_role');
        $this->addForeignKey(
            'fk_invitation_workspace_role_invitation',
            $prefix . 'invitation_workspace_role',
            'id_invitation',
            $prefix . 'invitation',
            'id_invitation',
            'CASCADE'
        );
        $this->addForeignKey(
            'fk_invitation_workspace_role_role',
            $prefix . 'invitation_workspace_role',
            'id_workspace_role',
            $prefix . 'role',
            'id_workspace_role',
            'CASCADE'
        );
    }

    public function safeDown()
    {
        if ($this->db->getTableSchema(Module::$tablePrefix . 'invitation_workspace_role', true) !== null) {
            $this->dropTable(Module::$tablePrefix . 'invitation_workspace_role');
        }
    }
}
