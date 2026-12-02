<?php

namespace portalium\workspace\components;

use portalium\site\models\Setting;
use portalium\workspace\models\Workspace;
use portalium\workspace\models\WorkspaceMemberRole;
use portalium\workspace\models\WorkspaceRole;
use portalium\workspace\models\WorkspaceRoleModule;
use portalium\workspace\models\WorkspaceUser;
use portalium\workspace\Module;
use Yii;
use yii\base\UserException;
use yii\db\IntegrityException;

/**
 * Writes workspace roles down to module roles (workspace_workspace_user).
 *
 * A member's module roles are the union of the module roles of the workspace roles they hold. Rows written here carry
 * managed = 1; rows given by hand or by other modules keep managed = 0 and are never deleted by a sync.
 * Access checks (Workspace::can()) keep reading workspace_workspace_user only.
 */
class WorkspaceRoleService
{
    /**
     * Saves a role with its module roles and re-syncs every member holding it.
     *
     * @param array<string,string|null> $moduleRoles id_module => role; empty values mean "no access in this module"
     * @throws UserException when a module role is not allowed or the role has no module role at all
     */
    public function saveRole(WorkspaceRole $role, array $moduleRoles): bool
    {
        $moduleRoles = $this->normalizeModuleRoles($moduleRoles);
        if (!$role->validate()) {
            return false;
        }

        $unchanged = !$role->isNewRecord && $role->moduleRoles() === $moduleRoles;
        $db = WorkspaceRole::getDb();
        $transaction = $db->beginTransaction();
        try {
            if (!$role->save(false)) {
                $transaction->rollBack();
                return false;
            }
            WorkspaceRoleModule::deleteAll(['id_workspace_role' => $role->id_workspace_role]);
            $rows = [];
            foreach ($moduleRoles as $module => $moduleRole) {
                $rows[] = [$role->id_workspace_role, $module, $moduleRole];
            }
            $db->createCommand()->batchInsert(WorkspaceRoleModule::tableName(), ['id_workspace_role', 'id_module', 'role'], $rows)->execute();
            unset($role->modules);

            if (!$unchanged) {
                foreach ($this->holders((int) $role->id_workspace_role) as [$idWorkspace, $idUser]) {
                    $this->sync($idWorkspace, $idUser);
                }
            }
            $transaction->commit();
        } catch (\Throwable $e) {
            $transaction->rollBack();
            throw $e;
        }

        return true;
    }

    /**
     * Deletes a role; members who held it lose the module roles no other workspace role of theirs gives.
     */
    public function deleteRole(WorkspaceRole $role): void
    {
        $holders = $this->holders((int) $role->id_workspace_role);
        $transaction = WorkspaceRole::getDb()->beginTransaction();
        try {
            WorkspaceMemberRole::deleteAll(['id_workspace_role' => $role->id_workspace_role]);
            WorkspaceRoleModule::deleteAll(['id_workspace_role' => $role->id_workspace_role]);
            $role->delete();
            foreach ($holders as [$idWorkspace, $idUser]) {
                $this->sync($idWorkspace, $idUser);
            }
            $transaction->commit();
        } catch (\Throwable $e) {
            $transaction->rollBack();
            throw $e;
        }
    }

    /**
     * Replaces the workspace roles a user holds in a workspace and writes their module roles.
     * Used both to add a new member and to change an existing member's roles.
     *
     * @param int[] $roleIds
     * @throws UserException when a role does not exist or belongs to another workspace
     */
    public function setMemberRoles(int $idWorkspace, int $idUser, array $roleIds): void
    {
        $roleIds = array_values(array_unique(array_map('intval', $roleIds)));
        $found = $roleIds === [] ? [] : WorkspaceRole::findUsableIn($idWorkspace)
            ->select('id_workspace_role')
            ->andWhere(['id_workspace_role' => $roleIds])
            ->column();
        if (count($found) !== count($roleIds)) {
            throw new UserException(Module::t('The selected workspace role cannot be used in this workspace.'));
        }

        $transaction = WorkspaceMemberRole::getDb()->beginTransaction();
        try {
            WorkspaceMemberRole::deleteAll([
                'and',
                ['id_workspace' => $idWorkspace, 'id_user' => $idUser],
                ['not in', 'id_workspace_role', $roleIds === [] ? [0] : $roleIds],
            ]);
            $held = WorkspaceMemberRole::find()
                ->select('id_workspace_role')
                ->where(['id_workspace' => $idWorkspace, 'id_user' => $idUser])
                ->column();
            $now = date('Y-m-d H:i:s');
            foreach (array_diff($roleIds, array_map('intval', $held)) as $idRole) {
                try {
                    WorkspaceMemberRole::getDb()->createCommand()->insert(WorkspaceMemberRole::tableName(), [
                        'id_workspace' => $idWorkspace,
                        'id_user' => $idUser,
                        'id_workspace_role' => $idRole,
                        'date_create' => $now,
                    ])->execute();
                } catch (IntegrityException $e) {
                    continue;
                }
            }
            $this->sync($idWorkspace, $idUser, true);
            $transaction->commit();
        } catch (\Throwable $e) {
            $transaction->rollBack();
            throw $e;
        }
    }

