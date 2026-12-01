<?php

use portalium\site\Module as SiteModule;
use portalium\theme\widgets\ActiveForm;
use portalium\workspace\Module;
use yii\helpers\Html;

/** @var yii\web\View $this */
/** @var string $name */
/** @var string $message */
/** @var string $module */
/** @var string $role */
/** @var bool $pending */

$this->title = $name;
?>
<div class="site-error">
    <h1><?= Html::encode($this->title) ?></h1>
    <div class="alert alert-danger">
        <?= nl2br(Html::encode($message)) ?>
    </div>
    <?php if ($pending) : ?>
        <p><?= Module::t('Your request for {role} in {module} is waiting for the workspace owner.', ['role' => Html::encode($role), 'module' => Html::encode($module)]) ?></p>
    <?php else : ?>
        <?php ActiveForm::begin(['action' => ['/workspace/access-request/create'], 'options' => ['class' => 'mb-3']]) ?>
        <p><?= Module::t('This page needs {role} in {module}.', ['role' => Html::encode($role), 'module' => Html::encode($module)]) ?></p>
        <?= Html::submitButton(Module::t('Ask for access'), ['class' => 'btn btn-success']) ?>
        <?php ActiveForm::end() ?>
    <?php endif; ?>
    <p><?= SiteModule::t('Please contact us if you think this is a server error.') ?></p>
</div>
