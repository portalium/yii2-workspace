<?php

use portalium\site\models\Form;
use portalium\site\Module as SiteModule;
use portalium\user\Module as UserModule;
use portalium\workspace\components\Workspace as WorkspaceComponent;
use portalium\workspace\Module;
use yii\db\Migration;
use yii\db\Query;

class m261120_000060_workspace_level_user_role extends Migration
{
    private const LEVELS = ['ws-viewer', 'ws-operator', 'ws-editor', 'ws-manager'];

    private const SETTING_MODULES = ['collection', 'dashboard', 'event', 'schedule', 'model'];

    private const OWNER_MODULES = ['collection', 'dashboard', 'event', 'schedule', 'model'];

    private const MIRROR_CAP = [
        'collection' => 'ws-editor',
        'dashboard' => 'ws-editor',
        'model' => 'ws-editor',
        'data' => 'ws-viewer',
        'event' => 'ws-viewer',
    ];

    private function backupTable(): string
    {
        return Module::$tablePrefix . 'level_user_backup';
    }

    public function up()
    {
        $backup = $this->backupTable();
        if ($this->db->getTableSchema($backup, true) === null) {
            $options = $this->db->driverName === 'mysql' ? 'CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci ENGINE=InnoDB' : null;
            $this->createTable($backup, [
                'id_level_user_backup' => $this->primaryKey(11),
                'source' => $this->string(16)->notNull(),
                'id_row' => $this->integer(11)->null(),
                'name' => $this->string(255)->null(),
            ], $options);
        }
        if ((new Query())->from($backup)->where(['source' => 'done'])->exists($this->db)) {
            return true;
        }

        $auth = Yii::$app->authManager;
        $userRoleName = (string) ((new Query())->select('value')->from(SiteModule::$tablePrefix . 'setting')
            ->where(['name' => 'site::user_role'])->scalar($this->db) ?: 'user');
        $userRole = $auth->getRole($userRoleName);
        $levelPermissions = $auth->getRole('ws-manager') === null ? [] : $auth->getPermissionsByRole('ws-manager');

        $transaction = $this->db->beginTransaction();
        try {
            $this->db->createCommand()->delete($backup)->execute();
            $this->addSettings();
            $this->addOwnerRows();
            $this->addMirroredRows();
            if ($userRole !== null) {
                foreach ($auth->getChildren($userRole->name) as $child) {
                    if ($child->type === \yii\rbac\Item::TYPE_PERMISSION && $child->ruleName === null && isset($levelPermissions[$child->name])) {
                        $auth->removeChild($userRole, $child);
                        $this->db->createCommand()->insert($backup, ['source' => 'user_child', 'name' => $userRoleName . "\t" . $child->name])->execute();
                    }
                }
            }
            $this->db->createCommand()->insert($backup, ['source' => 'done'])->execute();
            $transaction->commit();
        } catch (\Throwable $e) {
            $transaction->rollBack();
            throw $e;
        }

        return true;
    }

    private function addSettings(): void
    {
        $table = SiteModule::$tablePrefix . 'setting';
        foreach (self::SETTING_MODULES as $module) {
            $wanted = ['admin_role' => ['Workspace Admin Role', 'ws-manager'], 'default_role' => ['Workspace Default Role', 'ws-editor']];
            foreach ($wanted as $suffix => [$label, $value]) {
                $name = $module . '::workspace::' . $suffix;
                $rows = (new Query())->select(['id', 'value'])->from($table)->where(['name' => $name])->all($this->db);
                if ($rows !== []) {
                    foreach ($rows as $row) {
                        if (in_array($row['value'], self::LEVELS, true)) {
                            continue;
                        }
                        $this->db->createCommand()->insert($this->backupTable(), [
                            'source' => 'setting_value', 'id_row' => (int) $row['id'], 'name' => (string) $row['value'],
                        ])->execute();
                        $this->db->createCommand()->update($table, ['value' => $value], ['id' => $row['id']])->execute();
                    }
                    continue;
                }
                $this->db->createCommand()->insert($table, [
                    'module' => $module,
                    'name' => $name,
                    'label' => $label,
                    'value' => $value,
                    'is_preference' => 0,
                    'type' => Form::TYPE_DROPDOWNLIST,
                    'config' => json_encode([
                        'method' => [
                            'class' => WorkspaceComponent::class,
                            'name' => 'getAvailableRoles',
                            'map' => ['key' => 'name', 'value' => 'name'],
                            'params' => ['module' => $module],
                        ],
                    ]),
                ])->execute();
                $this->db->createCommand()->insert($this->backupTable(), [
                    'source' => 'setting', 'id_row' => (int) $this->db->getLastInsertID(),
                ])->execute();
            }
        }
    }

