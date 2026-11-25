<?php

use portalium\theme\widgets\ActiveForm;
use portalium\theme\widgets\Panel;
use portalium\workspace\Module;
use portalium\theme\helpers\Html;

/** @var yii\web\View $this */
/** @var portalium\workspace\models\Workspace $workspace */
/** @var portalium\workspace\models\WorkspaceRole $role */
/** @var array<string,string> $moduleRoles id_module => chosen role */
/** @var array<string,array{label:string,roles:string[]}> $modules */
/** @var int $holders members holding this role, across workspaces for a system role */
/** @var bool $canEditSystem */
/** @var bool $isSystem */

$this->title = $role->isNewRecord ? Module::t('New workspace role') : $role->name;
$this->params['breadcrumbs'][] = ['label' => Module::t('Workspaces'), 'url' => ['/workspace/default/index']];
$this->params['breadcrumbs'][] = ['label' => $workspace->displayTitle(), 'url' => ['/workspace/default/view', 'id' => $workspace->id_workspace]];
$this->params['breadcrumbs'][] = ['label' => Module::t('Workspace roles'), 'url' => ['index', 'id' => $workspace->id_workspace]];
$this->params['breadcrumbs'][] = $this->title;

$footer = [];
if ($holders > 0) {
    $footer[] = Html::tag('span', Module::t('Saving updates the module roles of {n} members holding this role.', ['n' => $holders]), [
        'class' => 'text-body-secondary me-3',
    ]);
}
$footer[] = Html::submitButton(Module::t('Save'), ['class' => 'btn btn-success']);
?>
<div class="workspace-role-form">
    <?php $form = ActiveForm::begin() ?>
    <?php Panel::begin([
        'title' => Html::encode($this->title),
        'actions' => ['footer' => $footer],
    ]) ?>

    <div class="row">
        <div class="col-md-5"><?= $form->field($role, 'name')->textInput(['maxlength' => 64]) ?></div>
        <div class="col-md-7"><?= $form->field($role, 'description')->textInput(['maxlength' => 255]) ?></div>
    </div>

    <?php if ($role->isNewRecord && $canEditSystem) : ?>
        <div class="form-check mb-3">
            <?= Html::checkbox('system', $isSystem, ['id' => 'role-system', 'class' => 'form-check-input', 'value' => 1]) ?>
            <?= Html::label(Module::t('Usable in every workspace'), 'role-system', ['class' => 'form-check-label']) ?>
        </div>
    <?php elseif ($isSystem) : ?>
        <p><span class="badge bg-info text-dark"><?= Module::t('All workspaces') ?></span></p>
    <?php endif; ?>

    <div class="table-responsive">
        <table class="table align-middle">
            <thead>
                <tr>
                    <th scope="col"><?= Module::t('Module') ?></th>
                    <th scope="col"><?= Module::t('Role') ?></th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($modules as $key => $module) : ?>
                    <?php
                    $items = ['' => Module::t('No access')];
                    foreach ($module['roles'] as $moduleRole) {
                        $items[$moduleRole] = $moduleRole;
                    }
                    ?>
                    <tr>
                        <th scope="row" class="fw-normal">
                            <?= Html::encode($module['label']) ?>
                            <span class="d-block small text-body-secondary"><?= Html::encode($key) ?></span>
                        </th>
                        <td>
                            <?= Html::radioList('modules[' . $key . ']', $moduleRoles[$key] ?? '', $items, [
                                'aria-label' => $module['label'],
                                'pillMutedValues' => [''],
                            ]) ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>

    <?php Panel::end() ?>
    <?php ActiveForm::end() ?>
</div>
