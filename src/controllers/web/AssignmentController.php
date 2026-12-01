<?php

namespace portalium\workspace\controllers\web;

use portalium\workspace\components\WorkspaceRoleService;
use portalium\workspace\models\AssignmentForm;
use Yii;
use yii\filters\VerbFilter;
use yii\helpers\ArrayHelper;
use portalium\workspace\Module;
use portalium\user\models\User;
use yii\web\NotFoundHttpException;
use yii\web\UnprocessableEntityHttpException;
use portalium\user\Module as UserModule;
use portalium\workspace\models\Workspace;
use portalium\workspace\models\WorkspaceUser;
use portalium\web\Controller as WebController;
use yii\base\DynamicModel;

class AssignmentController extends WebController
{
    /**
     * @inheritDoc
     */
    public function behaviors()
    {
        return array_merge(
            parent::behaviors(),
            [
                'verbs' => [
                    'class' => VerbFilter::className(),
                    'actions' => [
                        'delete' => ['POST'],
                        'assign' => ['POST'],
                        'assign-update' => ['POST'],
                        'remove' => ['POST'],
                        'set-workspace' => ['POST'],
                        'leave' => ['POST'],
                    ],
                ],
            ]
        );
    }

    /**
     * Displays the user assignment page.
     *
     * This function displays a page where users can be assigned to a specific workspace. It retrieves a list of all
     * users from the database and filters out those that are already assigned to the workspace. It also retrieves a
     * list of all available roles from the authManager component and passes these to the view.
     *
     * @param int $id_workspace The ID of the workspace for which users are to be assigned.
     * @return string The rendered view for user assignment.
     */
    /**
     * The old "members and roles" screen; module roles are now given on the members page.
     */
    public function actionAssignment($id)
    {
        if (!\Yii::$app->user->can('workspaceWebDefaultAssignment', ['id_module' => 'workspace', 'model' => $this->findModel($id)])) {
            throw new \yii\web\ForbiddenHttpException(Module::t('You are not allowed to access this page.'));
        }

        return $this->redirect(['/workspace/member/index', 'id' => $id]);
    }


    /**
     * Assigns the specified role to the specified users for the specified workspace.
     *
     * This function assigns the specified role to the specified users for the specified workspace. It retrieves the
     * role, users, and workspace ID from the request. It then updates or inserts records into the Module::$tablePrefix . `_workspace_user`
     * table to reflect the new role assignments. Finally, it displays a success message to the user.
     *
     * Yalnız POST (karar 7): çalışma alanı kimliği adreste (id), diğer alanlar gövdede. Üye olmayana rol verme
     * 403 ile reddedilir; mesajı sayfa JS'i gösterir (karar 10a).
     *
     * @return bool True if the action was successful.
     * @throws \yii\web\ForbiddenHttpException
     */
    public function actionAssign()
    {
        $id_workspace = Yii::$app->request->get('id');
        if (!\Yii::$app->user->can('workspaceWebDefaultAssign', ['id_module' => 'workspace', 'model' => $this->findModel($id_workspace)])) {
            throw new \yii\web\ForbiddenHttpException(Module::t('You are not allowed to access this page.'));
        }
        Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
        $model = new AssignmentForm();
        $model->load(array_merge((array) Yii::$app->request->post(), ['id' => $id_workspace]), '');
        if (!$model->validate()) {
            Yii::$app->session->addFlash('error', Module::t('Please fill all required fields.'));
            return $model->errors;
        }

        if ($model->type == 'update') {
            return $this->actionAssignUpdate();
        }

        if (!$this->canAddAnyUser() && WorkspaceUser::nonMemberIds($id_workspace, $model->selected_values) !== []) {
            throw new \yii\web\ForbiddenHttpException(
                Module::t('Only members of this workspace can be given a role here. To add someone new, send an invitation.')
            );
        }

        $workspaceUsers = WorkspaceUser::find()->where(['id_workspace' => $id_workspace, 'id_user' => $model->selected_values, 'id_module' => $model->id_module, 'role' => $model->role])->all();

        // All or nothing: a row refused by validation or by a listener of the model rolls back the whole request.
        $this->saveAll(function () use ($model, $workspaceUsers, $id_workspace) {
            foreach ($model->selected_values as $user) {
                $workspaceUser = array_filter($workspaceUsers, function ($workspaceUser) use ($user) {
                    return $workspaceUser->id_user == $user;
                });
                $workspaceUser = array_shift($workspaceUser);
                if (!$workspaceUser) {
                    $workspaceUser = new WorkspaceUser();
                    $workspaceUser->id_workspace = $id_workspace;
                    $workspaceUser->id_user = $user;
                    $workspaceUser->id_module = $model->id_module;
                    $workspaceUser->status = WorkspaceUser::STATUS_INACTIVE;
                }
                $workspaceUser->role = $model->role;
                $workspaceUser->managed = 0;
                $this->saveOrFail($workspaceUser, Module::t('The member could not be added.'));
            }
        });

        Yii::$app->session->addFlash('success', Module::t('The role was given to the selected members.'));

        // Return true if the action was successful
        return true;
    }


