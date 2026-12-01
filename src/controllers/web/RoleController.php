<?php

namespace portalium\workspace\controllers\web;

use portalium\web\Controller as WebController;
use portalium\workspace\components\WorkspaceRoleService;
use portalium\workspace\models\Workspace;
use portalium\workspace\models\WorkspaceMemberRole;
use portalium\workspace\models\WorkspaceRole;
use portalium\workspace\Module;
use Yii;
use yii\base\UserException;
use yii\data\ArrayDataProvider;
use yii\filters\VerbFilter;
use yii\web\ForbiddenHttpException;
use yii\web\NotFoundHttpException;

/**
 * Workspace roles: named bundles of module roles. Roles of a workspace are managed by whoever may assign roles there;
 * system-wide roles (id_workspace NULL) only by users with workspaceWorkspaceFullAccess.
 */
class RoleController extends WebController
{
    public function behaviors()
    {
        return array_merge(parent::behaviors(), [
            'verbs' => [
                'class' => VerbFilter::class,
                'actions' => ['delete' => ['POST']],
            ],
        ]);
    }

    public function actionIndex($id)
    {
        $workspace = $this->findWorkspace($id);
        $this->requireWorkspace('workspaceWebRoleIndex', $workspace);

        $roles = WorkspaceRole::findUsableIn((int) $workspace->id_workspace)->with('modules')->all();
        $memberCounts = WorkspaceMemberRole::find()
            ->select(['COUNT(*)', 'id_workspace_role'])
            ->where(['id_workspace' => $workspace->id_workspace])
            ->groupBy('id_workspace_role')
            ->indexBy('id_workspace_role')
            ->column();

        return $this->render('index', [
            'workspace' => $workspace,
            'dataProvider' => new ArrayDataProvider([
                'allModels' => $roles,
                'key' => 'id_workspace_role',
                'pagination' => ['pageSize' => 20],
            ]),
            'memberCounts' => $memberCounts,
            'canEdit' => $this->canWorkspace('workspaceWebRoleCreate', $workspace),
            'canUpdate' => $this->canWorkspace('workspaceWebRoleUpdate', $workspace),
            'canDelete' => $this->canWorkspace('workspaceWebRoleDelete', $workspace),
            'canEditSystem' => $this->canEditSystem(),
        ]);
    }

    public function actionCreate($id)
    {
        $workspace = $this->findWorkspace($id);
        $this->requireWorkspace('workspaceWebRoleCreate', $workspace);

        return $this->edit($workspace, new WorkspaceRole(['id_workspace' => $workspace->id_workspace]));
    }

    public function actionUpdate($id, $id_role)
    {
        $workspace = $this->findWorkspace($id);
        $role = $this->findRole($workspace, $id_role, 'workspaceWebRoleUpdate');

        return $this->edit($workspace, $role);
    }

    public function actionDelete($id, $id_role)
    {
        $workspace = $this->findWorkspace($id);
        $role = $this->findRole($workspace, $id_role, 'workspaceWebRoleDelete');

        (new WorkspaceRoleService())->deleteRole($role);
        Yii::$app->session->addFlash('success', Module::t('The workspace role was deleted.'));

        return $this->redirect(['index', 'id' => $workspace->id_workspace]);
    }

    private function edit(Workspace $workspace, WorkspaceRole $role)
    {
        $isNew = $role->isNewRecord;
        $moduleRoles = $role->isNewRecord ? [] : $role->moduleRoles();
        $request = Yii::$app->request;

        $scope = $role->id_workspace;
        if ($request->isPost && $role->load($request->post())) {
            $role->id_workspace = $isNew
                ? (($this->canEditSystem() && $request->post('system')) ? null : $workspace->id_workspace)
                : $scope;
            $moduleRoles = array_filter((array) $request->post('modules', []), 'is_string');
            try {
                if ((new WorkspaceRoleService())->saveRole($role, $moduleRoles)) {
                    Yii::$app->session->addFlash('success', Module::t('The workspace role was saved.'));
                    return $this->redirect(['index', 'id' => $workspace->id_workspace]);
                }
            } catch (UserException $e) {
                Yii::$app->session->addFlash('error', $e->getMessage());
            }
        }

        $holders = $isNew ? 0 : count((new WorkspaceRoleService())->holders((int) $role->id_workspace_role));

        return $this->render('form', [
            'workspace' => $workspace,
            'role' => $role,
            'moduleRoles' => $moduleRoles,
            'modules' => $this->moduleChoices(),
            'holders' => $holders,
            'canEditSystem' => $this->canEditSystem(),
            'isSystem' => $isNew ? (bool) $request->post('system') : $role->isSystem(),
        ]);
    }

    /**
     * @return array<string,array{label:string,roles:string[]}> id_module => label and the roles it allows
     */
    private function moduleChoices(): array
    {
        $available = (array) Yii::$app->setting->getValue('workspace::available_roles');
        $choices = [];
        foreach ($available as $key => $roles) {
            $module = Yii::$app->getModule($key);
            $label = ($module !== null && isset($module::$name)) ? $module::$name : $key;
            $choices[$key] = ['label' => (string) $label, 'roles' => array_values((array) $roles)];
        }
        uasort($choices, static fn (array $a, array $b) => strcasecmp($a['label'], $b['label']));

        return $choices;
    }

    private function findWorkspace($id): Workspace
    {
        $workspace = Workspace::findOne(['id_workspace' => (int) $id]);
        if ($workspace === null) {
            throw new NotFoundHttpException(Module::t('The requested page does not exist.'));
        }

        return $workspace;
    }

    /**
     * Loads a role usable in the workspace and checks the caller may change it.
     */
    private function findRole(Workspace $workspace, $idRole, string $permission): WorkspaceRole
    {
        $role = WorkspaceRole::findOne(['id_workspace_role' => (int) $idRole]);
        if ($role === null || !$role->isUsableIn((int) $workspace->id_workspace)) {
            throw new NotFoundHttpException(Module::t('The requested page does not exist.'));
        }
        if ($role->isSystem() ? !$this->canEditSystem() : !$this->canWorkspace($permission, $workspace)) {
            throw new ForbiddenHttpException(Module::t('You are not allowed to access this page.'));
        }

        return $role;
    }

    private function canEditSystem(): bool
    {
        return Yii::$app->user->can('workspaceWorkspaceFullAccess');
    }

    private function canWorkspace(string $permission, Workspace $workspace): bool
    {
        return Yii::$app->user->can($permission, ['id_module' => 'workspace', 'model' => $workspace]);
    }

    private function requireWorkspace(string $permission, Workspace $workspace): void
    {
        if (!$this->canWorkspace($permission, $workspace)) {
            throw new ForbiddenHttpException(Module::t('You are not allowed to access this page.'));
        }
    }
}
