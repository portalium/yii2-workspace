<?php

namespace portalium\workspace\controllers\web;

use portalium\user\models\User;
use portalium\web\Controller as WebController;
use portalium\workspace\components\WorkspaceAccess;
use portalium\workspace\components\WorkspaceRoleService;
use portalium\workspace\models\Workspace;
use portalium\workspace\models\WorkspaceAccessRequest;
use portalium\workspace\models\WorkspaceMemberRole;
use portalium\workspace\models\WorkspaceRole;
use portalium\workspace\models\WorkspaceUser;
use portalium\workspace\Module;
use Yii;
use yii\base\UserException;
use yii\data\ArrayDataProvider;
use yii\filters\VerbFilter;
use yii\web\ForbiddenHttpException;
use yii\web\NotFoundHttpException;

/**
 * Members of a workspace by workspace role: add a member with roles, change their roles, remove them.
 * Without the system-wide assign permission only existing members can be changed; new people come by invitation.
 */
class MemberController extends WebController
{
    public function behaviors()
    {
        return array_merge(parent::behaviors(), [
            'verbs' => [
                'class' => VerbFilter::class,
                'actions' => ['save' => ['POST'], 'module-roles' => ['POST'], 'grant-roles' => ['POST'], 'remove' => ['POST']],
            ],
        ]);
    }

    public function actionIndex($id)
    {
        $workspace = $this->findWorkspace($id);
        if (!WorkspaceAccess::canSeeMembers($workspace)) {
            throw new ForbiddenHttpException(Module::t('You are not allowed to access this page.'));
        }
        $idWorkspace = (int) $workspace->id_workspace;

        return $this->render('index', [
            'workspace' => $workspace,
            'dataProvider' => new ArrayDataProvider([
                'allModels' => (new WorkspaceRoleService())->members($idWorkspace),
                'key' => 'id_user',
                'pagination' => ['pageSize' => 20],
            ]),
            'roles' => WorkspaceRole::findUsableIn($idWorkspace)->with('modules')->all(),
            'users' => $this->userChoices($idWorkspace),
            'canAssign' => $this->canWorkspace('workspaceWebMemberSave', $workspace),
            'canModuleRoles' => $this->canWorkspace('workspaceWebMemberModuleRoles', $workspace),
            'canGrant' => $this->canWorkspace('workspaceWebMemberGrantRoles', $workspace),
            'canRemove' => $this->canWorkspace('workspaceWebMemberRemove', $workspace),
            'canSeeRoles' => $this->canWorkspace('workspaceWebRoleIndex', $workspace),
            'canAddAnyUser' => $this->canAddAnyUser(),
            'ownerId' => (int) $workspace->id_user,
            'modules' => $this->moduleChoices(),
            'requests' => new ArrayDataProvider([
                'allModels' => $this->canWorkspace('workspaceWebMemberModuleRoles', $workspace)
                    ? WorkspaceAccessRequest::find()->with('user')
                        ->where(['id_workspace' => $idWorkspace, 'status' => WorkspaceAccessRequest::STATUS_PENDING])
                        ->orderBy(['date_create' => SORT_ASC])->all()
                    : [],
                'key' => 'id_access_request',
                'pagination' => ['pageSize' => 20, 'pageParam' => 'request-page'],
            ]),
            'adminRoles' => $this->adminRoles(),
        ]);
    }

    /**
     * Saves the module roles a member holds by hand; roles from workspace roles are not changed here.
     */
    public function actionModuleRoles($id)
    {
        $workspace = $this->findWorkspace($id);
        $this->requireWorkspace('workspaceWebMemberModuleRoles', $workspace);
        $idWorkspace = (int) $workspace->id_workspace;
        $idUser = (int) Yii::$app->request->post('id_user');
        $modules = array_intersect_key((array) Yii::$app->request->post('modules', []), $this->moduleChoices());
        $modules = array_map(static fn ($role) => is_scalar($role) ? (string) $role : '', $modules);
        if ($this->changesOwnRoles($workspace, [$idUser])) {
            return $this->refuseOwnRoles($idWorkspace);
        }

        $username = (string) User::find()->select('username')->where(['id_user' => $idUser])->scalar();
        try {
            if (Yii::$app->request->post('clear')) {
                (new WorkspaceRoleService())->clearHandModuleRoles($idWorkspace, $idUser);
                Yii::$app->session->addFlash('success', Module::t('The hand-given module roles of {user} were removed.', ['user' => $username]));
            } else {
                if ($modules !== []) {
                    (new WorkspaceRoleService())->setHandModuleRoles($idWorkspace, $idUser, $modules);
                }
                Yii::$app->session->addFlash('success', Module::t('The module roles of {user} were saved.', ['user' => $username]));
            }
        } catch (UserException $e) {
            Yii::$app->session->addFlash('error', $e->getMessage());
        }

        return $this->redirect($this->back($idWorkspace));
    }

