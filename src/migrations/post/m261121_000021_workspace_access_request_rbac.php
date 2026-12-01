<?php

use yii\db\Migration;

class m261121_000021_workspace_access_request_rbac extends Migration
{
    private const PERMISSION = 'workspaceWebAccessRequestCreate';

    private const LEVEL = 'ws-editor';

    public function safeUp()
    {
        $auth = Yii::$app->authManager;
        $role = Yii::$app->setting->getValue('site::admin_role');
        $admin = (isset($role) && $role != '') ? $auth->getRole($role) : $auth->getRole('admin');
        $permission = $auth->getPermission(self::PERMISSION);
        if ($permission === null) {
            $permission = $auth->createPermission(self::PERMISSION);
            $permission->description = 'Ask the workspace for access to a page';
            $auth->add($permission);
        }
        if ($admin !== null && !$auth->hasChild($admin, $permission)) {
            $auth->addChild($admin, $permission);
        }
        $level = $auth->getRole(self::LEVEL);
        if ($level === null) {
            throw new \RuntimeException('Role ' . self::LEVEL . ' is missing; run m261120_000030_workspace_level_rbac first.');
        }
        if (!$auth->hasChild($level, $permission)) {
            $auth->addChild($level, $permission);
        }
    }

    public function safeDown()
    {
        $auth = Yii::$app->authManager;
        $permission = $auth->getPermission(self::PERMISSION);
        if ($permission !== null) {
            $auth->remove($permission);
        }
    }
}
