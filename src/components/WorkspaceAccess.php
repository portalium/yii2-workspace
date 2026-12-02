<?php

namespace portalium\workspace\components;

use portalium\workspace\models\Workspace;
use Yii;

/**
 * The permission checks of the workspace screens, in one place: the controllers refuse with them and the views show
 * a button only when the same check passes. Each check is Yii::$app->user->can() with id_module "workspace" and the
 * workspace as model, so WorkspaceCheckRule decides the global, own and workspace-membership levels.
 */
class WorkspaceAccess
{
    public static function canView(Workspace $workspace): bool
    {
        return self::allows('workspaceWebDefaultView', $workspace);
    }

    public static function canUpdate(Workspace $workspace): bool
    {
        return self::allows('workspaceWebDefaultUpdate', $workspace);
    }

    public static function canDelete(Workspace $workspace): bool
    {
        return self::allows('workspaceWebDefaultDelete', $workspace);
    }

    /**
     * Members page (MemberController::actionIndex).
     */
    public static function canSeeMembers(Workspace $workspace): bool
    {
        return self::allows('workspaceWebMemberIndex', $workspace);
    }

    /**
     * Invitation list (InvitationController::actionIndex) uses the workspace view permission.
     */
    public static function canSeeInvitations(Workspace $workspace): bool
    {
        return self::canView($workspace);
    }

    /**
     * Creating a workspace (also a virtual one): the new workspace is owned by the signed-in user, so the check gets
     * that unsaved model.
     */
    public static function canCreate(?Workspace $workspace = null): bool
    {
        if ($workspace === null) {
            $workspace = new Workspace();
            $workspace->id_user = Yii::$app->user->id;
        }

        return self::allows('workspaceWebDefaultCreate', $workspace);
    }

    /**
     * Bulk delete takes no model, so only a system-wide delete permission passes.
     */
    public static function canBulkDelete(): bool
    {
        return Yii::$app->user->can('workspaceWebDefaultDelete', ['id_module' => 'workspace']);
    }

    private static function allows(string $permission, Workspace $workspace): bool
    {
        return Yii::$app->user->can($permission, ['id_module' => 'workspace', 'model' => $workspace]);
    }
}