    /**
     * Module roles a member holds in a workspace, split by origin: given by hand (managed = 0) and written by their
     * workspace roles.
     *
     * @return array{hand:array<string,string[]>,given:array<string,string[]>} id_module => roles
     */
    public function memberModuleRoles(int $idWorkspace, int $idUser): array
    {
        $result = ['hand' => [], 'given' => []];
        $rows = WorkspaceUser::findNoGroupBy()
            ->select(['id_module', 'role', 'managed'])
            ->where(['id_workspace' => $idWorkspace, 'id_user' => $idUser])
            ->asArray()
            ->all();
        foreach ($rows as $row) {
            if ((int) $row['managed'] !== 1) {
                $result['hand'][(string) $row['id_module']][] = (string) $row['role'];
            }
        }
        foreach ($this->wantedModuleRoles($idWorkspace, $idUser) as [$module, $role]) {
            $result['given'][(string) $module][] = (string) $role;
        }

        return $result;
    }

    /**
     * Sets the module roles a member holds by hand (managed = 0), one role per module; modules left out of the list
     * are not touched, an empty value takes the hand-given role of that module away. Roles written by the member's
     * workspace roles stay as they are; choosing such a role by hand keeps it even if the workspace role is dropped.
     * The owner keeps the module's workspace admin role, and a member is never emptied out here (Remove does that).
     *
     * @param array<string,string|null> $moduleRoles id_module => role
     * @throws UserException
     */
    public function setHandModuleRoles(int $idWorkspace, int $idUser, array $moduleRoles): void
    {
        $where = ['id_workspace' => $idWorkspace, 'id_user' => $idUser];
        $rows = WorkspaceUser::findNoGroupBy()->where($where)->all();
        $hasLinks = WorkspaceMemberRole::find()->where($where)->exists();
        if ($rows === [] && !$hasLinks) {
            throw new UserException(Module::t('Only members of this workspace can be given a role here. To add someone new, send an invitation.'));
        }

        $wanted = [];
        foreach ($moduleRoles as $module => $role) {
            $module = (string) $module;
            $role = $role === null ? '' : (string) $role;
            if ($role !== '' && !Yii::$app->workspace->isAvailableRole($module, $role)) {
                throw new UserException(Module::t('Role {role} is not available in module {module}.', [
                    'role' => $role,
                    'module' => WorkspaceRole::moduleLabel($module),
                ]));
            }
            $wanted[$module] = $role;
        }

        $given = $this->wantedModuleRoles($idWorkspace, $idUser);
        foreach ($wanted as $module => $role) {
            if ($role === '' || !isset($given[self::key($module, $role)])) {
                continue;
            }
            $alreadyByHand = false;
            foreach ($rows as $row) {
                if ($row->id_module === $module && $row->role === $role && (int) $row->managed === 0) {
                    $alreadyByHand = true;
                }
            }
            if (!$alreadyByHand) {
                throw new UserException(Module::t('{module} · {role} already comes from a workspace role. Leave it as None.', [
                    'module' => WorkspaceRole::moduleLabel($module),
                    'role' => $role,
                ]));
            }
        }
        $owner = (int) Workspace::find()->select('id_user')->where(['id_workspace' => $idWorkspace])->scalar();
        if ($owner === $idUser) {
            foreach ($wanted as $module => $role) {
                $adminRole = self::adminRole($module);
                $holdsAdmin = false;
                foreach ($rows as $row) {
                    if ($row->id_module === $module && $row->role === $adminRole && (int) $row->managed === 0) {
                        $holdsAdmin = true;
                    }
                }
                if ($adminRole !== '' && $holdsAdmin && $role !== $adminRole && !isset($given[self::key($module, $adminRole)])) {
                    throw new UserException(Module::t('The owner keeps the {role} role in {module}.', [
                        'role' => $adminRole,
                        'module' => WorkspaceRole::moduleLabel($module),
                    ]));
                }
            }
        }

        $status = WorkspaceUser::STATUS_INACTIVE;
        foreach ($rows as $row) {
            if ((int) $row->status === WorkspaceUser::STATUS_ACTIVE) {
                $status = WorkspaceUser::STATUS_ACTIVE;
            }
        }

        $transaction = WorkspaceUser::getDb()->beginTransaction();
        try {
            foreach ($wanted as $module => $role) {
                $kept = false;
                foreach ($rows as $row) {
                    if ($row->id_module !== $module) {
                        continue;
                    }
                    if ((int) $row->managed !== 1) {
                        if ($row->role === $role && !$kept) {
                            $kept = true;
                        } else {
                            $row->delete();
                        }
                    } elseif ($row->role === $role && !$kept) {
                        $row->managed = 0;
                        if (!$row->save(false)) {
                            throw new UserException($row->refusalMessage() ?? Module::t('The member could not be saved.'));
                        }
                        $kept = true;
                    }
                }
                if ($role !== '' && !$kept) {
                    $row = new WorkspaceUser([
                        'id_workspace' => $idWorkspace,
                        'id_user' => $idUser,
                        'id_module' => $module,
                        'role' => $role,
                        'status' => $status,
                    ]);
                    $row->managed = 0;
                    if (!$row->save(false)) {
                        throw new UserException($row->refusalMessage() ?? Module::t('The member could not be saved.'));
                    }
                }
            }
            $this->sync($idWorkspace, $idUser, $hasLinks);
            if (!WorkspaceUser::findNoGroupBy()->where($where)->exists()) {
                throw new UserException(Module::t(
                    'Choose at least one module role. To take someone out of the workspace, use the trash button (Remove from workspace).'
                ));
            }
            $transaction->commit();
        } catch (\Throwable $e) {
            $transaction->rollBack();
            throw $e;
        }
    }

