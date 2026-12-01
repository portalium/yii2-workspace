<?php

use portalium\workspace\rbac\WorkspaceCheckRule;
use yii\db\Migration;

class m261121_000011_workspace_member_role_screen_rbac_for_workspace extends Migration
{
    private const PERMISSIONS = [
        'workspaceWebMemberIndex',
        'workspaceWebMemberSave',
        'workspaceWebMemberModuleRoles',
        'workspaceWebMemberGrantRoles',
        'workspaceWebMemberRemove',
        'workspaceWebRoleIndex',
        'workspaceWebRoleCreate',
        'workspaceWebRoleUpdate',
        'workspaceWebRoleDelete',
    ];

    public function safeUp()
    {
        $auth = Yii::$app->authManager;
        $rule = $auth->getRule((new WorkspaceCheckRule())->name);
        if ($rule === null) {
            $rule = new WorkspaceCheckRule();
            $auth->add($rule);
        }
        $role = Yii::$app->setting->getValue('site::admin_role');
        $admin = (isset($role) && $role != '') ? $auth->getRole($role) : $auth->getRole('admin');
        $user = $auth->getRole('user');
        foreach (self::PERMISSIONS as $name) {
            $base = $auth->getPermission($name);
            if ($base === null) {
                continue;
            }
            $permission = $auth->getPermission($name . 'ForWorkspace');
            if ($permission === null) {
                $permission = $auth->createPermission($name . 'ForWorkspace');
                $permission->description = $name . 'ForWorkspace';
                $permission->ruleName = $rule->name;
                $auth->add($permission);
            }
            if (!$auth->hasChild($permission, $base)) {
                $auth->addChild($permission, $base);
            }
            foreach ([$admin, $user] as $parent) {
                if ($parent !== null && !$auth->hasChild($parent, $permission)) {
                    $auth->addChild($parent, $permission);
                }
            }
        }
    }

    public function safeDown()
    {
        $auth = Yii::$app->authManager;
        foreach (self::PERMISSIONS as $name) {
            $permission = $auth->getPermission($name . 'ForWorkspace');
            if ($permission !== null) {
                $auth->remove($permission);
            }
        }
    }
}
