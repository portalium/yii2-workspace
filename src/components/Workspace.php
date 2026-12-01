<?php

namespace portalium\workspace\components;

use portalium\base\Exception;
use portalium\workspace\models\Workspace as ModelsWorkspace;
use Yii;
use yii\base\Component;
use portalium\workspace\models\WorkspaceUser;
use portalium\workspace\models\Workspace as WorkspaceModel;
use portalium\workspace\Module;

class Workspace extends Component
{
    /**
     * Raised by the RBAC manager when its items or hierarchy change; drops the permission lists kept below.
     */
    public const EVENT_RBAC_CHANGED = 'rbacChanged';

    /**
     * Per-request memo of getId(), keyed by user, workspace header and session value. Every menu item asks for the
     * active workspace and its permissions several times; without these, a single page ran ~2,000 queries.
     */
    private $idMemo = [];

    /** Permission names a role grants through the RBAC hierarchy (own and child roles), keyed by role name. */
    private $rolePermissionMemo = [];

    private $rbacListenerAttached = false;

    /** Outcome of the last can() for the forbidden page; see lastDenial(). */
    private $lastDenial = null;

    /**
     * Drops everything memoized in this request. Called when workspace memberships or the RBAC hierarchy change.
     */
    public function flushCache()
    {
        $this->idMemo = [];
        $this->rolePermissionMemo = [];
    }

    public function checkOwner($id_workspace)
    {
        $activeWorkspaceId = Yii::$app->workspace->id;
        if (Yii::$app->user->can('workspaceWorkspaceFullAccess', ['id_module' => 'workspace'])) {
            return true;
        }

        if ($activeWorkspaceId) {
            if ($id_workspace == $activeWorkspaceId) {
                return true;
            }
        }
        return false;
    }

    public static function getAvailableRoles($params = [])
    {
        $module = isset($params['module']) ? $params['module'] : null;
        if (!$module) {
            return [];
        }
        $availableRoles = Yii::$app->setting->getValue('workspace::available_roles');
        if (isset($availableRoles[$module])) {
            $availableRoles = $availableRoles[$module];
        } else {
            $availableRoles = [];
        }
        $roles = [];
        foreach (Yii::$app->authManager->getRoles() as $role) {
            if (in_array($role->name, $availableRoles)) {
                $roles[] = $role;
            }
        }
        return $roles;
    }

    public function getSupportModules()
    {
        $allModulesId = Yii::$app->getModules();
        $supportWorkspaceModules = [];

        foreach ($allModulesId as $key => $value) {
            if (isset(Yii::$app->getModule($key)->className()::$supportWorkspace) && Yii::$app->getModule($key)->className()::$supportWorkspace) {
                $supportWorkspaceModules[$key] = Yii::$app->getModule($key)->className()::$supportWorkspace;
            }
        }

        return $supportWorkspaceModules;
    }

    public const WORKSPACE_HEADER = 'X-Workspace-Id';

    public function getIdFromHeader()
    {
        if (Yii::$app->request === null || !Yii::$app->request instanceof \yii\web\Request) {
            return null;
        }

        $headerValue = Yii::$app->request->getHeaders()->get(self::WORKSPACE_HEADER);
        if ($headerValue === null || $headerValue === '' || !ctype_digit((string) $headerValue)) {
            return null;
        }

        if (Yii::$app->user->isGuest) {
            return null;
        }

        $membership = WorkspaceUser::find()
            ->where(['id_user' => Yii::$app->user->id, 'id_workspace' => (int) $headerValue])
            ->one();

        return $membership ? $membership->id_workspace : null;
    }

    public function getId()
    {
        $key = $this->idMemoKey();
        if ($key !== null && array_key_exists($key, $this->idMemo)) {
            return $this->idMemo[$key];
        }
        $id = $this->resolveId();
        // resolveId() may have written the session value the key reads, so the key is taken again
        $key = $this->idMemoKey();
        if ($key !== null) {
            $this->idMemo[$key] = $id;
        }

        return $id;
    }

    /**
     * Memo key for getId(): the inputs it depends on. Null (no memo) outside a web request with a session.
     */
    private function idMemoKey()
    {
        if (!Yii::$app->request instanceof \yii\web\Request || !Yii::$app->has('session')) {
            return null;
        }

        $header = (string) Yii::$app->request->getHeaders()->get(self::WORKSPACE_HEADER);
        if ($header !== '') {
            // header requests (API, MCP) may run without a session; reading it here would open one
            return Yii::$app->user->id . '|h|' . $header;
        }

        return Yii::$app->user->id . '|s|' . Yii::$app->session->get('active_workspace_id', '');
    }