    /**
     * Takes away every module role a member holds by hand, so their access comes from their workspace roles only.
     * Only workspace level roles (ws-*) are taken; roles outside the levels (other modules' own roles) stay, and the owner keeps
     * the workspace admin role of each module. A member without a workspace role is refused, since
     * that would take them out of the workspace (Remove does that).
     *
     * @return int number of rows deleted
     * @throws UserException
     */
    public function clearHandModuleRoles(int $idWorkspace, int $idUser): int
    {
        $where = ['id_workspace' => $idWorkspace, 'id_user' => $idUser];
        if (!WorkspaceMemberRole::find()->where($where)->exists()) {
            throw new UserException(Module::t('Give a workspace role first; without one the member would have no module role left.'));
        }
        $owner = (int) Workspace::find()->select('id_user')->where(['id_workspace' => $idWorkspace])->scalar();

        $transaction = WorkspaceUser::getDb()->beginTransaction();
        try {
            $deleted = 0;
            foreach (WorkspaceUser::findNoGroupBy()->where($where + ['managed' => 0])->all() as $row) {
                if (self::strength((string) $row->role) === 0) {
                    continue;
                }
                if ($owner === $idUser && $row->role === self::adminRole((string) $row->id_module)) {
                    continue;
                }
                $deleted += (int) $row->delete();
            }
            $this->sync($idWorkspace, $idUser, true);
            $transaction->commit();
        } catch (\Throwable $e) {
            $transaction->rollBack();
            throw $e;
        }

        return $deleted;
    }