    /**
     * Updates the role assignments for the specified users in the specified workspace.
     *
     * This function updates the role assignments for the specified users in the specified workspace. It retrieves the
     * role, users, and workspace ID from the request. It then updates the corresponding records in the Module::$tablePrefix . `_workspace_user`
     * table to reflect the new role assignments. Finally, it displays a success message to the user.
     *
     * @return bool True if the action was successful.
     */
    public function actionAssignUpdate()
    {
        $id_workspace = Yii::$app->request->get('id');
        if (!\Yii::$app->user->can('workspaceWebDefaultAssignUpdate', ['id_module' => 'workspace', 'model' => $this->findModel($id_workspace)])) {
            throw new \yii\web\ForbiddenHttpException(Module::t('You are not allowed to access this page.'));
        }
        Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
        $role = Yii::$app->request->post('role');
        $workspaceUsers = Yii::$app->request->post('selected_values');
        $id_module = Yii::$app->request->post('id_module');

        $workspaceUsers = WorkspaceUser::findNoGroupBy()->where(['id_workspace_user' => $workspaceUsers, 'id_workspace' => $id_workspace])->all();

        $this->saveAll(function () use ($workspaceUsers, $role, $id_module, $id_workspace) {
            foreach ($workspaceUsers as $workspaceUser) {
                $workspaceUser->role = $role;
                $workspaceUser->id_module = $id_module;
                if (!Yii::$app->workspace->isAvailableRole($workspaceUser->id_module, $workspaceUser->role)) {
                    Yii::$app->session->addFlash('error', Module::t('Role is not available for this module.'));
                    continue;
                }
                if (WorkspaceUser::find()->where(['id_workspace' => $id_workspace, 'id_user' => $workspaceUser->id_user, 'id_module' => $id_module, 'role' => $role])->count() < 1) {
                    $workspaceUser->managed = 0;
                    $this->saveOrFail($workspaceUser, Module::t('The role could not be changed.'));
                }
            }
        });

        Yii::$app->session->addFlash('success', Module::t('The role was changed.'));

        // Return true if the action was successful
        return true;
    }

    /**
     * Removes the specified users from the specified workspace.
     *
     * This function removes the specified users from the specified workspace. It retrieves the users and workspace ID
     * from the request, and then deletes the corresponding records from the Module::$tablePrefix . `_workspace_user` table. Finally, it displays
     * a success message to the user.
     *
     * @return bool True if the action was successful.
     */
    public function actionRemove()
    {
        $id_workspace = Yii::$app->request->get('id_workspace');
        if (!\Yii::$app->user->can('workspaceWebDefaultRemove', ['id_module' => 'workspace', 'model' => $this->findModel($id_workspace)])) {
            throw new \yii\web\ForbiddenHttpException(Module::t('You are not allowed to access this page.'));
        }
        Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
        $workspaceUsersIds = Yii::$app->request->post('selected_values');
        $workspaceUsers = WorkspaceUser::findNoGroupBy()->where(['id_workspace_user' => $workspaceUsersIds, 'id_workspace' => $id_workspace])->all();
        $uniqueModule = [];
        $workspaceAdminRoles = [];
        foreach ($workspaceUsers as $workspaceUser) {
            $uniqueModule[$workspaceUser->id_module] = $workspaceUser->id_module;
        }
        foreach ($uniqueModule as $module) {
            try {
                $role = Yii::$app->setting->getValue($module . '::workspace::admin_role');
                if ($role) {
                    $workspaceAdminRoles[$module] = $role;
                }
            } catch (\Exception $e) {
            }
        }
        $deletebleWorkspaceUsers = [];
        $roleService = new WorkspaceRoleService();
        $checkWorkspacesDataProvider = WorkspaceUser::find()
            ->groupBy(Module::$tablePrefix . 'workspace_user.id_workspace_user')
            ->andWhere([Module::$tablePrefix . 'workspace_user.id_workspace' => $id_workspace])
            ->all();
        foreach ($workspaceUsers as $workspaceUser) {
            $count = count(array_filter($checkWorkspacesDataProvider, function ($workspaceUserCount) use ($workspaceUser) {
                return $workspaceUserCount->role == $workspaceUser->role && $workspaceUserCount->id_module == $workspaceUser->id_module;
            }));
            if (isset($workspaceAdminRoles[$workspaceUser->id_module]) && $workspaceUser->role == $workspaceAdminRoles[$workspaceUser->id_module] && $count < 2 && $workspaceUser->workspace->id_user == $workspaceUser->id_user) {
                Yii::$app->session->addFlash('error', sprintf(Module::t('You can not remove user %s from workspace %s because he is an administrator.'), $workspaceUser->user->username, $workspaceUser->workspace->name));
            } elseif ((int) $workspaceUser->managed === 1 && $roleService->isGivenByRole((int) $id_workspace, (int) $workspaceUser->id_user, $workspaceUser->id_module, $workspaceUser->role)) {
                Yii::$app->session->addFlash('error', Module::t('{user}: {module} · {role} comes from a workspace role. Change it on the Members page.', [
                    'user' => $workspaceUser->user->username ?? $workspaceUser->id_user,
                    'module' => $workspaceUser->id_module,
                    'role' => $workspaceUser->role,
                ]));
            } else {
                $deletebleWorkspaceUsers[] = $workspaceUser->id_workspace_user;
                unset($checkWorkspacesDataProvider[array_search($workspaceUser, $workspaceUsers)]);
            }
        }
        WorkspaceUser::deleteAll(['id_workspace_user' => $deletebleWorkspaceUsers]);
        Yii::$app->session->addFlash('success', Module::t('Selected roles were removed.'));
        return true;
    }

