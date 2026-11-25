<?php

namespace portalium\workspace\models;

use portalium\workspace\Module;
use yii\db\ActiveRecord;

/**
 * One line of a workspace role: the role given in one module.
 *
 * @property int $id_workspace_role_module
 * @property int $id_workspace_role
 * @property string $id_module
 * @property string $role
 */
class WorkspaceRoleModule extends ActiveRecord
{
    public static function tableName()
    {
        return Module::$tablePrefix . 'role_module';
    }

    public function rules()
    {
        return [
            [['id_workspace_role', 'id_module', 'role'], 'required'],
            [['id_workspace_role'], 'integer'],
            [['id_module', 'role'], 'string', 'max' => 32],
        ];
    }

    public function getWorkspaceRole()
    {
        return $this->hasOne(WorkspaceRole::class, ['id_workspace_role' => 'id_workspace_role']);
    }
}