    /**
     * Adds workspace roles to several members at once (their other workspace roles stay) and, when asked, takes their
     * hand-given module roles away. Only members of the workspace are changed; everything or nothing is saved.
     *
     * @param int[] $userIds
     * @param int[] $roleIds
     * @return int number of members changed
     * @throws UserException
     */
    public function grantRoles(int $idWorkspace, array $userIds, array $roleIds, bool $clearHand): int
    {
        $userIds = array_values(array_unique(array_filter(array_map('intval', $userIds))));
        $roleIds = array_values(array_unique(array_filter(array_map('intval', $roleIds))));
        if ($userIds === [] || $roleIds === []) {
            throw new UserException(Module::t('Select members and at least one workspace role.'));
        }
        $outsiders = WorkspaceUser::nonMemberIds($idWorkspace, $userIds);
        if ($outsiders !== []) {
            $linked = WorkspaceMemberRole::find()->select('id_user')
                ->where(['id_workspace' => $idWorkspace, 'id_user' => $outsiders])->column();
            $outsiders = array_diff(array_map('intval', $outsiders), array_map('intval', $linked));
        }
        if ($outsiders !== []) {
            throw new UserException(Module::t('Only members of this workspace can be given a role here. To add someone new, send an invitation.'));
        }

        $transaction = WorkspaceUser::getDb()->beginTransaction();
        try {
            foreach ($userIds as $idUser) {
                $held = WorkspaceMemberRole::find()->select('id_workspace_role')
                    ->where(['id_workspace' => $idWorkspace, 'id_user' => $idUser])->column();
                $this->setMemberRoles($idWorkspace, $idUser, array_merge(array_map('intval', $held), $roleIds));
                if ($clearHand) {
                    $this->clearHandModuleRoles($idWorkspace, $idUser);
                }
            }
            $transaction->commit();
        } catch (\Throwable $e) {
            $transaction->rollBack();
            throw $e;
        }

        return count($userIds);
    }

    /**
     * Removes a member from a workspace: every module role (managed or given by hand) and every workspace role link.
     *
     * @return int number of module role rows deleted
     * @throws UserException when the user owns the workspace
     */
    public function removeMember(int $idWorkspace, int $idUser): int
    {
        $owner = Workspace::find()->select('id_user')->where(['id_workspace' => $idWorkspace])->scalar();
        if ($owner !== false && (int) $owner === $idUser) {
            throw new UserException(Module::t('The owner of the workspace cannot be removed.'));
        }

        $transaction = WorkspaceUser::getDb()->beginTransaction();
        try {
            WorkspaceMemberRole::deleteAll(['id_workspace' => $idWorkspace, 'id_user' => $idUser]);
            $deleted = 0;
            foreach (WorkspaceUser::findNoGroupBy()->where(['id_workspace' => $idWorkspace, 'id_user' => $idUser])->all() as $row) {
                $deleted += (int) $row->delete();
            }
            $transaction->commit();
        } catch (\Throwable $e) {
            $transaction->rollBack();
            throw $e;
        }

        return $deleted;
    }

    /**
     * Makes the managed module roles of a member equal to the union of their workspace roles.
     * Rows with managed = 0 are left alone; a wanted module role that already exists as such a row is not duplicated.
     * Rows are written and deleted through the model, so its listeners run (the audit log, and any module that refuses
     * a new member); a refused row throws a UserException with its reason (the caller's transaction is rolled back).
     *
     * A user with no row left in the workspace was removed by another path (old assignment screen, API, another
     * module). Unless $join is set (an explicit add), their role links are dropped instead of writing rows back,
     * so a removed member never regains access when one of their roles is edited later.
     */
    public function sync(int $idWorkspace, int $idUser, bool $join = false): void
    {
        $rows = WorkspaceUser::findNoGroupBy()
            ->where(['id_workspace' => $idWorkspace, 'id_user' => $idUser])
            ->asArray()
            ->all();
        if ($rows === [] && !$join) {
            WorkspaceMemberRole::deleteAll(['id_workspace' => $idWorkspace, 'id_user' => $idUser]);
            return;
        }
        $wanted = $this->wantedModuleRoles($idWorkspace, $idUser);

        $status = WorkspaceUser::STATUS_INACTIVE;
        $present = [];
        $stale = [];
        foreach ($rows as $row) {
            if ((int) $row['status'] === WorkspaceUser::STATUS_ACTIVE) {
                $status = WorkspaceUser::STATUS_ACTIVE;
            }
            $key = self::key($row['id_module'], $row['role']);
            if ((int) $row['managed'] === 1 && (!isset($wanted[$key]) || isset($present[$key]))) {
                $stale[] = (int) $row['id_workspace_user'];
                continue;
            }
            $present[$key] = true;
        }

        foreach ($wanted as $key => [$module, $role]) {
            if (isset($present[$key])) {
                continue;
            }
            $row = new WorkspaceUser([
                'id_workspace' => $idWorkspace,
                'id_user' => $idUser,
                'id_module' => $module,
                'role' => $role,
                'status' => $status,
            ]);
            $row->managed = 1;
            if (!$row->save(false)) {
                throw new UserException($row->refusalMessage() ?? Module::t('The member could not be saved.'));
            }
        }
        if ($stale !== []) {
            foreach (WorkspaceUser::findNoGroupBy()->where(['id_workspace_user' => $stale])->all() as $row) {
                $row->delete();
            }
        }

        $where = ['id_workspace' => $idWorkspace, 'id_user' => $idUser];
        if ($status === WorkspaceUser::STATUS_ACTIVE && !WorkspaceUser::findNoGroupBy()->where($where + ['status' => $status])->exists()) {
            WorkspaceUser::updateAll(['status' => WorkspaceUser::STATUS_ACTIVE], $where);
        }
    }