    public function actionSetWorkspace($id)
    {

        $workspaceUserModel = WorkspaceUser::findOne(['id_workspace_user' => $id, 'id_user' => Yii::$app->user->id]);
        if ($id == 0 || !$workspaceUserModel) {
            Yii::$app->session->addFlash('error', Module::t('You are not allowed to set this workspace.'));
            if (Yii::$app->request->referrer)
                return $this->redirect(Yii::$app->request->referrer);
            else
                return $this->redirect(['/']);
        }
        if (!\Yii::$app->user->can('workspaceWebDefaultSetWorkspace', ['id_module' => 'workspace', 'model' => Workspace::findOne(['id_workspace' => $workspaceUserModel->id_workspace])])) {
            throw new \yii\web\ForbiddenHttpException(Module::t('You are not allowed to access this page.'));
        }

        $workspaceUsers = WorkspaceUser::findNoGroupBy()->where(['id_user' => Yii::$app->user->id, 'status' => WorkspaceUser::STATUS_ACTIVE])->all();
        if ($workspaceUsers) {
            foreach ($workspaceUsers as $workspaceUser) {
                if ($workspaceUser->status == WorkspaceUser::STATUS_INACTIVE)
                    continue;
                $workspaceUser->status = WorkspaceUser::STATUS_INACTIVE;
                $workspaceUser->save();
            }
        }
        $workspaceUser = WorkspaceUser::findOne(['id_workspace_user' => $id]);
        if ($workspaceUser) {
            $workspaceUser->status = WorkspaceUser::STATUS_ACTIVE;
            $workspaceUser->save();
            Yii::$app->session->set('active_workspace_id', $workspaceUser->id_workspace);
        }
        // return $this->goBack(Yii::$app->request->referrer);

        if (Yii::$app->request->referrer)
            return $this->redirect(Yii::$app->request->referrer);
        else
            return $this->redirect(['/']);
    }

    /**
     * The signed-in user leaves a workspace they belong to but do not own (WorkspaceUser::leave).
     */
    public function actionLeave($id)
    {
        if (!Yii::$app->user->can('workspaceWebAssignmentLeave')) {
            throw new \yii\web\ForbiddenHttpException(Module::t('You are not allowed to access this page.'));
        }
        $workspace = $this->findModel($id);
        try {
            if (WorkspaceUser::leave((int) $workspace->id_workspace, (int) Yii::$app->user->id) > 0) {
                Yii::$app->session->addFlash('success', Module::t('You left the workspace {name}.', ['name' => $workspace->name]));
            } else {
                Yii::$app->session->addFlash('error', Module::t('You are not a member of this workspace.'));
            }
        } catch (\yii\base\UserException $e) {
            Yii::$app->session->addFlash('error', $e->getMessage());
        }

        return $this->redirect(['/workspace/default/index']);
    }

    //get-users
    public function actionGetUsers()
    {
        $id_workspace = Yii::$app->request->post('id_workspace');
        $role = Yii::$app->request->post('role');
        $authManager = Yii::$app->authManager;
        $role = $authManager->getRole($role);
        if (!$id_workspace || !$role) {
            return json_encode([]);
        }
        if (!\Yii::$app->user->can('workspaceWebDefaultAssignment', ['id_module' => 'workspace', 'model' => $this->findModel($id_workspace)])) {
            throw new \yii\web\ForbiddenHttpException(Module::t('You are not allowed to access this page.'));
        }

        return json_encode($this->assignableUsers($id_workspace));
    }

