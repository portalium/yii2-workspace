<?php

use yii\db\Migration;

class m261120_000030_workspace_level_rbac extends Migration
{
    private const ROLES = [
        'ws-viewer' => 'Workspace module level: viewer',
        'ws-operator' => 'Workspace module level: operator',
        'ws-editor' => 'Workspace module level: editor',
        'ws-manager' => 'Workspace module level: manager',
    ];

    public function safeUp()
    {
        $auth = Yii::$app->authManager;
        $previous = null;
        foreach (self::ROLES as $name => $description) {
            $level = $auth->getRole($name);
            if ($level === null) {
                $level = $auth->createRole($name);
                $level->description = $description;
                $auth->add($level);
            }
            if ($previous !== null && !$auth->hasChild($level, $previous)) {
                $auth->addChild($level, $previous);
            }
            $previous = $level;
        }

        return true;
    }

    public function safeDown()
    {
        $auth = Yii::$app->authManager;
        foreach (array_reverse(array_keys(self::ROLES)) as $name) {
            $level = $auth->getRole($name);
            if ($level !== null) {
                $auth->remove($level);
            }
        }

        return true;
    }
}
