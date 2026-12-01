<?php

namespace portalium\workspace\models;

use Yii;
use portalium\user\models\User;
use portalium\workspace\components\WorkspaceRoleService;
use portalium\workspace\models\Workspace;
use portalium\workspace\Module;

/**
 * This is the model class for table "workspace_workspace_user".
 *
 * @property int $id_workspace_user
 * @property int $id_user
 * @property int $id_workspace
 * @property string $role
 * @property int $status
 * @property string $id_module
 *
 * @property Workspace $workspace
 * @property User $user
 */
class WorkspaceUser extends \yii\db\ActiveRecord
{
    const STATUS_ACTIVE = 1;
    const STATUS_INACTIVE = 0;

    /**
     * {@inheritdoc}
     */
    public static function tableName()
    {
        return Module::$tablePrefix . 'workspace_user';
    }

    /**
     * {@inheritdoc}
     */
    public function rules()
    {
        return [
            [['id_user', 'id_workspace', 'role', 'status'], 'required'],
            [['id_user', 'id_workspace', 'status'], 'integer'],
            [['role', 'id_module'], 'string', 'max' => 32],
            [['id_user'], 'exist', 'skipOnError' => true, 'targetClass' => User::class, 'targetAttribute' => ['id_user' => 'id_user']],
            [['id_workspace'], 'exist', 'skipOnError' => true, 'targetClass' => Workspace::class, 'targetAttribute' => ['id_workspace' => 'id_workspace']],
        ];
    }

    public function extraFields()
    {
        return ['workspace', 'user'];
    }

    /**
     * {@inheritdoc}
     */
    public function attributeLabels()
    {
        return [
            'id_workspace_user' => Module::t('Id Workspace User'),
            'id_user' => Module::t('Id User'),
            'id_workspace' => Module::t('Id Workspace'),
            'role' => Module::t('Role'),
            'status' => Module::t('Status'),
            'id_module' => Module::t('Id Module'),
        ];
    }

    /**
     * Gets query for [[Workspace]].
     *
     * @return \yii\db\ActiveQuery
     */
    public function getWorkspace()
    {
        return $this->hasOne(Workspace::class, ['id_workspace' => 'id_workspace']);
    }

    /**
     * Gets query for [[User]].
     *
     * @return \yii\db\ActiveQuery
     */
    public function getUser()
    {
        return $this->hasOne(User::class, ['id_user' => 'id_user']);
    }

    /**
     * {@inheritdoc}
     * getActiveWorkspaceId
     */
    public static function getActiveWorkspaceId()
    {
        $workspace = WorkspaceUser::find()
            ->where(['id_user' => Yii::$app->user->id])
            ->andWhere(['status' => WorkspaceUser::STATUS_ACTIVE])
            ->one();
        if ($workspace) {
            return $workspace->id_workspace;
        }
        return null;
    }

    public function beforeSave($insert)
    {
        if (parent::beforeSave($insert)) {
            if (!$this->isNewRecord && $this->status == self::STATUS_ACTIVE) {
                $previousStatus = $this->getOldAttribute('status');
                if ($previousStatus == self::STATUS_INACTIVE) {
                    self::updateAll(['status' => self::STATUS_INACTIVE], ['id_user' => $this->id_user]);
                    $this->status = self::STATUS_ACTIVE;
                    parent::beforeSave($insert);
                }
            }
            return true;
        }
        return false;
    }

    public function afterSave($insert, $changedAttributes)
    {
        parent::afterSave($insert, $changedAttributes);
        self::flushWorkspaceCache();
    }

    public function afterDelete()
    {
        parent::afterDelete();
        self::flushWorkspaceCache();
    }

    public static function updateAll($attributes, $condition = '', $params = [])
    {
        $rows = parent::updateAll($attributes, $condition, $params);
        self::flushWorkspaceCache();

        return $rows;
    }

    public static function deleteAll($condition = null, $params = [])
    {
        $rows = parent::deleteAll($condition, $params);
        self::flushWorkspaceCache();

        return $rows;
    }

    /**
     * Memberships changed: the workspace component must not answer from what it memoized earlier in the request.
     */
    private static function flushWorkspaceCache()
    {
        if (Yii::$app->has('workspace', true) && method_exists(Yii::$app->workspace, 'flushCache')) {
            Yii::$app->workspace->flushCache();
        }
    }