    public function actionGetRoles()
    {
        $id_user = Yii::$app->request->post('id_user');
        if (!$this->canSeeRolesOf($id_user)) {
            throw new \yii\web\ForbiddenHttpException(Module::t('You are not allowed to access this page.'));
        }
        $authManager = Yii::$app->authManager;
        $roles = $authManager->getRolesByUser($id_user);
        $roles = ArrayHelper::map($roles, 'name', 'name');
        return json_encode($roles);
    }

    //get-role-by-module
    public function actionGetRoleByModule()
    {
        $out = [];
        if ($this->request->isPost) {
            $request = $this->request->post('depdrop_parents');
            $moduleName = $request[0];
            if ($moduleName == null || $moduleName == '') {
                return $this->asJson(['output' => [], 'selected' => '']);
            }
            $availableRoles = Yii::$app->setting->getValue('workspace::available_roles');

            $availableRoles = $availableRoles[$moduleName];
            foreach ($availableRoles as $key => $value) {
                $out[] = ['id' => $value, 'name' => $value];
            }
            return json_encode(['output' => $out, 'selected' => '']);
        }
    }

    /**
     * Runs $write in one transaction. A refused row (saveOrFail) rolls everything back and answers 422 with its
     * message; the page script shows it in the error box, so no flash is added (one message, not two).
     *
     * @throws UnprocessableEntityHttpException
     */
    private function saveAll(callable $write): void
    {
        $transaction = WorkspaceUser::getDb()->beginTransaction();
        try {
            $write();
            $transaction->commit();
        } catch (\Throwable $e) {
            if ($transaction->isActive) {
                $transaction->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Saves the row or throws 422 with the generic message plus the reason the row was refused, if it has one.
     *
     * @throws UnprocessableEntityHttpException
     */
    private function saveOrFail(WorkspaceUser $workspaceUser, string $message): void
    {
        if ($workspaceUser->save()) {
            return;
        }
        $reason = $workspaceUser->refusalMessage();
        Yii::warning([
            'id_workspace' => $workspaceUser->id_workspace,
            'id_user' => $workspaceUser->id_user,
            'errors' => $workspaceUser->getErrors(),
        ], __METHOD__);
        throw new UnprocessableEntityHttpException($reason === null ? $message : $message . ' ' . $reason);
    }

    /**
     * Sistem geneli atama izni: workspaceWebDefaultAssign modelsiz sorulur. admin rolünde doğrudan vardır,
     * workspaceWorkspaceFullAccess sahibi de WorkspaceCheckRule üzerinden geçer. Sahibin izni
     * ...ForWorkspace kuralına bağlıdır ve model ister; modelsiz soruda false döner.
     */
    private function canAddAnyUser(): bool
    {
        return Yii::$app->user->can('workspaceWebDefaultAssign');
    }

    /**
     * Atama listesindeki kullanıcılar (id_user => username). Sistem geneli atama izni olan herkesi görür;
     * diğerleri yalnızca çalışma alanının mevcut üyelerini. Yeni üye davetle gelir.
     */
    private function assignableUsers($id_workspace): array
    {
        if ($this->canAddAnyUser()) {
            return User::find()->select(['username', 'id_user'])->indexBy('id_user')->column();
        }

        return WorkspaceUser::memberUsernames($id_workspace);
    }

    /**
     * Kişi kendi rollerini, tam yetkili herkesinkini, sahip de kendi çalışma alanlarının
     * üyelerininkini görebilir.
     */
    private function canSeeRolesOf($id_user)
    {
        if ((int) $id_user === (int) Yii::$app->user->id || Yii::$app->user->can('workspaceWorkspaceFullAccess')) {
            return true;
        }
        $ownedWorkspaceIds = Workspace::find()->select('id_workspace')->where(['id_user' => Yii::$app->user->id])->column();
        if (empty($ownedWorkspaceIds)) {
            return false;
        }
        return WorkspaceUser::findNoGroupBy()->where(['id_user' => $id_user, 'id_workspace' => $ownedWorkspaceIds])->exists();
    }

    /**
     * Finds the Workspace model based on its primary key value.
     * If the model is not found, a 404 HTTP exception will be thrown.
     * @param int $id_workspace Id Workspace
     * @return Workspace the loaded model
     * @throws NotFoundHttpException if the model cannot be found
     */
    protected function findModel($id_workspace)
    {
        if (($model = Workspace::findOne([Module::$tablePrefix . 'workspace.id_workspace' => $id_workspace])) !== null) {
            return $model;
        }

        throw new NotFoundHttpException(Module::t('The requested page does not exist.'));
    }
}