    /**
     * Gives the owner of a workspace the admin role (`<module>::workspace::admin_role`) of every workspace module.
     * Existing rows are kept and only missing ones are written, so calling it again writes nothing. New rows follow
     * the owner's status in the workspace; an owner with no row there gets it active only if no other workspace is.
     * A row that fails validation is logged and skipped, so the other modules are still written. Not safe against two
     * concurrent calls for the same owner (no unique key on the table); today it only runs when a workspace is created.
     *
     * @return int rows written
     */
    public function ensureOwnerRoles(int $idWorkspace, int $idOwner): int
    {
        if ($idWorkspace <= 0 || $idOwner <= 0) {
            return 0;
        }
        $rows = WorkspaceUser::findNoGroupBy()
            ->select(['id_module', 'role', 'status'])
            ->where(['id_workspace' => $idWorkspace, 'id_user' => $idOwner])
            ->asArray()
            ->all();
        $present = [];
        $status = null;
        foreach ($rows as $row) {
            $present[self::key($row['id_module'], $row['role'])] = true;
            $status = max((int) $status, (int) $row['status']);
        }
        if ($status === null) {
            $status = WorkspaceUser::findNoGroupBy()
                ->where(['id_user' => $idOwner, 'status' => WorkspaceUser::STATUS_ACTIVE])
                ->exists() ? WorkspaceUser::STATUS_INACTIVE : WorkspaceUser::STATUS_ACTIVE;
        }

        $written = 0;
        foreach (array_keys(Yii::$app->workspace->getSupportModules()) as $module) {
            $name = $module . '::workspace::admin_role';
            if (!Setting::find()->where(['name' => $name])->exists()) {
                continue;
            }
            $role = (string) Yii::$app->setting->getValue($name);
            if ($role === '' || isset($present[self::key($module, $role)])) {
                continue;
            }
            $row = new WorkspaceUser([
                'id_workspace' => $idWorkspace,
                'id_user' => $idOwner,
                'id_module' => $module,
                'role' => $role,
                'status' => $status,
            ]);
            if (!$row->save()) {
                Yii::error(sprintf(
                    'Owner role not saved: workspace %d, user %d, module %s, role %s: %s',
                    $idWorkspace,
                    $idOwner,
                    $module,
                    $role,
                    json_encode($row->getErrors())
                ), __METHOD__);
                continue;
            }
            $present[self::key($module, $role)] = true;
            $written++;
        }

        return $written;
    }

    /**
     * True when a module role of the member is written by one of their workspace roles.
     */
    public function isGivenByRole(int $idWorkspace, int $idUser, ?string $module, ?string $role): bool
    {
        return isset($this->wantedModuleRoles($idWorkspace, $idUser)[self::key($module, $role)]);
    }

