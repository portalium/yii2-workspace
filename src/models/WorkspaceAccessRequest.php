<?php

namespace portalium\workspace\models;

use portalium\user\models\User;
use portalium\workspace\Module;
use yii\db\ActiveRecord;

/**
 * A member's request for a module role, made from a page they were not allowed to open.
 *
 * @property int $id_access_request
 * @property int $id_workspace
 * @property int $id_user
 * @property string $id_module
 * @property string $role
 * @property string $route
 * @property int $status
 * @property int|null $id_reviewer
 * @property string $date_create
 * @property string $date_update
 */
class WorkspaceAccessRequest extends ActiveRecord
{
    public const STATUS_PENDING = 0;
    public const STATUS_APPROVED = 1;
    public const STATUS_REJECTED = 2;

    public static function tableName()
    {
        return Module::$tablePrefix . 'access_request';
    }

    public function rules()
    {
        return [
            [['id_workspace', 'id_user', 'id_module', 'role', 'route'], 'required'],
            [['id_workspace', 'id_user', 'status', 'id_reviewer'], 'integer'],
            [['id_module'], 'string', 'max' => 64],
            [['role'], 'string', 'max' => 32],
            [['route'], 'string', 'max' => 255],
        ];
    }

    public function getUser()
    {
        return $this->hasOne(User::class, ['id_user' => 'id_user']);
    }
}
