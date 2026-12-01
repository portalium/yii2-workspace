<?php

use portalium\user\Module as UserModule;
use portalium\workspace\Module;
use yii\db\Migration;

class m261121_000020_workspace_access_request extends Migration
{
    public function safeUp()
    {
        $table = Module::$tablePrefix . 'access_request';
        if ($this->db->getTableSchema($table, true) !== null) {
            return;
        }
        $options = $this->db->driverName === 'mysql' ? 'CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci ENGINE=InnoDB' : null;
        $this->createTable($table, [
            'id_access_request' => $this->primaryKey(11),
            'id_workspace' => $this->integer(11)->notNull(),
            'id_user' => $this->integer(11)->notNull(),
            'id_module' => $this->string(64)->notNull(),
            'role' => $this->string(32)->notNull(),
            'route' => $this->string(255)->notNull(),
            'status' => $this->tinyInteger(1)->notNull()->defaultValue(0),
            'id_reviewer' => $this->integer(11)->null(),
            'date_create' => $this->dateTime()->notNull(),
            'date_update' => $this->dateTime()->notNull(),
        ], $options);
        $this->createIndex('idx_workspace_access_request_ws_status', $table, ['id_workspace', 'status']);
        $this->addForeignKey('fk_workspace_access_request_workspace', $table, 'id_workspace', Module::$tablePrefix . 'workspace', 'id_workspace', 'CASCADE');
        $this->addForeignKey('fk_workspace_access_request_user', $table, 'id_user', UserModule::$tablePrefix . 'user', 'id_user', 'CASCADE');
    }

    public function safeDown()
    {
        $table = Module::$tablePrefix . 'access_request';
        if ($this->db->getTableSchema($table, true) !== null) {
            $this->dropTable($table);
        }
    }
}