    /**
     * Önceden her sorguya gizli groupBy('id_workspace') ekleniyordu; bu, aynı çalışma alanındaki
     * satırları sessizce yutuyordu. Çalışma alanı başına tek satır isteyen sorgu groupBy'ı açıkça verir.
     */
    public static function find()
    {
        return parent::find();
    }

    public static function findNoGroupBy()
    {
        return parent::find();
    }

    /**
     * Users who have a row in any module of the workspace, id_user => username.
     */
    public static function memberUsernames($idWorkspace): array
    {
        return User::find()
            ->select(['username', 'id_user'])
            ->where(['id_user' => self::findNoGroupBy()->select('id_user')->where(['id_workspace' => (int) $idWorkspace])])
            ->orderBy(['username' => SORT_ASC])
            ->indexBy('id_user')
            ->column();
    }

    /**
     * Of the given users, the ids of those who are not members of the workspace.
     */
    public static function nonMemberIds($idWorkspace, array $userIds): array
    {
        $userIds = array_values(array_unique(array_map('intval', $userIds)));
        if ($userIds === []) {
            return [];
        }
        $memberIds = self::findNoGroupBy()
            ->select('id_user')
            ->distinct()
            ->where(['id_workspace' => (int) $idWorkspace, 'id_user' => $userIds])
            ->column();

        return array_values(array_diff($userIds, array_map('intval', $memberIds)));
    }

    /**
     * Why the last save() was refused: the id_workspace error first (where listeners put a reason about the
     * workspace), otherwise the first error of any attribute; null when there is none (a listener may refuse a row
     * by setting isValid = false without adding an error).
     */
    public function refusalMessage(): ?string
    {
        $message = $this->getFirstError('id_workspace');
        if ($message === null || $message === '') {
            $errors = $this->getFirstErrors();
            $message = $errors === [] ? null : (string) reset($errors);
        }

        return $message === '' ? null : $message;
    }

    /**
     * The user leaves a workspace on their own: every module role and workspace role they hold there is removed
     * (WorkspaceRoleService::removeMember). Their pending access requests there are dropped too, so approving one
     * later cannot bring them back. The owner cannot leave: nobody else could manage the workspace afterwards.
     * When it was the user's active workspace, the workspace component falls back to another membership.
     *
     * @return int membership rows removed; 0 when the workspace does not exist or the user is not a member
     * @throws \yii\base\UserException when the user owns the workspace
     */
    public static function leave(int $idWorkspace, int $idUser): int
    {
        $owner = Workspace::find()->select('id_user')->where(['id_workspace' => $idWorkspace])->scalar();
        if ($owner === false || $owner === null) {
            return 0;
        }
        if ((int) $owner === $idUser) {
            throw new \yii\base\UserException(Module::t('The owner cannot leave their own workspace.'));
        }

        $transaction = self::getDb()->beginTransaction();
        try {
            $removed = (new WorkspaceRoleService())->removeMember($idWorkspace, $idUser);
            if ($removed > 0) {
                WorkspaceAccessRequest::deleteAll([
                    'id_workspace' => $idWorkspace,
                    'id_user' => $idUser,
                    'status' => WorkspaceAccessRequest::STATUS_PENDING,
                ]);
            }
            $transaction->commit();
        } catch (\Throwable $e) {
            $transaction->rollBack();
            throw $e;
        }

        return $removed;
    }

    /**
     * Switches the user's active workspace: activates their rows in that workspace, deactivates
     * their rows in every other one. Does nothing if the user isn't a member of that workspace.
     */
    public static function activateWorkspace(int $idUser, int $idWorkspace): bool
    {
        $isMember = self::findNoGroupBy()->where(['id_user' => $idUser, 'id_workspace' => $idWorkspace])->exists();
        if (!$isMember) {
            return false;
        }
        self::getDb()->transaction(static function () use ($idUser, $idWorkspace) {
            self::updateAll(['status' => self::STATUS_INACTIVE], ['and', ['id_user' => $idUser], ['<>', 'id_workspace', $idWorkspace]]);
            self::updateAll(['status' => self::STATUS_ACTIVE], ['id_user' => $idUser, 'id_workspace' => $idWorkspace]);
        });

        return true;
    }
}
