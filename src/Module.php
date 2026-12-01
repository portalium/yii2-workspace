<?php

namespace portalium\workspace;

use portalium\base\Event;
use portalium\workspace\components\TriggerActions;

class Module extends \portalium\base\Module
{
    const EVENT_ROLE_UPDATE_AFTER = 'roleUpdateAfter';
    const EVENT_USER_CREATE_AFTER = 'userCreateAfter';

    const EVENT_WORKSPACE_CREATE_AFTER = 'workspaceCreateAfter';
    const EVENT_WORKSPACE_DELETE_BEFORE = 'workspaceDeleteBefore';

    /**
     * Fired by the api invitation list (GET /workspace/invitation) after the query has been built, so that another
     * module can add select columns (for example a plan or a limit of its own) to the rows it returns.
     * Columns only reach the response in the scopes that return raw rows ("incoming" and "workspace"); "own" returns
     * models, which serialize their own fields.
     *
     * Payload: [
     *   'query' => yii\db\ActiveQuery,  // add columns with addSelect(); it is already filtered, do not widen it
     *   'scope' => 'incoming' | 'workspace' | 'own',  // invitations sent to the user / of one workspace (?id_workspace=)
     *                                                // / of the workspaces the user owns
     *   'id_user' => int,                // the signed-in user
     *   'id_workspace' => int|null,      // set in the "workspace" scope
     * ]
     * Without listeners the query is unchanged.
     */
    const EVENT_INVITATION_LIST_QUERY = 'invitationListQuery';

    /**
     * Fired before the api invitation create (POST /workspace/invitation) and accept (POST /workspace/invitation/accept)
     * endpoints return, so that another module can add fields (for example a member limit warning) to the response.
     * A listener changes $event->payload['response']; the endpoint returns what is there after the event.
     *
     * Payload: [
     *   'action' => 'create' | 'accept',
     *   'id_workspace' => int|null,
     *   'invitations' => Invitation[],  // create: the invitations opened; accept: the accepted invitation, if known
     *   'id_user' => int,               // the signed-in user (inviter on create, invitee on accept)
     *   'response' => array,            // the response body; listeners may add keys, should not remove any
     * ]
     * Without listeners the response is unchanged.
     */
    const EVENT_INVITATION_RESPONSE = 'invitationResponse';
    
    public static $supportWorkspace = true;
    public $apiRules = [
        [
            'class' => 'yii\rest\UrlRule',
            'controller' => [
                'workspace/user',
            ],
            'pluralize' => false,
        ],
        [
            'class' => 'yii\rest\UrlRule',
            'controller' => [
                'workspace/invitation',
            ],
            'pluralize' => false,

            'extraPatterns' => [
                'POST resend/{id}' => 'resend',
                'POST accept' => 'accept',
                'POST reject' => 'reject',
                'POST reject-expired' => 'reject-expired',
                'POST reject_expired' => 'reject-expired',
                'POST rejectExpired' => 'reject-expired',
            ],
        ],
        [
            'class' => 'yii\rest\UrlRule',
            'controller' => [
                'workspace/default',
            ],
            'pluralize' => false,

            'extraPatterns' => [
                'POST set-workspace' => 'set-workspace',
                'POST set_workspace' => 'set-workspace',
                'POST setWorkspace' => 'set-workspace',

                'GET active' => 'active',

                'GET joined-workspaces' => 'get-joined-workspaces',
                'GET joined_workspaces' => 'get-joined-workspaces',
                'GET joinedWorkspaces' => 'get-joined-workspaces',

                'GET manage' => 'manage',
            ],
        ],
        [
            'class' => 'yii\rest\UrlRule',
            'controller' => [
                'workspace/assignment',
            ],
            'pluralize' => false,
            'extraPatterns' => [

                'GET assignment/<id:\d+>' => 'assignment',
                'POST assign' => 'assign',
                'POST assign-update' => 'assign-update',
                'POST assign_update' => 'assign-update',
                'POST assignUpdate' => 'assign-update',
                'POST remove' => 'remove',
                'POST leave' => 'leave',
                'GET assigned-users/<id:\d+>' => 'assigned-users',
                'GET assigned_users/<id:\d+>' => 'assigned-users',
                'GET assignedUsers/<id:\d+>' => 'assigned-users',
                'GET get-roles' => 'get-roles',
                'GET get_roles' => 'get-roles',
                'GET getRoles' => 'get-roles',
                'POST get-role-by-module' => 'get-role-by-module',
                'POST get_role_by_module' => 'get-role-by-module',
                'POST getRoleByModule' => 'get-role-by-module',
            ],
        ],
    ];
    public static $tablePrefix = 'workspace_';
    public static $name = 'Workspace';
    public static $icon = 'briefcase';
    public static function moduleInit()
    {
        self::registerTranslation('workspace', '@portalium/workspace/messages', [
            'workspace' => 'workspace.php',
        ]);
    }

    public function getMenuItems()
    {
        $menuItems = [
            [
                [
                    'menu' => 'web',
                    'type' => 'action',
                    'route' => '/workspace/default/index',
                ],
                [
                    'menu' => 'web',
                    'type' => 'action',
                    'route' => '/workspace/default/manage',
                ],
                [
                    'menu' => 'web',
                    'type' => 'widget',
                    'label' => 'portalium\workspace\widgets\Workspace',
                    'name' => 'Workspace',
                ],
                
            ],
        ];
        return $menuItems;
    }

    /**
     * A 403 page offers "ask for access" (AccessRequestController::actionError); other errors render as before.
     */
    public function portaliumBootstrap(\yii\base\Application $app)
    {
        if ($app instanceof \yii\web\Application && $app->has('errorHandler')
            && $app->errorHandler->errorAction === 'site/home/error') {
            $app->errorHandler->errorAction = 'workspace/access-request/error';
        }
    }

    public function registerComponents()
    {
        return [
            'workspace' => [
                'class' => 'portalium\workspace\components\Workspace',
            ]
        ];
    }

    public static function t($message, array $params = [])
    {
        return parent::coreT('workspace', $message, $params);
    }

    public function registerEvents()
    {
        Event::on($this::className(), \portalium\rbac\Module::EVENT_ITEM_DELETE, [new TriggerActions(), 'onRoleDeleteBefore']);
        Event::on($this::className(), \portalium\rbac\Module::EVENT_ITEM_UPDATE, [new TriggerActions(), 'onRoleUpdateBefore']);
        Event::on($this::className(), \portalium\site\Module::EVENT_SETTING_UPDATE, [new TriggerActions(), 'onSettingUpdateAfter']);
        Event::on($this::className(), \portalium\user\Module::EVENT_USER_CREATE, [new TriggerActions(), 'onUserCreateAfter']);
        Event::on($this::className(), \portalium\user\Module::EVENT_USER_DELETE_BEFORE, [new TriggerActions(), 'onUserDeleteBefore']);
        Event::on($this::className(), \portalium\user\Module::EVENT_USER_ANONYMIZE_BEFORE, [new TriggerActions(), 'onUserAnonymizeBefore']);
    }
}