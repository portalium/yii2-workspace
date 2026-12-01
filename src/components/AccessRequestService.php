<?php

namespace portalium\workspace\components;

use portalium\workspace\models\Workspace;
use portalium\workspace\models\WorkspaceAccessRequest;
use portalium\workspace\models\WorkspaceUser;
use portalium\workspace\Module;
use Yii;
use yii\base\UserException;
use yii\helpers\Inflector;
use yii\helpers\Url;

/**
 * Access requests: a member who may ask (workspaceWebAccessRequestCreate, part of the ws-editor level) asks for the
 * module level a forbidden page needs; someone who may give module roles approves or rejects it.
 */
class AccessRequestService
{
    public const PERMISSION = 'workspaceWebAccessRequestCreate';

    private const LEVELS = ['ws-viewer', 'ws-operator', 'ws-editor', 'ws-manager'];

    /**
     * The module and the lowest workspace level that opens a route, e.g. storage/provider/index →
     * ['storage', 'ws-manager']; null when no workspace level holds its permission.
     *
     * @return array{0:string,1:string}|null
     */
    public function requiredLevel(string $route): ?array
    {
        $parts = array_values(array_filter(explode('/', trim($route, '/')), 'strlen'));
        if (count($parts) < 2) {
            return null;
        }
        [$module, $controller] = $parts;
        $action = $parts[2] ?? 'index';

        return $this->levelFor($module, $module . 'Web' . Inflector::id2camel($controller) . Inflector::id2camel($action));
    }

    /**
     * The level for a forbidden page, from Workspace::lastDenial(): the module and exact permission the failed
     * workspace check asked for; nothing when the record belongs to another workspace (false); the guess from the
     * route when no workspace check failed (null).
     *
     * @param array{0:string,1:string}|false|null $denial
     * @return array{0:string,1:string}|null
     */
    public function levelForDenial(string $route, $denial): ?array
    {
        if ($denial === false) {
            return null;
        }
        if (is_array($denial) && isset($denial[0], $denial[1])) {
            return $this->levelFor((string) $denial[0], (string) $denial[1], false);
        }

        return $this->requiredLevel($route);
    }

    /**
     * The lowest workspace level of the module that grants the permission; a guess from the route also accepts its
     * Own variant, an exact permission from a failed check does not (can() looks for the exact name).
     *
     * @return array{0:string,1:string}|null
     */
    public function levelFor(string $module, string $permission, bool $withOwn = true): ?array
    {
        $auth = Yii::$app->authManager;
        foreach (self::LEVELS as $level) {
            if ($auth->getRole($level) === null) {
                return null;
            }
            $permissions = $auth->getPermissionsByRole($level);
            if (isset($permissions[$permission]) || ($withOwn && isset($permissions[$permission . 'Own']))) {
                return Yii::$app->workspace->isAvailableRole($module, $level) ? [$module, $level] : null;
            }
        }

        return null;
    }

    /**
     * True when the user holds, in the workspace, a module role whose permissions include the right to ask.
     */
    public function canRequest(int $idWorkspace, int $idUser): bool
    {
        $roles = WorkspaceUser::findNoGroupBy()->select('role')->distinct()
            ->where(['id_workspace' => $idWorkspace, 'id_user' => $idUser, 'role' => self::LEVELS])->column();
        $auth = Yii::$app->authManager;
        foreach ($roles as $role) {
            if ($auth->getRole((string) $role) !== null && isset($auth->getPermissionsByRole((string) $role)[self::PERMISSION])) {
                return true;
            }
        }

        return false;
    }

    /**
     * True when the user owns the workspace; an owner's request would only reach themself.
     */
    public function isOwner(int $idWorkspace, int $idUser): bool
    {
        return (int) Workspace::find()->select('id_user')->where(['id_workspace' => $idWorkspace])->scalar() === $idUser;
    }

    /**
     * True when the user already holds the module level (by hand or by a workspace role).
     */
    public function holds(int $idWorkspace, int $idUser, string $module, string $role): bool
    {
        $held = WorkspaceUser::findNoGroupBy()->select('role')
            ->where(['id_workspace' => $idWorkspace, 'id_user' => $idUser, 'id_module' => $module])->column();
        $wanted = array_search($role, self::LEVELS, true);
        foreach ($held as $level) {
            $have = array_search($level, self::LEVELS, true);
            if ($have !== false && $wanted !== false && $have >= $wanted) {
                return true;
            }
        }

        return false;
    }

    public function pending(int $idWorkspace, int $idUser, string $module, string $role): ?WorkspaceAccessRequest
    {
        return WorkspaceAccessRequest::findOne([
            'id_workspace' => $idWorkspace, 'id_user' => $idUser, 'id_module' => $module, 'role' => $role,
            'status' => WorkspaceAccessRequest::STATUS_PENDING,
        ]);
    }

