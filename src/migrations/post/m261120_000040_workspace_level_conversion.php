<?php

use portalium\site\Module as SiteModule;
use portalium\user\Module as UserModule;
use portalium\workspace\Module;
use yii\base\InvalidCallException;
use yii\db\Migration;
use yii\db\Query;

class m261120_000040_workspace_level_conversion extends Migration
{
    private const LEVELS = ['ws-viewer', 'ws-operator', 'ws-editor', 'ws-manager'];

    private const LEVEL_MODULES = [
        'app', 'flow', 'ide', 'model', 'data', 'storage', 'collection', 'dashboard', 'screen', 'device',
        'environment', 'deployment', 'console', 'store', 'schedule', 'event', 'task',
    ];

    private const MAP = [
        'app' => ['manager' => 'ws-manager', 'developer' => 'ws-editor', 'editor' => 'ws-editor'],
        'flow' => ['developer' => 'ws-manager', 'user' => 'ws-editor', 'manager' => 'ws-manager', 'editor' => 'ws-editor'],
        'collection' => ['admin' => 'ws-manager'],
        'dashboard' => ['admin' => 'ws-manager'],
        'data' => ['admin' => 'ws-manager', 'user' => 'ws-operator'],
        'storage' => ['admin' => 'ws-manager', 'user' => 'ws-editor'],
        'screen' => ['admin' => 'ws-manager', 'user' => 'ws-editor'],
        'model' => ['manager' => 'ws-manager', 'developer' => 'ws-editor'],
        'environment' => ['admin' => 'ws-manager', 'manager' => 'ws-manager'],
        'ide' => ['manager' => 'ws-manager', 'developer' => 'ws-editor', 'editor' => 'ws-editor'],
        'store' => ['manager' => 'ws-manager', 'developer' => 'ws-editor', 'editor' => 'ws-editor'],
        'console' => [
            'admin' => 'ws-manager', 'manager' => 'ws-manager', 'developer' => 'ws-editor', 'editor' => 'ws-editor',
            'user' => 'ws-editor',
        ],
        'deployment' => [
            'admin' => 'ws-manager', 'manager' => 'ws-manager', 'developer' => 'ws-editor', 'editor' => 'ws-editor',
        ],
        'device' => ['device-manage' => 'ws-manager'],
        'task' => ['admin' => 'ws-manager', 'user' => 'ws-operator'],
    ];

    private array $map = [];

    private function backupTable(): string
    {
        return Module::$tablePrefix . 'level_backup';
    }

    private function settingTable(): string
    {
        return SiteModule::$tablePrefix . 'setting';
    }

    public function up()
    {
        $backup = $this->backupTable();
        if ($this->db->getTableSchema($backup, true) === null) {
            $options = $this->db->driverName === 'mysql' ? 'CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci ENGINE=InnoDB' : null;
            $this->createTable($backup, [
                'id_level_backup' => $this->primaryKey(11),
                'source' => $this->string(16)->notNull(),
                'id_row' => $this->integer(11)->null(),
                'name' => $this->string(255)->null(),
                'role' => $this->string(32)->null(),
                'value' => $this->text()->null(),
                'id_user' => $this->integer(11)->null(),
                'id_workspace' => $this->integer(11)->null(),
                'id_module' => $this->string(255)->null(),
                'status' => $this->tinyInteger(1)->null(),
                'managed' => $this->tinyInteger(1)->null(),
                'deleted' => $this->tinyInteger(1)->notNull()->defaultValue(0),
            ], $options);
        }
        if ((new Query())->from($backup)->where(['source' => 'done'])->exists($this->db)) {
            return true;
        }

        $transaction = $this->db->beginTransaction();
        try {
            $this->delete($backup);
            $this->map = $this->resolveMap();
            $prefix = Module::$tablePrefix;
            $this->convertMembers($prefix . 'workspace_user');
            $this->convertColumn('invitation', $prefix . 'invitation_role', 'id_invitation_role', 'module');
            $this->convertColumn('role_module', $prefix . 'role_module', 'id_workspace_role_module', 'id_module');
            $this->convertSettings();
            $this->insert($backup, ['source' => 'done']);
            $transaction->commit();
        } catch (\Throwable $e) {
            $transaction->rollBack();
            throw $e;
        }

        return true;
    }