    /**
     * Gives workspace roles to the selected members at once, optionally taking their hand-given module roles away.
     */
    public function actionGrantRoles($id)
    {
        $workspace = $this->findWorkspace($id);
        $this->requireWorkspace('workspaceWebMemberGrantRoles', $workspace);
        $idWorkspace = (int) $workspace->id_workspace;
        $request = Yii::$app->request;
        $userIds = array_filter((array) $request->post('ids', []), 'is_scalar');
        $roleIds = array_filter((array) $request->post('roles', []), 'is_scalar');
        if ($this->changesOwnRoles($workspace, $userIds)) {
            return $this->refuseOwnRoles($idWorkspace);
        }

        try {
            $count = (new WorkspaceRoleService())->grantRoles($idWorkspace, $userIds, $roleIds, (bool) $request->post('clear_hand'));
            Yii::$app->session->addFlash('success', Module::t('Workspace roles were given to {n} members.', ['n' => $count]));
        } catch (UserException $e) {
            Yii::$app->session->addFlash('error', $e->getMessage());
        }

        return $this->redirect($this->back($idWorkspace));
    }

    /**
     * Someone who may give roles but does not own the workspace cannot change their own roles here; otherwise an
     * assigner could make themselves manager of every module. The owner and system-wide administrators may.
     */
    private function changesOwnRoles(Workspace $workspace, array $userIds): bool
    {
        $me = (int) Yii::$app->user->id;
        if (!in_array($me, array_map('intval', $userIds), true)) {
            return false;
        }

        return $me !== (int) $workspace->id_user && !Yii::$app->user->can('workspaceWorkspaceFullAccess');
    }

    private function refuseOwnRoles(int $idWorkspace)
    {
        Yii::$app->session->addFlash('error', Module::t('You cannot change your own roles in this workspace; ask its owner.'));

        return $this->redirect($this->back($idWorkspace));
    }

    private function back(int $idWorkspace): array
    {
        $back = ['index', 'id' => $idWorkspace];
        $page = (int) Yii::$app->request->post('page');
        if ($page > 1) {
            $back['page'] = $page;
        }

        return $back;
    }

