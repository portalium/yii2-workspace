<?php

use portalium\workspace\Module;
use yii\helpers\Html;
use portalium\workspace\models\InvitationForm;
use yii\jui\DatePicker;

/** @var portalium\workspace\models\WorkspaceRole[] $workspaceRoles */
/** @var int[] $selectedWorkspaceRoles */
/** @var int $workspaceId */

echo $form->field($model, 'emails')->textarea([
    'rows' => 3,
    'value' => is_array($model->emails) ? implode(', ', $model->emails) : $model->emails,
    'placeholder' => Module::t('name@company.com, second@company.com'),
])->hint(Module::t('Type the email addresses to invite, separated by commas or new lines.'));

echo $form->field($model, 'date_expire')->widget(DatePicker::classname(), [
    'dateFormat' => 'yyyy-MM-dd',
    'options' => ['class' => 'form-control', 'autocomplete' => 'off'],
    'clientOptions' => [
        'changeMonth' => true,
        'changeYear' => true,
        'minDate' => 0,
        'yearRange' => Date('Y') . ':' . (Date('Y') + 10),
    ],
])->hint(Module::t('Leave empty for {days} days.', ['days' => (int) filter_var(InvitationForm::DEFAULT_EXPIRY, FILTER_SANITIZE_NUMBER_INT)]));

$advancedOpen = false;
foreach ($dynamicModuleModel as $value) {
    if ($value !== null && $value !== '') {
        $advancedOpen = true;
    }
}
?>

<fieldset class="mb-3">
    <legend class="form-label fs-6"><?= Module::t('Workspace roles') ?></legend>
    <?php if ($workspaceRoles === []) : ?>
        <div class="d-flex flex-wrap align-items-center gap-2">
            <span class="text-body-secondary"><?= Module::t('There is no workspace role yet.') ?></span>
            <?= Html::a(Module::t('New workspace role'), ['/workspace/role/create', 'id' => $workspaceId], ['class' => 'btn btn-success btn-sm']) ?>
        </div>
    <?php endif; ?>
    <?php foreach ($workspaceRoles as $workspaceRole) : ?>
        <?php $inputId = 'invitation-role-' . $workspaceRole->id_workspace_role; ?>
        <div class="form-check mb-2">
            <?= Html::checkbox('workspace_roles[]', in_array((int) $workspaceRole->id_workspace_role, $selectedWorkspaceRoles, true), [
                'value' => $workspaceRole->id_workspace_role,
                'id' => $inputId,
                'class' => 'form-check-input',
            ]) ?>
            <label class="form-check-label" for="<?= $inputId ?>">
                <?= Html::encode($workspaceRole->name) ?>
                <span class="d-block small text-body-secondary"><?= Html::encode($workspaceRole->moduleRolesText()) ?></span>
            </label>
        </div>
    <?php endforeach; ?>
</fieldset>

<p class="mb-2">
    <?= Html::button(Module::t('Module roles one by one'), [
        'class' => 'btn btn-warning btn-sm',
        'data-bs-toggle' => 'collapse',
        'data-bs-target' => '#invitation-module-roles',
        'aria-expanded' => $advancedOpen ? 'true' : 'false',
        'aria-controls' => 'invitation-module-roles',
    ]) ?>
</p>

<div class="collapse<?= $advancedOpen ? ' show' : '' ?>" id="invitation-module-roles">
<div class="mb-3 row field-invitationform-emails required">
<label class="col-sm-2 col-form-label" for="invitationform-emails">Roles</label>
<div class="col-sm-10">
<div style="border-width: 1px; border-style: solid; border-color: #dee2e6; border-image: initial; padding-top: 13px;   padding-left: 10px;
    padding-right: 10px;
    margin-bottom: 1rem;">
    <?php
    foreach ($dynamicModuleModel as $key => $value) {
        $availableRole = [];
        foreach ($availableRoles[$key] as $role) {
            $availableRole[$role] = $role;
        }
        echo $form->field($dynamicModuleModel, $key)->dropDownList($availableRole, ['prompt' => 'Select Role', 'class' => 'form-control', 'style' => 'margin-bottom: 5px;']);
    }
    ?>
</div>
</div>
</div>
</div>
