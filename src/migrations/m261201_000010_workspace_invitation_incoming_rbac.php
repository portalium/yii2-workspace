<?php

use yii\db\Migration;

class m261201_000010_workspace_invitation_incoming_rbac extends Migration
{
    private const PERMISSION = 'workspaceApiInvitationIncoming';

    public function safeUp()
    {
        $auth = Yii::$app->authManager;
        $role = Yii::$app->setting->getValue('site::admin_role');
        $admin = (isset($role) && $role != '') ? $auth->getRole($role) : $auth->getRole('admin');
        $permission = $auth->getPermission(self::PERMISSION);
        if ($permission === null) {
            $permission = $auth->createPermission(self::PERMISSION);
            $permission->description = 'List the pending invitations sent to the user\'s own email via API';
            $auth->add($permission);
        }
        if ($admin !== null && !$auth->hasChild($admin, $permission)) {
            $auth->addChild($admin, $permission);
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