    public function actionSave($id)
    {
        $workspace = $this->findWorkspace($id);
        $this->requireWorkspace('workspaceWebMemberSave', $workspace);
        $idWorkspace = (int) $workspace->id_workspace;
        $idUser = (int) Yii::$app->request->post('id_user');
        $roleIds = array_map('intval', array_filter((array) Yii::$app->request->post('roles', []), 'is_scalar'));
        if ($this->changesOwnRoles($workspace, [$idUser])) {
            return $this->refuseOwnRoles($idWorkspace);
        }

        if ($idUser <= 0 || !User::find()->where(['id_user' => $idUser])->exists()) {
            Yii::$app->session->addFlash('error', Module::t('Select a user first.'));
            return $this->redirect(['index', 'id' => $idWorkspace]);
        }
        $service = new WorkspaceRoleService();
        $isMember = WorkspaceUser::nonMemberIds($idWorkspace, [$idUser]) === [];
        if (!$isMember && !$this->canAddAnyUser()) {
            throw new ForbiddenHttpException(
                Module::t('Only members of this workspace can be given a role here. To add someone new, send an invitation.')
            );
        }
        if ($roleIds === [] && !$isMember) {
            Yii::$app->session->addFlash('error', Module::t('Choose at least one workspace role.'));
            return $this->redirect(['index', 'id' => $idWorkspace]);
        }
        if (Yii::$app->request->post('mode') !== 'edit') {
            $held = WorkspaceMemberRole::find()->select('id_workspace_role')
                ->where(['id_workspace' => $idWorkspace, 'id_user' => $idUser])->column();
            $roleIds = array_values(array_unique(array_merge(array_map('intval', $held), $roleIds)));
        }
        $handGiven = WorkspaceUser::findNoGroupBy()
            ->where(['id_workspace' => $idWorkspace, 'id_user' => $idUser, 'managed' => 0])->exists();
        if ($roleIds === [] && !$handGiven) {
            Yii::$app->session->addFlash('error', Module::t('Choose at least one workspace role. To take someone out of the workspace, use Remove.'));
            return $this->redirect(['index', 'id' => $idWorkspace]);
        }

        try {
            $service->setMemberRoles($idWorkspace, $idUser, $roleIds);
            Yii::$app->session->addFlash('success', $isMember
                ? Module::t('The workspace roles were saved.')
                : Module::t('The member was added to the workspace.'));
        } catch (UserException $e) {
            Yii::$app->session->addFlash('error', $e->getMessage());
        }

        return $this->redirect(['index', 'id' => $idWorkspace]);
    }

    public function actionRemove($id, $id_user)
    {
        $workspace = $this->findWorkspace($id);
        $this->requireWorkspace('workspaceWebMemberRemove', $workspace);

        try {
            (new WorkspaceRoleService())->removeMember((int) $workspace->id_workspace, (int) $id_user);
            Yii::$app->session->addFlash('success', Module::t('The member was removed from the workspace.'));
        } catch (UserException $e) {
            Yii::$app->session->addFlash('error', $e->getMessage());
        }

        return $this->redirect(['index', 'id' => $workspace->id_workspace]);
    }

    /**
     * Users offered in the add dialog, labelled "username (email)": everyone for a system-wide assigner,
     * otherwise the members of the workspace.
     *
     * @return array<int,string>
     */
    private function userChoices(int $idWorkspace): array
    {
        $query = User::find()->select(['id_user', 'username', 'email'])->orderBy(['username' => SORT_ASC])->asArray();
        if (!$this->canAddAnyUser()) {
            $query->where(['id_user' => array_keys(WorkspaceUser::memberUsernames($idWorkspace))]);
        }
        $choices = [];
        foreach ($query->all() as $user) {
            $choices[(int) $user['id_user']] = $user['email'] ? $user['username'] . ' (' . $user['email'] . ')' : $user['username'];
        }

        return $choices;
    }

    /**
     * Modules that take workspace roles, with their label and the roles they allow: id_module => [label, roles].
     *
     * @return array<string,array{0:string,1:string[]}>
     */
    private function moduleChoices(): array
    {
        $available = Yii::$app->setting->getValue('workspace::available_roles');
        $choices = [];
        foreach (array_keys(Yii::$app->workspace->getSupportModules()) as $module) {
            if (!empty($available[$module]) && is_array($available[$module])) {
                $choices[$module] = [WorkspaceRole::moduleLabel($module), array_values($available[$module])];
            }
        }
        uasort($choices, static fn (array $a, array $b) => strcasecmp($a[0], $b[0]));

        return $choices;
    }

    /**
     * The workspace admin role of each module, which the owner keeps: id_module => role.
     *
     * @return array<string,string>
     */
    private function adminRoles(): array
    {
        $roles = [];
        foreach (array_keys($this->moduleChoices()) as $module) {
            $role = WorkspaceRoleService::adminRole($module);
            if ($role !== '') {
                $roles[$module] = $role;
            }
        }

        return $roles;
    }

    private function canAddAnyUser(): bool
    {
        return Yii::$app->user->can('workspaceWebMemberSave');
    }

    private function findWorkspace($id): Workspace
    {
        $workspace = Workspace::findOne(['id_workspace' => (int) $id]);
        if ($workspace === null) {
            throw new NotFoundHttpException(Module::t('The requested page does not exist.'));
        }

        return $workspace;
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
