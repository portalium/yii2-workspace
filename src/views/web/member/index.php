<?php

use kartik\select2\Select2;
use portalium\theme\widgets\ActiveForm;
use portalium\theme\widgets\GridView;
use portalium\theme\widgets\Modal;
use portalium\theme\widgets\Panel;
use portalium\workspace\bundles\MemberAsset;
use portalium\workspace\models\WorkspaceAccessRequest;
use portalium\workspace\models\WorkspaceRole;
use portalium\workspace\Module;
use portalium\theme\helpers\Html;
use yii\grid\CheckboxColumn;
use yii\helpers\Json;

/** @var yii\web\View $this */
/** @var portalium\workspace\models\Workspace $workspace */
/** @var yii\data\ArrayDataProvider $dataProvider */
/** @var portalium\workspace\models\WorkspaceRole[] $roles */
/** @var array<int,string> $users */
/** @var bool $canAssign */
/** @var bool $canRemove */
/** @var bool $canModuleRoles */
/** @var bool $canGrant */
/** @var bool $canSeeRoles */
/** @var bool $canAddAnyUser */
/** @var int $ownerId */
/** @var array<string,array{0:string,1:string[]}> $modules id_module => [label, roles] */
/** @var array<string,string> $adminRoles id_module => workspace admin role the owner keeps */
/** @var yii\data\ArrayDataProvider $requests pending access requests */

$this->title = Module::t('Members');
$this->params['breadcrumbs'][] = ['label' => Module::t('Workspaces'), 'url' => ['/workspace/default/index']];
$this->params['breadcrumbs'][] = ['label' => $workspace->displayTitle(), 'url' => ['/workspace/default/view', 'id' => $workspace->id_workspace]];
$this->params['breadcrumbs'][] = $this->title;
MemberAsset::register($this);