    /**
     * @return array<string,array{0:string,1:string}> key => [id_module, role]
     */
    public function wantedModuleRoles(int $idWorkspace, int $idUser): array
    {
        $rows = WorkspaceRoleModule::find()
            ->alias('rm')
            ->select(['rm.id_module', 'rm.role'])
            ->innerJoin(['mr' => WorkspaceMemberRole::tableName()], 'mr.id_workspace_role = rm.id_workspace_role')
            ->innerJoin(['r' => WorkspaceRole::tableName()], 'r.id_workspace_role = rm.id_workspace_role')
            ->where(['mr.id_workspace' => $idWorkspace, 'mr.id_user' => $idUser])
            ->andWhere(['or', ['r.id_workspace' => null], 'r.id_workspace = mr.id_workspace'])
            ->asArray()
            ->all();

        $wanted = [];
        foreach ($rows as $row) {
            $wanted[self::key($row['id_module'], $row['role'])] = [$row['id_module'], $row['role']];
        }

        return $wanted;
    }

    /**
     * Module roles an invitation carries: those of the chosen workspace roles plus the ones picked module by module.
     * An invitation row holds one role per module, so a module may not get two different roles from this choice.
     *
     * @param int[] $roleIds
     * @param array<string,string> $extra id_module => role picked module by module
     * @return array<string,string> id_module => role
     * @throws UserException when a role is not usable here or two choices give different roles in one module
     */
    public function invitationModuleRoles(int $idWorkspace, array $roleIds, array $extra = []): array
    {
        $roleIds = array_values(array_unique(array_map('intval', $roleIds)));
        $roles = $roleIds === [] ? [] : WorkspaceRole::findUsableIn($idWorkspace)->with('modules')->andWhere(['id_workspace_role' => $roleIds])->all();
        if (count($roles) !== count($roleIds)) {
            throw new UserException(Module::t('The selected workspace role cannot be used in this workspace.'));
        }
        $modules = [];
        $source = [];
        foreach ($roles as $role) {
            foreach ($role->moduleRoles() as $module => $moduleRole) {
                if (isset($modules[$module]) && $modules[$module] !== $moduleRole) {
                    $message = '{first} and {second} give different roles in {module}. '
                        . 'Choose one of them; the other can be added on the Members page after joining.';
                    throw new UserException(Module::t($message, [
                        'first' => $source[$module], 'second' => $role->name, 'module' => WorkspaceRole::moduleLabel($module),
                    ]));
                }
                $modules[$module] = $moduleRole;
                $source[$module] = $role->name;
            }
        }
        foreach ($extra as $module => $moduleRole) {
            if (isset($modules[$module]) && $modules[$module] !== $moduleRole) {
                throw new UserException(Module::t('{module} is already given by {role}. Leave it empty in the module roles.', [
                    'module' => WorkspaceRole::moduleLabel($module), 'role' => $source[$module],
                ]));
            }
            $modules[$module] = $moduleRole;
        }
        ksort($modules);

        return $modules;
    }

    /**
     * @param int[] $roleIds
     */
    public function attachToInvitation(int $idInvitation, array $roleIds): void
    {
        $held = $this->rolesOfInvitation($idInvitation);
        foreach (array_diff(array_values(array_unique(array_map('intval', $roleIds))), $held) as $idRole) {
            WorkspaceRole::getDb()->createCommand()->insert(self::invitationTable(), [
                'id_invitation' => $idInvitation,
                'id_workspace_role' => $idRole,
            ])->execute();
        }
    }

    /**
     * @return int[]
     */
    public function rolesOfInvitation(int $idInvitation): array
    {
        return array_map('intval', (new \yii\db\Query())
            ->select('id_workspace_role')
            ->from(self::invitationTable())
            ->where(['id_invitation' => $idInvitation])
            ->column(WorkspaceRole::getDb()));
    }