    private function addOwnerRows(): void
    {
        $members = Module::$tablePrefix . 'workspace_user';
        $owners = (new Query())->select(['w.id_workspace', 'w.id_user'])->from(['w' => Module::$tablePrefix . 'workspace'])
            ->innerJoin(['u' => UserModule::$tablePrefix . 'user'], 'u.id_user = w.id_user')->all($this->db);
        foreach ($owners as $owner) {
            $rows = (new Query())->select(['id_module', 'status'])->from($members)
                ->where(['id_workspace' => $owner['id_workspace'], 'id_user' => $owner['id_user']])->all($this->db);
            $this->fill((int) $owner['id_workspace'], (int) $owner['id_user'], $rows, array_fill_keys(self::OWNER_MODULES, 'ws-manager'));
        }
    }

    private function addMirroredRows(): void
    {
        $members = Module::$tablePrefix . 'workspace_user';
        $appRows = (new Query())->select(['id_workspace', 'id_user', 'role'])->from($members)
            ->where(['id_module' => 'app', 'role' => self::LEVELS, 'managed' => 0])->all($this->db);
        $levels = [];
        foreach ($appRows as $row) {
            $key = $row['id_workspace'] . ':' . $row['id_user'];
            $current = $levels[$key] ?? null;
            if ($current === null || array_search($row['role'], self::LEVELS, true) > array_search($current, self::LEVELS, true)) {
                $levels[$key] = $row['role'];
            }
        }
        foreach ($levels as $key => $appLevel) {
            [$idWorkspace, $idUser] = array_map('intval', explode(':', $key));
            $rows = (new Query())->select(['id_module', 'status'])->from($members)
                ->where(['id_workspace' => $idWorkspace, 'id_user' => $idUser])->all($this->db);
            $wanted = [];
            foreach (self::MIRROR_CAP as $module => $cap) {
                $wanted[$module] = self::LEVELS[min(array_search($appLevel, self::LEVELS, true), array_search($cap, self::LEVELS, true))];
            }
            $this->fill($idWorkspace, $idUser, $rows, $wanted);
        }
    }

    private function fill(int $idWorkspace, int $idUser, array $rows, array $wanted): void
    {
        $status = 0;
        $have = [];
        foreach ($rows as $row) {
            $have[(string) $row['id_module']] = true;
            $status = max($status, (int) $row['status']);
        }
        foreach ($wanted as $module => $role) {
            if (isset($have[$module])) {
                continue;
            }
            $this->db->createCommand()->insert(Module::$tablePrefix . 'workspace_user', [
                'id_workspace' => $idWorkspace,
                'id_user' => $idUser,
                'id_module' => $module,
                'role' => $role,
                'status' => $status,
                'managed' => 0,
            ])->execute();
            $this->db->createCommand()->insert($this->backupTable(), [
                'source' => 'member', 'id_row' => (int) $this->db->getLastInsertID(),
            ])->execute();
        }
    }

    public function down()
    {
        $backup = $this->backupTable();
        if ($this->db->getTableSchema($backup, true) === null) {
            return true;
        }
        $auth = Yii::$app->authManager;
        $transaction = $this->db->beginTransaction();
        try {
            foreach ((new Query())->from($backup)->orderBy('id_level_user_backup')->all($this->db) as $row) {
                if ($row['source'] === 'user_child') {
                    [$roleName, $permissionName] = explode("\t", (string) $row['name']);
                    $role = $auth->getRole($roleName);
                    $permission = $auth->getPermission($permissionName);
                    if ($role !== null && $permission !== null && !$auth->hasChild($role, $permission)) {
                        $auth->addChild($role, $permission);
                    }
                } elseif ($row['source'] === 'member') {
                    $this->db->createCommand()->delete(Module::$tablePrefix . 'workspace_user', ['id_workspace_user' => $row['id_row']])->execute();
                } elseif ($row['source'] === 'setting') {
                    $this->db->createCommand()->delete(SiteModule::$tablePrefix . 'setting', ['id' => $row['id_row']])->execute();
                } elseif ($row['source'] === 'setting_value') {
                    $this->db->createCommand()->update(SiteModule::$tablePrefix . 'setting', ['value' => $row['name']], ['id' => $row['id_row']])->execute();
                }
            }
            $transaction->commit();
        } catch (\Throwable $e) {
            $transaction->rollBack();
            throw $e;
        }
        $this->dropTable($backup);

        return true;
    }
}