    private function resolveMap(): array
    {
        $map = self::MAP;
        foreach (array_keys($map) as $module) {
            $adminRole = (new Query())->select('value')->from($this->settingTable())
                ->where(['name' => $module . '::workspace::admin_role'])->orderBy('id')->scalar($this->db);
            if (is_string($adminRole) && isset($map[$module][$adminRole])) {
                $map[$module][$adminRole] = 'ws-manager';
            }
        }

        return $map;
    }

    private function convertMembers(string $table): void
    {
        $rows = (new Query())->from($table)->where($this->mappedCondition('id_module'))->all($this->db);
        $backupRows = [];
        foreach ($rows as $row) {
            $backupRows[] = ['member', $row['id_workspace_user'], $row['role'], $row['id_user'], $row['id_workspace'],
                $row['id_module'], $row['status'], $row['managed']];
        }
        foreach (array_chunk($backupRows, 500) as $chunk) {
            $this->db->createCommand()->batchInsert(
                $this->backupTable(),
                ['source', 'id_row', 'role', 'id_user', 'id_workspace', 'id_module', 'status', 'managed'],
                $chunk
            )->execute();
        }
        foreach ($this->map as $module => $roles) {
            foreach ($roles as $old => $new) {
                $this->db->createCommand()->update($table, ['role' => $new], ['id_module' => $module, 'role' => $old])->execute();
            }
        }

        $groups = (new Query())
            ->select(['id_workspace', 'id_user', 'id_module', 'role', 'keep' => 'MIN(id_workspace_user)',
                'status' => 'MAX(status)', 'managed' => 'MIN(managed)'])
            ->from($table)
            ->where(['role' => self::LEVELS])
            ->groupBy(['id_workspace', 'id_user', 'id_module', 'role'])
            ->having('COUNT(*) > 1')
            ->all($this->db);
        foreach ($groups as $group) {
            $duplicates = ['and',
                ['id_workspace' => $group['id_workspace'], 'id_user' => $group['id_user'],
                    'id_module' => $group['id_module'], 'role' => $group['role']],
                ['<>', 'id_workspace_user', $group['keep']],
            ];
            $ids = (new Query())->select('id_workspace_user')->from($table)->where($duplicates)->column($this->db);
            $this->db->createCommand()->update(
                $this->backupTable(),
                ['deleted' => 1],
                ['source' => 'member', 'id_row' => $ids]
            )->execute();
            $this->db->createCommand()->update(
                $table,
                ['status' => $group['status'], 'managed' => $group['managed']],
                ['id_workspace_user' => $group['keep']]
            )->execute();
            $this->db->createCommand()->delete($table, $duplicates)->execute();
        }
    }

    private function convertColumn(string $source, string $table, string $pk, string $moduleColumn): void
    {
        if ($this->db->getTableSchema($table, true) === null) {
            return;
        }
        $rows = (new Query())->from($table)->where($this->mappedCondition($moduleColumn))->all($this->db);
        foreach ($rows as $row) {
            $this->db->createCommand()->insert($this->backupTable(), [
                'source' => $source,
                'id_row' => $row[$pk],
                'role' => $row['role'],
                'id_module' => $row[$moduleColumn],
            ])->execute();
            $this->db->createCommand()->update(
                $table,
                ['role' => $this->map[$row[$moduleColumn]][$row['role']]],
                [$pk => $row[$pk]]
            )->execute();
        }
    }