$header = [];
if ($canAssign) {
    $header[] = Html::button('', [
        'class' => 'btn btn-success fa fa-plus',
        'title' => Module::t('Add member'),
        'id' => 'member-add',
    ]);
}
if ($canGrant) {
    $header[] = Html::button('', [
        'class' => 'btn btn-primary fa fa-users',
        'title' => Module::t('Give workspace roles to the selected members'),
        'id' => 'member-bulk',
    ]);
}
if ($canSeeRoles) {
    $header[] = Html::a('', ['/workspace/role/index', 'id' => $workspace->id_workspace], [
        'class' => 'btn btn-info fa fa-key',
        'title' => Module::t('Workspace roles'),
    ]);
}
$rolesHtml = static function (array $member): string {
    if ($member['roles'] === []) {
        return Html::tag('span', Module::t('None'), ['class' => 'text-body-secondary']);
    }
    return implode(' ', array_map(
        static fn (string $name) => Html::tag('span', Html::encode($name), ['class' => 'badge bg-primary']),
        $member['roles']
    ));
};
$moduleRolesHtml = static function (array $member): string {
    $text = Html::tag('span', Module::t('{n} module roles', ['n' => count($member['moduleRoles'])]), [
        'title' => implode(', ', $member['moduleRoles']),
    ]);
    if ($member['manual'] !== []) {
        $text .= ' ' . Html::tag('span', Module::t('{n} given by hand', ['n' => count($member['manual'])]), [
            'class' => 'badge bg-secondary',
            'title' => implode(', ', $member['manual']),
        ]);
    }
    return $text;
};
?>
<div class="workspace-member-index">
    <?php Panel::begin([
        'title' => Html::encode($this->title),
        'actions' => ['header' => $header],
    ]) ?>

    <?= GridView::widget([
        'id' => 'member-grid',
        'dataProvider' => $dataProvider,
        'columns' => array_merge($canGrant ? [['class' => CheckboxColumn::class]] : [], [
            [
                'label' => Module::t('User'),
                'format' => 'raw',
                'contentOptions' => ['class' => 'text-wrap'],
                'value' => static function (array $member) use ($ownerId, $rolesHtml, $moduleRolesHtml) {
                    $name = Html::encode($member['username']);
                    if ($member['id_user'] === $ownerId) {
                        $name .= ' ' . Html::tag('span', Module::t('Owner'), ['class' => 'badge bg-secondary']);
                    }
                    return Html::tag('div', $name) . Html::tag('div', Html::encode($member['email']), ['class' => 'small text-body-secondary'])
                        . Html::tag('div', ($member['roles'] === [] ? '' : $rolesHtml($member) . ' ') . $moduleRolesHtml($member), ['class' => 'd-lg-none mt-1 small']);
                },
            ],
            [
                'label' => Module::t('Workspace roles'),
                'format' => 'raw',
                'headerOptions' => ['class' => 'd-none d-lg-table-cell'],
                'contentOptions' => ['class' => 'd-none d-lg-table-cell'],
                'value' => $rolesHtml,
            ],
            [
                'label' => Module::t('Module roles'),
                'format' => 'raw',
                'headerOptions' => ['class' => 'd-none d-lg-table-cell'],
                'contentOptions' => ['class' => 'd-none d-lg-table-cell'],
                'value' => $moduleRolesHtml,
            ],
            [
                'label' => '',
                'format' => 'raw',
                'contentOptions' => ['class' => 'text-end text-nowrap'],
                'value' => static function (array $member) use ($workspace, $canAssign, $canModuleRoles, $canRemove, $ownerId) {
                    $buttons = [];
                    if ($canAssign) {
                        $buttons[] = Html::button('', [
                            'class' => 'btn btn-warning fa fa-pencil member-edit',
                            'title' => Module::t('Change workspace roles'),
                            'data-user' => $member['id_user'],
                            'data-username' => $member['username'],
                            'data-roles' => Json::encode(array_keys($member['roles'])),
                        ]);
                    }
                    if ($canModuleRoles) {
                        $buttons[] = Html::button('', [
                            'class' => 'btn btn-primary fa fa-sliders member-modules',
                            'title' => Module::t('Module roles'),
                            'data-user' => $member['id_user'],
                            'data-username' => $member['username'],
                            'data-hand' => Json::encode((object) $member['hand']),
                            'data-given' => Json::encode((object) $member['given']),
                            'data-owner' => $member['id_user'] === $ownerId ? 1 : 0,
                            'data-has-roles' => count($member['roles']),
                        ]);
                    }
                    if ($canRemove && $member['id_user'] !== $ownerId) {
                        $buttons[] = Html::a('', ['remove', 'id' => $workspace->id_workspace, 'id_user' => $member['id_user']], [
                            'class' => 'btn btn-danger fa fa-trash',
                            'title' => Module::t('Remove from workspace'),
                            'data' => [
                                'method' => 'post',
                                'confirm' => Module::t(
                                    'Remove {user} from this workspace? All of their module roles here are deleted.',
                                    ['user' => $member['username']]
                                ),
                            ],
                        ]);
                    }
                    return implode(' ', $buttons);
                },
            ],
        ]),
        'layout' => '{items}{summary}{pagesizer}{pager}',
    ]) ?>

    <?php Panel::end() ?>

    <?php if ($requests->getTotalCount() > 0) : ?>
        <?php Panel::begin(['title' => Html::encode(Module::t('Access requests'))]) ?>
        <?= GridView::widget([
            'id' => 'member-requests',
            'dataProvider' => $requests,
            'columns' => [
                [
                    'label' => Module::t('User'),
                    'value' => static fn (WorkspaceAccessRequest $request) => $request->user->username ?? $request->id_user,
                ],
                [
                    'label' => Module::t('Asks for'),
                    'value' => static fn (WorkspaceAccessRequest $request) => WorkspaceRole::moduleLabel($request->id_module) . ' · ' . $request->role,
                ],
                [
                    'label' => Module::t('Page'),
                    'value' => static fn (WorkspaceAccessRequest $request) => '/' . ltrim($request->route, '/'),
                ],
                [
                    'label' => Module::t('Date'),
                    'value' => static fn (WorkspaceAccessRequest $request) => $request->date_create,
                ],
                [
                    'label' => '',
                    'format' => 'raw',
                    'contentOptions' => ['class' => 'text-end text-nowrap'],
                    'value' => static function (WorkspaceAccessRequest $request) use ($workspace) {
                        $params = ['id' => $workspace->id_workspace, 'id_request' => $request->id_access_request];
                        return Html::a('', array_merge(['/workspace/access-request/approve'], $params), [
                            'class' => 'btn btn-success fa fa-check',
                            'title' => Module::t('Approve'),
                            'data' => ['method' => 'post', 'confirm' => Module::t('Approve this request?')],
                        ]) . ' ' . Html::a('', array_merge(['/workspace/access-request/reject'], $params), [
                            'class' => 'btn btn-danger fa fa-times',
                            'title' => Module::t('Reject'),
                            'data' => ['method' => 'post', 'confirm' => Module::t('Reject this request?')],
                        ]);
                    },
                ],
            ],
            'layout' => '{items}{summary}{pager}',
        ]) ?>
        <?php Panel::end() ?>
    <?php endif; ?>

    <?php if ($canAssign) : ?>
        <?php ActiveForm::begin([
            'id' => 'member-form',
            'action' => ['save', 'id' => $workspace->id_workspace],
            'enableClientValidation' => false,
        ]) ?>
        <?php Modal::begin([
            'options' => ['id' => 'member-modal'],
            'title' => Html::tag('span', Module::t('Add member'), [
                'id' => 'member-modal-title',
                'data-add' => Module::t('Add member'),
                'data-edit' => Module::t('Change workspace roles'),
            ]),
            'footer' => Html::submitButton(Module::t('Save'), ['class' => 'btn btn-success']),
        ]) ?>
        <?= Html::hiddenInput('id_user', '', ['id' => 'member-id-user']) ?>
        <?= Html::hiddenInput('mode', 'add', ['id' => 'member-mode']) ?>
        <div class="alert alert-danger d-none" role="alert" id="member-error"
            data-no-user="<?= Html::encode(Module::t('Select a user first.')) ?>"
            data-no-role="<?= Html::encode(Module::t('Choose at least one workspace role.')) ?>"></div>
        <div class="mb-3" id="member-user-field">
            <?= Html::label(Module::t('User'), 'member-user', ['class' => 'form-label']) ?>
            <?= Select2::widget([
                'name' => 'member_user',
                'id' => 'member-user',
                'data' => $users,
                'options' => ['placeholder' => Module::t('Select a user ...')],
                'pluginOptions' => ['dropdownParent' => '#member-modal', 'allowClear' => true],
            ]) ?>
            <?php if (!$canAddAnyUser) : ?>
                <div class="form-text d-flex flex-wrap align-items-center gap-2">
                    <span><?= Module::t('Only members of this workspace are listed.') ?></span>
                    <?= Html::a(Module::t('Send Invitation'), ['/workspace/invitation/index', 'id' => $workspace->id_workspace, 'open' => 1], [
                        'class' => 'btn btn-info btn-sm',
                    ]) ?>
                </div>
            <?php endif; ?>
        </div>
        <div class="mb-3 d-none" id="member-user-name"></div>
        <fieldset>
            <legend class="form-label fs-6"><?= Module::t('Workspace roles') ?></legend>
            <?php if ($roles === []) : ?>
                <div class="d-flex flex-wrap align-items-center gap-2 mb-2">
                    <span class="text-body-secondary"><?= Module::t('There is no workspace role yet.') ?></span>
                    <?= Html::a(Module::t('New workspace role'), ['/workspace/role/create', 'id' => $workspace->id_workspace], [
                        'class' => 'btn btn-success btn-sm',
                    ]) ?>
                </div>
            <?php endif; ?>
            <?php foreach ($roles as $role) : ?>
                <?php $inputId = 'member-role-' . $role->id_workspace_role; ?>
                <div class="form-check mb-2">
                    <?= Html::checkbox('roles[]', false, [
                        'value' => $role->id_workspace_role,
                        'id' => $inputId,
                        'class' => 'form-check-input member-role',
                    ]) ?>
                    <label class="form-check-label" for="<?= $inputId ?>">
                        <?= Html::encode($role->name) ?>
                        <?php if ($role->isSystem()) : ?>
                            <span class="badge text-bg-info"><?= Module::t('All workspaces') ?></span>
                        <?php endif; ?>
                        <span class="d-block small text-body-secondary">
                            <?= Html::encode($role->moduleRolesText()) ?>
                        </span>
                    </label>
                </div>
            <?php endforeach; ?>
        </fieldset>
        <?php Modal::end() ?>
        <?php ActiveForm::end() ?>
    <?php endif; ?>

    <?php if ($canModuleRoles) : ?>
        <?php ActiveForm::begin([
            'id' => 'member-modules-form',
            'action' => ['module-roles', 'id' => $workspace->id_workspace],
            'enableClientValidation' => false,
            'options' => ['data-admin' => Json::encode((object) $adminRoles)],
        ]) ?>
        <?php Modal::begin([
            'options' => ['id' => 'member-modules-modal', 'data-owner-keeps' => Module::t('The owner keeps this role.')],
            'size' => Modal::SIZE_LARGE,
            'title' => Html::tag('span', Module::t('Module roles'), ['id' => 'member-modules-title']),
            'footer' => Html::submitButton(Module::t('Remove hand-given roles'), [
                'class' => 'btn btn-danger',
                'name' => 'clear',
                'value' => '1',
                'id' => 'member-modules-clear',
                'data-ask' => Module::t('Remove every module role given by hand? The member keeps what their workspace roles give.'),
            ]) . ' ' . Html::submitButton(Module::t('Save'), ['class' => 'btn btn-success']),
        ]) ?>
        <?= Html::hiddenInput('id_user', '', ['id' => 'member-modules-id-user']) ?>
        <div class="alert alert-danger d-none" role="alert" id="member-modules-error"
            data-empty="<?= Html::encode(Module::t('Choose at least one module role. To take someone out of the workspace, use the trash button (Remove from workspace).')) ?>"></div>
        <?= Html::hiddenInput('page', (string) Yii::$app->request->get('page', ''), ['id' => 'member-modules-page']) ?>
        <div class="table-responsive">
            <table class="table table-sm align-middle mb-0">
                <thead>
                    <tr>
                        <th><?= Module::t('Module') ?></th>
                        <th><?= Module::t('Given by hand') ?></th>
                        <th><?= Module::t('From workspace roles') ?></th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($modules as $key => [$label, $moduleRoles]) : ?>
                        <tr>
                            <td class="text-nowrap"><?= Html::encode($label) ?></td>
                            <td>
                                <?= Html::radioList('modules[' . $key . ']', '', ['' => Module::t('None')] + array_combine($moduleRoles, $moduleRoles), [
                                    'class' => 'member-module-roles',
                                    'data-module' => $key,
                                    'role' => 'radiogroup',
                                    'aria-label' => $label,
                                    'pillMutedValues' => [''],
                                ]) ?>
                            </td>
                            <td class="small text-body-secondary member-module-given" data-module="<?= Html::encode($key) ?>"></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php Modal::end() ?>
        <?php ActiveForm::end() ?>
    <?php endif; ?>

    <?php if ($canGrant) : ?>
        <?php ActiveForm::begin([
            'id' => 'member-bulk-form',
            'action' => ['grant-roles', 'id' => $workspace->id_workspace],
            'enableClientValidation' => false,
        ]) ?>
        <?php Modal::begin([
            'options' => ['id' => 'member-bulk-modal'],
            'title' => Html::tag('span', Module::t('Give workspace roles to the selected members'), [
                'id' => 'member-bulk-title',
                'data-count' => Module::t('Give workspace roles to {n} members', ['n' => '__N__']),
            ]),
            'footer' => Html::submitButton(Module::t('Save'), ['class' => 'btn btn-success']),
        ]) ?>
        <?= Html::hiddenInput('page', (string) Yii::$app->request->get('page', '')) ?>
        <div id="member-bulk-ids"></div>
        <div class="alert alert-danger d-none" role="alert" id="member-bulk-error"
            data-no-member="<?= Html::encode(Module::t('Select members in the list first.')) ?>"
            data-no-role="<?= Html::encode(Module::t('Choose at least one workspace role.')) ?>"></div>
        <fieldset class="mb-3">
            <legend class="form-label fs-6"><?= Module::t('Workspace roles') ?></legend>
            <?php foreach ($roles as $role) : ?>
                <?php $inputId = 'member-bulk-role-' . $role->id_workspace_role; ?>
                <div class="form-check mb-2">
                    <?= Html::checkbox('roles[]', false, [
                        'value' => $role->id_workspace_role,
                        'id' => $inputId,
                        'class' => 'form-check-input member-bulk-role',
                    ]) ?>
                    <label class="form-check-label" for="<?= $inputId ?>">
                        <?= Html::encode($role->name) ?>
                        <span class="d-block small text-body-secondary"><?= Html::encode($role->moduleRolesText()) ?></span>
                    </label>
                </div>
            <?php endforeach; ?>
        </fieldset>
        <div class="form-check">
            <?= Html::checkbox('clear_hand', false, ['value' => 1, 'id' => 'member-bulk-clear', 'class' => 'form-check-input']) ?>
            <label class="form-check-label" for="member-bulk-clear"><?= Module::t('Also remove their module roles given by hand') ?></label>
        </div>
        <?php Modal::end() ?>
        <?php ActiveForm::end() ?>
    <?php endif; ?>
</div>