    private function resolveId()
    {
        $headerWorkspaceId = $this->getIdFromHeader();
        if ($headerWorkspaceId !== null) {
            return $headerWorkspaceId;
        }

        $workspace = WorkspaceUser::find()
            ->where(['id_user' => Yii::$app->user->id])
            ->andWhere(['status' => WorkspaceUser::STATUS_ACTIVE])
            ->one();
        if ($workspace) {
            if (Yii::$app->session->get('active_workspace_id', null) != null) {
                $activeWorkspaceId = Yii::$app->session->get('active_workspace_id', null);
                $sessionWorkspace = WorkspaceUser::find()
                    ->where(['id_user' => Yii::$app->user->id])
                    ->andWhere(['id_workspace' => $activeWorkspaceId])
                    ->one();
                if ($sessionWorkspace) {
                    return $sessionWorkspace->id_workspace;
                }
            }
            Yii::$app->session->set('active_workspace_id', $workspace->id_workspace);
            return $workspace->id_workspace;
        }
        $workspace = WorkspaceUser::find()
            ->where(['id_user' => Yii::$app->user->id])
            ->one();
        if ($workspace) {
            $workspace->status = WorkspaceUser::STATUS_ACTIVE;
            Yii::$app->session->set('active_workspace_id', $workspace->id_workspace);
            if ($workspace->save())
                return $workspace->id_workspace;
        }
        return null;
    }

    public function getId_user()
    {
        $id = $this->getId();
        if ($id) {
            $workspace = WorkspaceModel::findOne($id);
            if ($workspace) {
                return $workspace->id_user;
            }
        }
        return null;
    }

    public function checkSupportRoles()
    {
        $supportWorkspaceModules = $this->getSupportModules();

        foreach ($supportWorkspaceModules as $key => $value) {
            try {
                $role = Yii::$app->setting->getValue($key . '::workspace::admin_role');
                $defaultRole = Yii::$app->setting->getValue($key . '::workspace::default_role');
                if (!$role || !$defaultRole) {

                    return false;
                }
            } catch (\Exception $e) {
                continue;
            }
        }
        return true;
    }

    /**
     * What the last can() call says about a forbidden page:
     * - [module, permission]: it failed for want of a module role (deployment/default/index checks the device module);
     * - false: it failed because the record belongs to another workspace, so no role of this workspace would help;
     * - null: it passed, or no call was made.
     *
     * @return array{0:string,1:string}|false|null
     */
    public function lastDenial()
    {
        return $this->lastDenial;
    }

    public function can($module, $permission, $params = [])
    {
        // A model key that holds no record (findOne() returned null) is a denial, not "no model given": the tenant
        // check must not be skipped for a record that does not exist (pentest 2026-11-12, card x8TdPvav).
        if (
            array_key_exists('model', $params)
            && (!is_object($params['model']) || $params['model']->id_workspace != Yii::$app->workspace->id)
        ) {
            $this->lastDenial = false;
            return false;
        }

        $this->lastDenial = [(string) $module, (string) $permission];
        $idWorkspace = Yii::$app->workspace->id;
        $roleNames = $this->roleNames($idWorkspace, Yii::$app->user->id, $module);
        if (!$roleNames) {
            return false;
        }

        $workspacePermissions = null;
        foreach ($roleNames as $roleName) {
            $granted = $this->rolePermissions($roleName);
            if ($granted === null) {
                continue;
            }
            if (isset($granted[$permission])) {
                $this->lastDenial = null;
                return true;
            }
            // extra permissions given to the workspace itself; not memoized, they change without an event
            if ($workspacePermissions === null) {
                $workspacePermissions = $this->workspacePermissions($idWorkspace);
            }
            if (isset($workspacePermissions[$permission])) {
                $this->lastDenial = null;
                return true;
            }
        }

        return false;
    }

    /**
     * Distinct role names the user holds in the module of the workspace. Read on every call, not memoized:
     * memberships are also written with plain SQL (TriggerActions::copyMemberships), which raises no event.
     */
    private function roleNames($idWorkspace, $idUser, $module)
    {
        return WorkspaceUser::find()
            ->select('role')
            ->where(['id_workspace' => $idWorkspace, 'id_user' => $idUser, 'id_module' => $module])
            ->groupBy('role')
            ->column();
    }

    /**
     * Permission names granted by the role and its child roles, as name => true; null when the role does not exist.
     */
    private function rolePermissions($roleName)
    {
        if (array_key_exists($roleName, $this->rolePermissionMemo)) {
            return $this->rolePermissionMemo[$roleName];
        }
        $auth = Yii::$app->authManager;
        if (!$this->rbacListenerAttached) {
            $auth->on(self::EVENT_RBAC_CHANGED, function () {
                $this->rolePermissionMemo = [];
            });
            $this->rbacListenerAttached = true;
        }
        if (!$auth->getRole($roleName)) {
            return $this->rolePermissionMemo[$roleName] = null;
        }
        $granted = [];
        foreach (array_keys($auth->getPermissionsByRole($roleName)) as $name) {
            $granted[$name] = true;
        }
        foreach ($auth->getChildRoles($roleName) as $childRole) {
            foreach (array_keys($auth->getPermissionsByRole($childRole->name)) as $name) {
                $granted[$name] = true;
            }
        }

        return $this->rolePermissionMemo[$roleName] = $granted;
    }