    /**
     * After an invitation is accepted, links the member to its workspace roles and marks the rows written for them as
     * managed. A role is linked only when every module role it gives was on the invitation and accepted: an invitation
     * narrowed module by module, edited later, or a role changed since the invitation never grants more than the
     * invitation showed. Rows the member already had before ($before) keep their managed flag.
     *
     * @param string[] $before row keys (see rowKeys()) the member had in the workspace before the acceptance
     */
    public function adoptInvitation(int $idInvitation, int $idWorkspace, int $idUser, array $before): void
    {
        $accepted = [];
        $pairs = \portalium\workspace\models\InvitationRole::find()
            ->select(['module', 'role'])
            ->where(['id_invitation' => $idInvitation, 'status' => \portalium\workspace\models\InvitationRole::STATUS_ACCEPTED])
            ->asArray()
            ->all();
        foreach ($pairs as $pair) {
            $accepted[self::key($pair['module'], $pair['role'])] = true;
        }

        $roles = WorkspaceRole::findUsableIn($idWorkspace)
            ->with('modules')
            ->andWhere(['id_workspace_role' => $this->rolesOfInvitation($idInvitation)])
            ->all();
        $linked = false;
        $held = array_map('intval', WorkspaceMemberRole::find()->select('id_workspace_role')
            ->where(['id_workspace' => $idWorkspace, 'id_user' => $idUser])->column());
        foreach ($roles as $role) {
            foreach ($role->moduleRoles() as $module => $moduleRole) {
                if (!isset($accepted[self::key($module, $moduleRole)])) {
                    continue 2;
                }
            }
            if (!in_array((int) $role->id_workspace_role, $held, true)) {
                WorkspaceMemberRole::getDb()->createCommand()->insert(WorkspaceMemberRole::tableName(), [
                    'id_workspace' => $idWorkspace,
                    'id_user' => $idUser,
                    'id_workspace_role' => $role->id_workspace_role,
                    'date_create' => date('Y-m-d H:i:s'),
                ])->execute();
            }
            $linked = true;
        }
        if (!$linked) {
            return;
        }

        $wanted = $this->wantedModuleRoles($idWorkspace, $idUser);
        $before = array_flip($before);
        $rows = WorkspaceUser::findNoGroupBy()
            ->select(['id_workspace_user', 'id_module', 'role'])
            ->where(['id_workspace' => $idWorkspace, 'id_user' => $idUser, 'managed' => 0])
            ->asArray()
            ->all();
        $adopt = [];
        foreach ($rows as $row) {
            $key = self::key($row['id_module'], $row['role']);
            if (isset($wanted[$key]) && !isset($before[$key])) {
                $adopt[] = (int) $row['id_workspace_user'];
            }
        }
        if ($adopt !== []) {
            WorkspaceUser::updateAll(['managed' => 1], ['id_workspace_user' => $adopt]);
        }
        $this->sync($idWorkspace, $idUser, true);
    }

    /**
     * Keys of the module role rows a user has in a workspace, to compare before and after a write.
     *
     * @return string[]
     */
    public function rowKeys(int $idWorkspace, int $idUser): array
    {
        $rows = WorkspaceUser::findNoGroupBy()
            ->select(['id_module', 'role'])
            ->where(['id_workspace' => $idWorkspace, 'id_user' => $idUser])
            ->asArray()
            ->all();

        return array_map(static fn (array $row) => self::key($row['id_module'], $row['role']), $rows);
    }

    /**
     * Everyone in a workspace with their workspace roles and module roles, for the members screen.
     * A user counts as a member with at least one module role row or one workspace role.
     *
     * @return array<int,array{id_user:int,username:string,email:string,roles:array<int,string>,moduleRoles:string[],manual:string[],hand:array<string,string>,given:array<string,string[]>}>
     */
    public function members(int $idWorkspace): array
    {
        $members = [];
        $rows = WorkspaceUser::findNoGroupBy()
            ->select(['id_user', 'id_module', 'role', 'managed'])
            ->where(['id_workspace' => $idWorkspace])
            ->asArray()
            ->all();
        foreach ($rows as $row) {
            $id = (int) $row['id_user'];
            $members[$id] ??= ['roles' => [], 'moduleRoles' => [], 'manual' => [], 'hand' => []];
            $label = self::label($row['id_module'], $row['role']);
            $members[$id]['moduleRoles'][$label] = $label;
            if ((int) $row['managed'] !== 1) {
                $members[$id]['manual'][$label] = $label;
                $module = (string) $row['id_module'];
                $current = $members[$id]['hand'][$module] ?? null;
                if ($current === null || self::strength((string) $row['role']) > self::strength($current)) {
                    $members[$id]['hand'][$module] = (string) $row['role'];
                }
            }
        }

        $links = WorkspaceMemberRole::find()
            ->alias('mr')
            ->select(['mr.id_user', 'r.id_workspace_role', 'r.name'])
            ->innerJoin(['r' => WorkspaceRole::tableName()], 'r.id_workspace_role = mr.id_workspace_role')
            ->where(['mr.id_workspace' => $idWorkspace])
            ->orderBy(['r.name' => SORT_ASC])
            ->asArray()
            ->all();
        foreach ($links as $link) {
            $id = (int) $link['id_user'];
            $members[$id] ??= ['roles' => [], 'moduleRoles' => [], 'manual' => [], 'hand' => []];
            $members[$id]['roles'][(int) $link['id_workspace_role']] = $link['name'];
        }

        if ($members === []) {
            return [];
        }
        $users = \portalium\user\models\User::find()
            ->select(['id_user', 'username', 'email'])
            ->where(['id_user' => array_keys($members)])
            ->indexBy('id_user')
            ->asArray()
            ->all();

        $list = [];
        foreach ($members as $id => $member) {
            if (!isset($users[$id])) {
                continue;
            }
            $wantedPairs = $this->wantedModuleRoles($idWorkspace, $id);
            $wanted = array_map(static fn (array $pair) => self::label($pair[0], $pair[1]), $wantedPairs);
            $given = [];
            foreach ($wantedPairs as [$module, $role]) {
                $given[(string) $module][] = (string) $role;
            }
            sort($member['moduleRoles']);
            $list[] = [
                'id_user' => $id,
                'username' => (string) $users[$id]['username'],
                'email' => (string) $users[$id]['email'],
                'roles' => $member['roles'],
                'moduleRoles' => array_values($member['moduleRoles']),
                'manual' => array_values(array_diff($member['manual'], $wanted)),
                'hand' => $member['hand'],
                'given' => $given,
            ];
        }
        usort($list, static fn (array $a, array $b) => strcasecmp($a['username'], $b['username']));

        return $list;
    }

