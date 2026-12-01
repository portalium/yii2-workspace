<?php

namespace portalium\workspace\components;

use portalium\base\Event;
use portalium\workspace\models\Invitation;
use portalium\workspace\Module;
use Yii;
use yii\db\ActiveQuery;

/**
 * Fires the api invitation extension events (Module::EVENT_INVITATION_LIST_QUERY, Module::EVENT_INVITATION_RESPONSE)
 * on every loaded module, the way the other events of this package are fired. Product modules hook in from their
 * registerEvents(): Event::on(static::class, WorkspaceModule::EVENT_INVITATION_RESPONSE, $handler).
 */
class InvitationEvents
{
    public const SCOPE_INCOMING = 'incoming';
    public const SCOPE_WORKSPACE = 'workspace';
    public const SCOPE_OWN = 'own';

    public const ACTION_CREATE = 'create';
    public const ACTION_ACCEPT = 'accept';

    /**
     * Lets listeners add select columns to the invitation list query. The query object is changed in place.
     * Yii's addSelect() on a query without a select would replace the implicit "*"; when somebody listens, the
     * invitation columns are therefore selected explicitly first. Without listeners the query is not touched.
     */
    public static function extendListQuery(ActiveQuery $query, string $scope, ?int $idWorkspace = null): void
    {
        if (self::listeners(Module::EVENT_INVITATION_LIST_QUERY) === []) {
            return;
        }
        if (empty($query->select)) {
            $query->select([Invitation::tableName() . '.*']);
        }
        self::trigger(Module::EVENT_INVITATION_LIST_QUERY, [
            'query' => $query,
            'scope' => $scope,
            'id_user' => (int) Yii::$app->user->id,
            'id_workspace' => $idWorkspace,
        ]);
    }

    /**
     * Lets listeners add fields to a create or accept response.
     *
     * @param Invitation[] $invitations
     * @return array the response after the listeners; the given one when nobody listens or a listener broke it
     */
    public static function extendResponse(string $action, array $response, ?int $idWorkspace, array $invitations = []): array
    {
        $payload = self::trigger(Module::EVENT_INVITATION_RESPONSE, [
            'action' => $action,
            'id_workspace' => $idWorkspace,
            'invitations' => $invitations,
            'id_user' => (int) Yii::$app->user->id,
            'response' => $response,
        ]);

        return is_array($payload['response'] ?? null) ? $payload['response'] : $response;
    }

    /**
     * @return array the payload as the listeners left it
     */
    private static function trigger(string $name, array $payload): array
    {
        $modules = self::listeners($name);
        if ($modules === []) {
            return $payload;
        }
        $event = new Event(['payload' => $payload]);
        Event::trigger($modules, $name, $event);

        return is_array($event->payload) ? $event->payload : $payload;
    }

    /**
     * Loaded modules with a class-level handler for the event.
     *
     * @return \yii\base\Module[]
     */
    private static function listeners(string $name): array
    {
        $modules = [];
        foreach (Yii::$app->getModules() as $module) {
            if (is_object($module) && Event::hasHandlers($module, $name)) {
                $modules[] = $module;
            }
        }

        return $modules;
    }
}
