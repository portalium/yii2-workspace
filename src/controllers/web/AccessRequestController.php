<?php

namespace portalium\workspace\controllers\web;

use portalium\web\Controller as WebController;
use portalium\workspace\components\AccessRequestService;
use portalium\workspace\models\Workspace;
use portalium\workspace\models\WorkspaceAccessRequest;
use portalium\workspace\Module;
use Yii;
use yii\base\UserException;
use yii\filters\VerbFilter;
use yii\web\ForbiddenHttpException;
use yii\web\NotFoundHttpException;

/**
 * Access requests made from a forbidden page, and their approval on the members page.
 * The application's errorAction points at actionError: a 403 on a page a workspace level opens offers
 * "ask for access"; every other error renders the site's error page as before.
 */
class AccessRequestController extends WebController
{
    private const SESSION_ROUTE = 'workspaceAccessRequestRoute';

    private const SESSION_DENIAL = 'workspaceAccessRequestDenial';

    public function behaviors()
    {
        $behaviors = parent::behaviors();
        $behaviors['access']['except'] = ['error'];
        $behaviors['verbs'] = [
            'class' => VerbFilter::class,
            'actions' => ['create' => ['POST'], 'approve' => ['POST'], 'reject' => ['POST']],
        ];

        return $behaviors;
    }

    public function actionError()
    {
        $exception = Yii::$app->errorHandler->exception;
        if ($exception === null) {
            return $this->goHome();
        }
        $params = ['message' => $exception->getMessage(), 'name' => $exception instanceof \yii\base\Exception ? $exception->getName() : 'Error'];
        $route = (string) Yii::$app->requestedRoute;
        $offer = null;
        $denial = null;
        if ($exception instanceof ForbiddenHttpException && !Yii::$app->user->isGuest && Yii::$app->has('workspace') && Yii::$app->workspace->id) {
            try {
                $denial = Yii::$app->workspace->lastDenial();
                $offer = $this->offer((int) Yii::$app->workspace->id, (int) Yii::$app->user->id, $route, $denial);
            } catch (\Throwable $e) {
                Yii::warning('Access request offer failed: ' . $e->getMessage(), __METHOD__);
                $offer = null;
            }
        }
        if ($offer === null) {
            return $this->render('@portalium/site/views/web/home/error', $params);
        }

        Yii::$app->session->set(self::SESSION_ROUTE, $route);
        Yii::$app->session->set(self::SESSION_DENIAL, $denial);

        return $this->render('error', $params + $offer);
    }

    public function actionCreate()
    {
        $idWorkspace = (int) Yii::$app->workspace->id;
        $route = (string) Yii::$app->session->remove(self::SESSION_ROUTE);
        $denial = Yii::$app->session->remove(self::SESSION_DENIAL);
        try {
            (new AccessRequestService())->create($idWorkspace, (int) Yii::$app->user->id, $route, is_array($denial) || $denial === false ? $denial : null);
            Yii::$app->session->addFlash('success', Module::t('Your request was sent to the workspace owner.'));
        } catch (UserException $e) {
            Yii::$app->session->addFlash('error', $e->getMessage());
        }

        return $this->goHome();
    }

    public function actionApprove($id, $id_request)
    {
        return $this->decide($id, $id_request, true);
    }

    public function actionReject($id, $id_request)
    {
        return $this->decide($id, $id_request, false);
    }

    private function decide($id, $idRequest, bool $approve)
    {
        $workspace = Workspace::findOne(['id_workspace' => (int) $id]);
        if ($workspace === null) {
            throw new NotFoundHttpException(Module::t('The requested page does not exist.'));
        }
        if (!Yii::$app->user->can('workspaceWebMemberModuleRoles', ['id_module' => 'workspace', 'model' => $workspace])) {
            throw new ForbiddenHttpException(Module::t('You are not allowed to access this page.'));
        }
        $request = WorkspaceAccessRequest::findOne(['id_access_request' => (int) $idRequest, 'id_workspace' => (int) $workspace->id_workspace]);
        if ($request === null) {
            throw new NotFoundHttpException(Module::t('The requested page does not exist.'));
        }
        $me = (int) Yii::$app->user->id;
        if ((int) $request->id_user === $me && $me !== (int) $workspace->id_user && !Yii::$app->user->can('workspaceWorkspaceFullAccess')) {
            Yii::$app->session->addFlash('error', Module::t('You cannot change your own roles in this workspace; ask its owner.'));
            return $this->redirect(['/workspace/member/index', 'id' => $workspace->id_workspace]);
        }

        try {
            $service = new AccessRequestService();
            $approve ? $service->approve($request, $me) : $service->reject($request, $me);
            Yii::$app->session->addFlash('success', $approve ? Module::t('The request was approved.') : Module::t('The request was rejected.'));
        } catch (UserException $e) {
            Yii::$app->session->addFlash('error', $e->getMessage());
        }

        return $this->redirect(['/workspace/member/index', 'id' => $workspace->id_workspace]);
    }

    /**
     * What the forbidden page can offer: ['module' => label, 'role' => level, 'pending' => bool], or null.
     */
    private function offer(int $idWorkspace, int $idUser, string $route, $denial): ?array
    {
        $service = new AccessRequestService();
        if (!$service->canRequest($idWorkspace, $idUser) || $service->isOwner($idWorkspace, $idUser)) {
            return null;
        }
        $level = $service->levelForDenial($route, $denial);
        if ($level === null || $service->holds($idWorkspace, $idUser, $level[0], $level[1])) {
            return null;
        }

        return [
            'module' => \portalium\workspace\models\WorkspaceRole::moduleLabel($level[0]),
            'role' => $level[1],
            'pending' => $service->pending($idWorkspace, $idUser, $level[0], $level[1]) !== null,
        ];
    }
}
