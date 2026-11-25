<?php

use portalium\user\Module as UserModule;
use portalium\workspace\Module;
use yii\db\Migration;

class m261120_000010_workspace_roles extends Migration
{
    public function safeUp()
    {
        $prefix = Module::$tablePrefix;
        $options = $this->db->driverName === 'mysql' ? 'CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci ENGINE=InnoDB' : null;

        if ($this->db->getTableSchema($prefix . 'role', true) === null) {
            $this->createTable($prefix . 'role', [
                'id_workspace_role' => $this->primaryKey(11),
                'id_workspace' => $this->integer(11)->null(),
                'name' => $this->string(64)->notNull(),
                'description' => $this->string(255)->null(),
                'date_create' => $this->dateTime()->notNull(),
                'date_update' => $this->dateTime()->notNull(),
            ], $options);
            $this->createIndex('idx_workspace_role_id_workspace', $prefix . 'role', 'id_workspace');
            $this->addForeignKey(
                'fk_workspace_role_workspace',
                $prefix . 'role',
                'id_workspace',
                $prefix . 'workspace',
                'id_workspace',
                'CASCADE'
            );
        }

        if ($this->db->getTableSchema($prefix . 'role_module', true) === null) {
            $this->createTable($prefix . 'role_module', [
                'id_workspace_role_module' => $this->primaryKey(11),
                'id_workspace_role' => $this->integer(11)->notNull(),
                'id_module' => $this->string(32)->notNull(),
                'role' => $this->string(32)->notNull(),
            ], $options);
            $this->createIndex('ux_workspace_role_module', $prefix . 'role_module', ['id_workspace_role', 'id_module'], true);
            $this->addForeignKey(
                'fk_workspace_role_module_role',
                $prefix . 'role_module',
                'id_workspace_role',
                $prefix . 'role',
                'id_workspace_role',
                'CASCADE'
            );
        }

        if ($this->db->getTableSchema($prefix . 'member_role', true) === null) {
            $this->createTable($prefix . 'member_role', [
                'id_workspace_member_role' => $this->primaryKey(11),
                'id_workspace' => $this->integer(11)->notNull(),
                'id_user' => $this->integer(11)->notNull(),
                'id_workspace_role' => $this->integer(11)->notNull(),
                'date_create' => $this->dateTime()->notNull(),
            ], $options);
            $this->createIndex('ux_workspace_member_role', $prefix . 'member_role', ['id_workspace', 'id_user', 'id_workspace_role'], true);
            $this->createIndex('idx_workspace_member_role_role', $prefix . 'member_role', 'id_workspace_role');
            $this->addForeignKey(
                'fk_workspace_member_role_workspace',
                $prefix . 'member_role',
                'id_workspace',
                $prefix . 'workspace',
                'id_workspace',
                'CASCADE'
            );
            $this->addForeignKey(
                'fk_workspace_member_role_user',
                $prefix . 'member_role',
                'id_user',
                UserModule::$tablePrefix . 'user',
                'id_user',
                'CASCADE'
            );
            $this->addForeignKey(
                'fk_workspace_member_role_role',
                $prefix . 'member_role',
                'id_workspace_role',
                $prefix . 'role',
                'id_workspace_role',
                'CASCADE'
            );
        }

        $userTable = $this->db->getTableSchema($prefix . 'workspace_user', true);
        if ($userTable !== null && !isset($userTable->columns['managed'])) {
            $this->addColumn($prefix . 'workspace_user', 'managed', $this->tinyInteger(1)->notNull()->defaultValue(0));
        }
    }

    public function safeDown()
    {
        $prefix = Module::$tablePrefix;
        $userTable = $this->db->getTableSchema($prefix . 'workspace_user', true);
        if ($userTable !== null && isset($userTable->columns['managed'])) {
            $this->dropColumn($prefix . 'workspace_user', 'managed');
        }
        foreach (['member_role', 'role_module', 'role'] as $table) {
            if ($this->db->getTableSchema($prefix . $table, true) !== null) {
                $this->dropTable($prefix . $table);
            }
        }
    }
}