    /**
     * Members holding a role, as [id_workspace, id_user] pairs.
     *
     * @return array<int,array{0:int,1:int}>
     */
    public function holders(int $idRole): array
    {
        $rows = WorkspaceMemberRole::find()
            ->select(['id_workspace', 'id_user'])
            ->where(['id_workspace_role' => $idRole])
            ->asArray()
            ->all();

        return array_map(static fn (array $row) => [(int) $row['id_workspace'], (int) $row['id_user']], $rows);
    }

    /**
     * @return array<string,string>
     * @throws UserException
     */
    private function normalizeModuleRoles(array $moduleRoles): array
    {
        $clean = [];
        foreach ($moduleRoles as $module => $role) {
            if ($role === null || $role === '') {
                continue;
            }
            $module = (string) $module;
            $role = (string) $role;
            if (!Yii::$app->workspace->isAvailableRole($module, $role)) {
                throw new UserException(Module::t('Role {role} is not available in module {module}.', ['role' => $role, 'module' => $module]));
            }
            $clean[$module] = $role;
        }
        if ($clean === []) {
            throw new UserException(Module::t('Choose a role in at least one module.'));
        }
        ksort($clean);

        return $clean;
    }

    private static function invitationTable(): string
    {
        return Module::$tablePrefix . 'invitation_workspace_role';
    }

    private static function label(?string $module, ?string $role): string
    {
        return WorkspaceRole::moduleLabel($module) . ' · ' . $role;
    }

    /**
     * Whether the row is the workspace owner's admin role of its module, which the owner always keeps.
     */
    public static function isOwnerAdminRow(WorkspaceUser $row): bool
    {
        $adminRole = self::adminRole((string) $row->id_module);
        if ($adminRole === '' || $row->role !== $adminRole) {
            return false;
        }
        $owner = Workspace::find()->select('id_user')->where(['id_workspace' => (int) $row->id_workspace])->scalar();

        return $owner !== false && $owner !== null && (int) $owner === (int) $row->id_user;
    }

    /**
     * The module's workspace admin role (the role a new workspace's owner gets); '' when the module has no such setting.
     * Setting::getValue() throws for a missing setting, which a module that never got one must not turn into an error.
     */
    public static function adminRole(string $module): string
    {
        try {
            return (string) Yii::$app->setting->getValue($module . '::workspace::admin_role');
        } catch (\Throwable $e) {
            return '';
        }
    }

    /**
     * Order of the workspace levels, so a module with two hand-given roles shows the stronger one.
     */
    private static function strength(string $role): int
    {
        $order = ['ws-viewer' => 1, 'ws-operator' => 2, 'ws-editor' => 3, 'ws-manager' => 4];

        return $order[$role] ?? 0;
    }

    private static function key(?string $module, ?string $role): string
    {
        return (string) $module . "\0" . (string) $role;
    }
}
