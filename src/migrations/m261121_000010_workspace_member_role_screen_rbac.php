<?php

use yii\db\Migration;

class m261121_000010_workspace_member_role_screen_rbac extends Migration
{
    private const PERMISSIONS = [
        'workspaceWebMemberIndex' => 'See the members of a workspace',
        'workspaceWebMemberSave' => 'Add members and change their workspace roles',
        'workspaceWebMemberModuleRoles' => 'Give module roles to a member by hand',
        'workspaceWebMemberGrantRoles' => 'Give workspace roles to several members at once',
        'workspaceWebMemberRemove' => 'Remove a member from a workspace',
        'workspaceWebRoleIndex' => 'See the workspace roles',
        'workspaceWebRoleCreate' => 'Create a workspace role',
        'workspaceWebRoleUpdate' => 'Change a workspace role',
        'workspaceWebRoleDelete' => 'Delete a workspace role',
    ];

    public function safeUp()
    {
        $auth = Yii::$app->authManager;
        $role = Yii::$app->setting->getValue('site::admin_role');
        $admin = (isset($role) && $role != '') ? $auth->getRole($role) : $auth->getRole('admin');
        foreach (self::PERMISSIONS as $name => $description) {
            $permission = $auth->getPermission($name);
            if ($permission === null) {
                $permission = $auth->createPermission($name);
                $permission->description = $description;
                $auth->add($permission);
            }
            if ($admin !== null && !$auth->hasChild($admin, $permission)) {
                $auth->addChild($admin, $permission);
            }
        }
    }

    public function safeDown()
    {
        $auth = Yii::$app->authManager;
        foreach (array_keys(self::PERMISSIONS) as $name) {
            $permission = $auth->getPermission($name);
            if ($permission !== null) {
                $auth->remove($permission);
            }
        }
    }
}
