<?php

use portalium\workspace\Module;
use yii\db\Migration;
use yii\db\Query;

class m261120_000050_workspace_level_system_roles extends Migration
{
    private const ROLES = [
        'Manager' => [
            'description' => 'Manages every module of the workspace',
            'modules' => [
                'app' => 'ws-manager', 'flow' => 'ws-manager', 'ide' => 'ws-manager', 'model' => 'ws-manager',
                'data' => 'ws-manager', 'storage' => 'ws-manager', 'collection' => 'ws-manager',
                'dashboard' => 'ws-manager', 'screen' => 'ws-manager', 'device' => 'ws-manager',
                'environment' => 'ws-manager', 'deployment' => 'ws-manager', 'console' => 'ws-manager',
                'store' => 'ws-manager', 'schedule' => 'ws-manager', 'event' => 'ws-manager', 'task' => 'ws-manager',
                'subscription' => 'admin',
            ],
        ],
        'Viewer' => [
            'description' => 'Sees apps, dashboards, screens and events',
            'modules' => [
                'app' => 'ws-viewer', 'collection' => 'ws-viewer', 'dashboard' => 'ws-viewer',
                'screen' => 'ws-viewer', 'event' => 'ws-viewer',
            ],
        ],
    ];

    public function safeUp()
    {
        $roleTable = Module::$tablePrefix . 'role';
        $moduleTable = Module::$tablePrefix . 'role_module';
        if ($this->db->getTableSchema($roleTable, true) === null) {
            return;
        }
        $now = date('Y-m-d H:i:s');
        foreach (self::ROLES as $name => $role) {
            $exists = (new Query())->from($roleTable)->where(['id_workspace' => null, 'name' => $name])->exists($this->db);
            if ($exists) {
                continue;
            }
            $this->insert($roleTable, [
                'id_workspace' => null,
                'name' => $name,
                'description' => $role['description'],
                'date_create' => $now,
                'date_update' => $now,
            ]);
            $id = (int) $this->db->getLastInsertID();
            foreach ($role['modules'] as $module => $moduleRole) {
                $this->insert($moduleTable, ['id_workspace_role' => $id, 'id_module' => $module, 'role' => $moduleRole]);
            }
        }
    }

    public function safeDown()
    {
        $roleTable = Module::$tablePrefix . 'role';
        $used = (new Query())->select('id_workspace_role')->from(Module::$tablePrefix . 'member_role');
        $this->delete($roleTable, ['and',
            ['id_workspace' => null, 'name' => array_keys(self::ROLES)],
            ['not in', 'id_workspace_role', $used],
        ]);
    }
}