    /**
     * Extra permissions given to the workspace that exist in RBAC, as name => true.
     */
    private function workspacePermissions($idWorkspace)
    {
        $workspace = WorkspaceModel::findOne($idWorkspace);
        $granted = [];
        foreach ($workspace ? $workspace->permissions : [] as $name) {
            if (Yii::$app->authManager->getPermission($name)) {
                $granted[$name] = true;
            }
        }

        return $granted;
    }

    public function isAvailableRole($module, $role)
    {
        $availableRoles = Yii::$app->setting->getValue('workspace::available_roles');
        if (isset($availableRoles[$module])) {
            $availableRoles = $availableRoles[$module];
        } else {
            $availableRoles = [];
        }
        if (in_array($role, $availableRoles)) {
            return true;
        }
        return false;
    }

    public function getJoinedWorkspaces($isVirtual = WorkspaceModel::IS_VIRTUAL_FALSE, $returnQuery = false)
    {
        $subQuery = (new \yii\db\Query())
            ->select('MAX(wu2.status)')
            ->from(WorkspaceUser::tableName() . ' wu2')
            ->where('wu2.id_user = wu.id_user AND wu2.id_workspace = wu.id_workspace');
        $query = WorkspaceUser::find()
            ->alias('wu')
            ->where(['wu.id_user' => Yii::$app->user->id])
            ->andWhere(['wu.status' => $subQuery])
            ->groupBy('wu.id_workspace')
            ->with('workspace');

        if($isVirtual !== null) 
        {
            $query->joinWith(['workspace'])
            ->andWhere([ModelsWorkspace::tableName() . '.is_virtual' => $isVirtual]);
        }

        return $returnQuery ? $query : $query->all();
        
    }

    public function isMember($id_workspace, $id_user = null)
    {
        if ($id_user === null) {
            $id_user = Yii::$app->user->id;
        }

        $workspaceUser = WorkspaceUser::find()
            ->where(['id_user' => $id_user, 'id_workspace' => $id_workspace])
            ->one();
        if ($workspaceUser) {
            return true;
        }
        return false;
    }

    public function getMemberCount($idWorkspace = null)
    {
        if ($idWorkspace === null) {
            $idWorkspace = Yii::$app->workspace->id;
        }

        if (!$idWorkspace) {
            return 0;
        }

        $memberCounts = $this->getMemberCounts([$idWorkspace]);

        return isset($memberCounts[$idWorkspace]) ? $memberCounts[$idWorkspace] : 0;
    }

    public function getMemberCounts($workspaceIds)
    {
        if (empty($workspaceIds)) {
            return [];
        }

        $workspaceUserTable = Module::$tablePrefix . 'workspace_user';
        $rows = WorkspaceUser::findNoGroupBy()
            ->select([
                $workspaceUserTable . '.id_workspace',
                'member_count' => 'COUNT(DISTINCT ' . $workspaceUserTable . '.id_user)',
            ])
            ->where([$workspaceUserTable . '.id_workspace' => $workspaceIds])
            ->groupBy($workspaceUserTable . '.id_workspace')
            ->asArray()
            ->all();

        $memberCounts = [];
        foreach ($rows as $row) {
            $memberCounts[$row['id_workspace']] = (int) $row['member_count'];
        }

        return $memberCounts;
    }

    public function set($id_workspace)
    {
        $workspaceUserModel = WorkspaceUser::findOne(['id_workspace_user' => $id_workspace, 'id_user' => Yii::$app->user->id]);
        if ($id_workspace == 0 || !$workspaceUserModel) {
            Yii::$app->session->addFlash('error', Module::t('You are not allowed to set this workspace.'));
            // throw new \yii\web\ForbiddenHttpException(Module::t('You are not allowed to access this page.'));
            return false;
        }
        if (!\Yii::$app->user->can('workspaceWebDefaultSetWorkspace', ['id_module' => 'workspace', 'model' => ModelsWorkspace::findOne(['id_workspace' => $workspaceUserModel->id_workspace])])) {
            // throw new \yii\web\ForbiddenHttpException(Module::t('You are not allowed to access this page.'));
            return false;
        }

        $workspaceUsers = WorkspaceUser::findNoGroupBy()->where(['id_user' => Yii::$app->user->id, 'status' => WorkspaceUser::STATUS_ACTIVE])->all();
        if ($workspaceUsers) {
            foreach ($workspaceUsers as $workspaceUser) {
                $workspaceUser->status = WorkspaceUser::STATUS_INACTIVE;
                $workspaceUser->save();
            }
        }
        $workspaceUser = WorkspaceUser::findOne(['id_workspace_user' => $id_workspace]);
        if ($workspaceUser) {
            $workspaceUser->status = WorkspaceUser::STATUS_ACTIVE;
            $workspaceUser->save();
            $this->flushCache();
            return true;
        }
        return false;
    }
}