    /**
     * Records a request for the level the page needs and tells the workspace owner. The module and level are
     * worked out here from the failed workspace check (or the route), never taken from the client. The owner cannot
     * ask: the request would go to themself.
     *
     * @throws UserException
     */
    public function create(int $idWorkspace, int $idUser, string $route, $denial = null): WorkspaceAccessRequest
    {
        if (!$this->canRequest($idWorkspace, $idUser) || $this->isOwner($idWorkspace, $idUser)) {
            throw new UserException(Module::t('You cannot ask for access in this workspace.'));
        }
        $level = $this->levelForDenial($route, $denial);
        if ($level === null) {
            throw new UserException(Module::t('This page cannot be opened by a workspace role.'));
        }
        [$module, $role] = $level;
        if ($this->holds($idWorkspace, $idUser, $module, $role)) {
            throw new UserException(Module::t('You already have this access.'));
        }
        $existing = $this->pending($idWorkspace, $idUser, $module, $role);
        if ($existing !== null) {
            return $existing;
        }

        $now = date('Y-m-d H:i:s');
        $request = new WorkspaceAccessRequest([
            'id_workspace' => $idWorkspace,
            'id_user' => $idUser,
            'id_module' => $module,
            'role' => $role,
            'route' => substr($route, 0, 255),
            'status' => WorkspaceAccessRequest::STATUS_PENDING,
            'date_create' => $now,
            'date_update' => $now,
        ]);
        if (!$request->save()) {
            throw new UserException(Module::t('The request could not be saved.'));
        }
        $owner = (int) Workspace::find()->select('id_user')->where(['id_workspace' => $idWorkspace])->scalar();
        if ($owner > 0 && $owner !== $idUser && Yii::$app->has('notification')) {
            $user = \portalium\user\models\User::findOne($idUser);
            Yii::$app->notification->addNotification(
                $owner,
                Module::t('Access request'),
                Module::t('{user} asks for {role} in {module}.', [
                    'user' => $user->username ?? $idUser,
                    'role' => $role,
                    'module' => \portalium\workspace\models\WorkspaceRole::moduleLabel($module),
                ]),
                Url::to(['/workspace/member/index', 'id' => $idWorkspace])
            );
        }

        return $request;
    }

    /**
     * Approves a pending request: the member gets the module level by hand, unless they already hold it.
     *
     * @throws UserException
     */
    public function approve(WorkspaceAccessRequest $request, int $idReviewer): void
    {
        $this->decide($request, $idReviewer, true);
    }

    public function reject(WorkspaceAccessRequest $request, int $idReviewer): void
    {
        $this->decide($request, $idReviewer, false);
    }

    private function decide(WorkspaceAccessRequest $request, int $idReviewer, bool $approve): void
    {
        $transaction = WorkspaceAccessRequest::getDb()->beginTransaction();
        try {
            $claimed = WorkspaceAccessRequest::updateAll(
                ['status' => $approve ? WorkspaceAccessRequest::STATUS_APPROVED : WorkspaceAccessRequest::STATUS_REJECTED, 'id_reviewer' => $idReviewer, 'date_update' => date('Y-m-d H:i:s')],
                ['id_access_request' => $request->id_access_request, 'status' => WorkspaceAccessRequest::STATUS_PENDING]
            );
            if ($claimed === 0) {
                throw new UserException(Module::t('This request was already answered.'));
            }
            $idWorkspace = (int) $request->id_workspace;
            $idUser = (int) $request->id_user;
            if ($approve && !$this->holds($idWorkspace, $idUser, $request->id_module, $request->role)) {
                (new WorkspaceRoleService())->setHandModuleRoles($idWorkspace, $idUser, [$request->id_module => $request->role]);
            }
            $transaction->commit();
            $request->refresh();
        } catch (\Throwable $e) {
            $transaction->rollBack();
            throw $e;
        }
        if (Yii::$app->has('notification')) {
            Yii::$app->notification->addNotification(
                $idUser,
                Module::t('Access request'),
                $approve
                    ? Module::t('Your request for {role} in {module} was approved.', ['role' => $request->role, 'module' => \portalium\workspace\models\WorkspaceRole::moduleLabel($request->id_module)])
                    : Module::t('Your request for {role} in {module} was rejected.', ['role' => $request->role, 'module' => \portalium\workspace\models\WorkspaceRole::moduleLabel($request->id_module)]),
                $approve ? Url::to(['/' . ltrim($request->route, '/')]) : null
            );
        }
    }
}
