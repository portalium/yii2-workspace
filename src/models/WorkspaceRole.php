<?php

namespace portalium\workspace\models;

use portalium\workspace\Module;
use yii\behaviors\TimestampBehavior;
use yii\db\ActiveRecord;
use yii\db\Expression;

/**
 * A named bundle of module roles. id_workspace NULL means a system-wide role offered to every workspace.
 *
 * @property int $id_workspace_role
 * @property int|null $id_workspace
 * @property string $name
 * @property string|null $description
 * @property string $date_create
 * @property string $date_update
 *
 * @property WorkspaceRoleModule[] $modules
 * @property WorkspaceMemberRole[] $memberRoles
 * @property Workspace|null $workspace
 */
class WorkspaceRole extends ActiveRecord
{
    public static function tableName()
    {
        return Module::$tablePrefix . 'role';
    }

    public function behaviors()
    {
        return [
            'timestamp' => [
                'class' => TimestampBehavior::class,
                'attributes' => [
                    ActiveRecord::EVENT_BEFORE_INSERT => ['date_create', 'date_update'],
                    ActiveRecord::EVENT_BEFORE_UPDATE => ['date_update'],
                ],
                'value' => new Expression('NOW()'),
            ],
        ];
    }

    public function rules()
    {
        return [
            [['name'], 'trim'],
            [['name'], 'required'],
            [['name'], 'string', 'max' => 64],
            [['description'], 'string', 'max' => 255],
            [['id_workspace'], 'integer'],
            [['id_workspace'], 'exist', 'skipOnEmpty' => true, 'targetClass' => Workspace::class, 'targetAttribute' => ['id_workspace' => 'id_workspace']],
            [['name'], 'unique', 'targetAttribute' => ['name', 'id_workspace'], 'message' => Module::t('A workspace role with this name already exists.')],
        ];
    }

    public function attributeLabels()
    {
        return [
            'id_workspace_role' => Module::t('ID'),
            'id_workspace' => Module::t('Workspace'),
            'name' => Module::t('Name'),
            'description' => Module::t('Description'),
            'date_create' => Module::t('Date Create'),
            'date_update' => Module::t('Date Update'),
        ];
    }

    public function isSystem(): bool
    {
        return $this->id_workspace === null;
    }

    /**
     * True when this role may be used in the given workspace: system roles everywhere, others only in their own.
     */
    public function isUsableIn(int $idWorkspace): bool
    {
        return $this->isSystem() || (int) $this->id_workspace === $idWorkspace;
    }

    /**
     * @return array<string,string> id_module => role
     */
    public function moduleRoles(): array
    {
        $map = [];
        foreach ($this->modules as $row) {
            $map[$row->id_module] = $row->role;
        }
        ksort($map);

        return $map;
    }

    /**
     * Display name of a module (its Module::$name), the id when the module is not loaded.
     */
    public static function moduleLabel(?string $idModule): string
    {
        if ($idModule === null || $idModule === '') {
            return '-';
        }
        $module = \Yii::$app->getModule($idModule);

        return ucfirst(($module !== null && isset($module::$name)) ? (string) $module::$name : $idModule);
    }

    /**
     * "Flow · developer, Data · user" for lists.
     */
    public function moduleRolesText(): string
    {
        $parts = [];
        foreach ($this->moduleRoles() as $module => $role) {
            $parts[] = self::moduleLabel($module) . ' · ' . $role;
        }

        return implode(', ', $parts);
    }

    /**
     * Module labels grouped by role, strongest workspace level first: ['ws-manager' => ['App', 'Flow'], ...].
     *
     * @return array<string,string[]>
     */
    public function modulesByRole(): array
    {
        $groups = [];
        foreach ($this->moduleRoles() as $module => $role) {
            $groups[$role][] = self::moduleLabel($module);
        }
        $order = ['ws-manager' => 0, 'ws-editor' => 1, 'ws-operator' => 2, 'ws-viewer' => 3];
        uksort($groups, static fn (string $a, string $b) => [$order[$a] ?? 9, $a] <=> [$order[$b] ?? 9, $b]);
        foreach ($groups as &$labels) {
            sort($labels, SORT_NATURAL | SORT_FLAG_CASE);
        }

        return $groups;
    }

    public function getModules()
    {
        return $this->hasMany(WorkspaceRoleModule::class, ['id_workspace_role' => 'id_workspace_role']);
    }

    public function getMemberRoles()
    {
        return $this->hasMany(WorkspaceMemberRole::class, ['id_workspace_role' => 'id_workspace_role']);
    }

    public function getWorkspace()
    {
        return $this->hasOne(Workspace::class, ['id_workspace' => 'id_workspace']);
    }

    /**
     * System roles and the roles of the given workspace, system ones first.
     */
    public static function findUsableIn(int $idWorkspace)
    {
        return static::find()
            ->where(['or', ['id_workspace' => null], ['id_workspace' => $idWorkspace]])
            ->orderBy([new Expression('id_workspace IS NULL DESC'), 'name' => SORT_ASC]);
    }
}