    private function convertSettings(): void
    {
        $setting = $this->settingTable();
        $names = ['workspace::available_roles'];
        foreach (array_keys($this->map) as $module) {
            $names[] = $module . '::workspace::admin_role';
            $names[] = $module . '::workspace::default_role';
        }
        $rows = (new Query())->select(['id', 'name', 'value'])->from($setting)->where(['name' => $names])
            ->orderBy('id')->all($this->db);
        foreach ($rows as $row) {
            $this->db->createCommand()->insert($this->backupTable(), [
                'source' => 'setting', 'id_row' => $row['id'], 'name' => $row['name'], 'value' => $row['value'],
            ])->execute();
            $value = $row['value'];
            if ($row['name'] === 'workspace::available_roles') {
                $available = json_decode((string) $value, true) ?: [];
                foreach (self::LEVEL_MODULES as $module) {
                    $available[$module] = self::LEVELS;
                }
                $this->db->createCommand()->update($setting, ['value' => json_encode($available)], ['id' => $row['id']])->execute();
                continue;
            }
            $module = explode('::', $row['name'])[0];
            if (isset($this->map[$module][$value])) {
                $this->db->createCommand()->update($setting, ['value' => $this->map[$module][$value]], ['id' => $row['id']])->execute();
            } elseif (!in_array($value, self::LEVELS, true)) {
                echo "    > warning: {$row['name']} (id {$row['id']}) keeps '{$value}', it is not in the conversion map\n";
            }
        }
    }

    private function mappedCondition(string $moduleColumn): array
    {
        $condition = ['or'];
        foreach ($this->map as $module => $roles) {
            $condition[] = [$moduleColumn => $module, 'role' => array_keys($roles)];
        }

        return $condition;
    }

    public function down()
    {
        $prefix = Module::$tablePrefix;
        $backup = $this->backupTable();
        if ($this->db->getTableSchema($backup, true) === null) {
            return true;
        }
        $members = $prefix . 'workspace_user';
        $converted = (new Query())->select('id_row')->from($backup)->where(['source' => 'member']);
        $later = (new Query())->from($members)
            ->where(['role' => self::LEVELS])
            ->andWhere(['not in', 'id_workspace_user', $converted])
            ->count('*', $this->db);
        if ($later > 0) {
            throw new InvalidCallException("$later member rows got a ws-* role after the conversion; restore them by hand before reverting.");
        }

        $transaction = $this->db->beginTransaction();
        try {
            foreach ((new Query())->from($backup)->orderBy('id_level_backup')->all($this->db) as $row) {
                $this->restore($row, $prefix, $members);
            }
            $transaction->commit();
        } catch (\Throwable $e) {
            $transaction->rollBack();
            throw $e;
        }
        $this->dropTable($backup);

        return true;
    }

    private function restore(array $row, string $prefix, string $members): void
    {
        $command = $this->db->createCommand();
        if ($row['source'] === 'member') {
            $exists = (new Query())->from($members)->where(['id_workspace_user' => $row['id_row']])->exists($this->db);
            if ($exists) {
                $command->update(
                    $members,
                    ['role' => $row['role'], 'status' => $row['status'], 'managed' => $row['managed']],
                    ['id_workspace_user' => $row['id_row']]
                )->execute();
            } elseif (
                (int) $row['deleted'] === 1
                && (new Query())->from($prefix . 'workspace')->where(['id_workspace' => $row['id_workspace']])->exists($this->db)
                && (new Query())->from(UserModule::$tablePrefix . 'user')->where(['id_user' => $row['id_user']])->exists($this->db)
            ) {
                $command->insert($members, [
                    'id_workspace_user' => $row['id_row'], 'id_user' => $row['id_user'],
                    'id_workspace' => $row['id_workspace'], 'role' => $row['role'], 'status' => $row['status'],
                    'id_module' => $row['id_module'], 'managed' => $row['managed'],
                ])->execute();
            }
        } elseif ($row['source'] === 'invitation') {
            $command->update($prefix . 'invitation_role', ['role' => $row['role']], ['id_invitation_role' => $row['id_row']])->execute();
        } elseif ($row['source'] === 'role_module') {
            $command->update($prefix . 'role_module', ['role' => $row['role']], ['id_workspace_role_module' => $row['id_row']])->execute();
        } elseif ($row['source'] === 'setting') {
            $command->update($this->settingTable(), ['value' => $row['value']], ['id' => $row['id_row']])->execute();
        }
    }
}
