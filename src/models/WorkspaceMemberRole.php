<?php

namespace portalium\workspace\models;

use portalium\user\models\User;
use portalium\workspace\Module;
use yii\db\ActiveRecord;

/**
 * A workspace role held by a member in one workspace.
 *
 * @property int $id_workspace_member_role
 * @property int $id_workspace
 * @property int $id_user
 * @property int $id_workspace_role
 * @property string $date_create
 */
class WorkspaceMemberRole extends ActiveRecord
{
    public static function tableName()
    {
        return Module::$tablePrefix . 'member_role';
    }

    public function rules()
    {
        return [
            [['id_workspace', 'id_user', 'id_workspace_role'], 'required'],
            [['id_workspace', 'id_user', 'id_workspace_role'], 'integer'],
        ];
    }

    public function getWorkspaceRole()
    {
        return $this->hasOne(WorkspaceRole::class, ['id_workspace_role' => 'id_workspace_role']);
    }

    public function getUser()
    {
        return $this->hasOne(User::class, ['id_user' => 'id_user']);
    }
}
