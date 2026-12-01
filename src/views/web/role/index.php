<?php

use portalium\theme\widgets\GridView;
use portalium\theme\widgets\Panel;
use portalium\workspace\models\WorkspaceRole;
use portalium\workspace\Module;
use yii\helpers\Html;

/** @var yii\web\View $this */
/** @var portalium\workspace\models\Workspace $workspace */
/** @var yii\data\ArrayDataProvider $dataProvider */
/** @var array<int,string> $memberCounts id_workspace_role => member count in this workspace */
/** @var bool $canEdit */
/** @var bool $canEditSystem */
/** @var bool $canUpdate */
/** @var bool $canDelete */

$this->title = Module::t('Workspace roles');
$this->params['breadcrumbs'][] = ['label' => Module::t('Workspaces'), 'url' => ['/workspace/default/index']];
$this->params['breadcrumbs'][] = ['label' => $workspace->displayTitle(), 'url' => ['/workspace/default/view', 'id' => $workspace->id_workspace]];
$this->params['breadcrumbs'][] = ['label' => Module::t('Members'), 'url' => ['/workspace/member/index', 'id' => $workspace->id_workspace]];
$this->params['breadcrumbs'][] = $this->title;

$header = [];
if ($canEdit) {
    $header[] = Html::a('', ['create', 'id' => $workspace->id_workspace], [
        'class' => 'btn btn-success fa fa-plus',
        'title' => Module::t('New workspace role'),
    ]);
}
$scopeHtml = static fn (WorkspaceRole $role) => $role->isSystem()
    ? Html::tag('span', Module::t('All workspaces'), ['class' => 'badge text-bg-info mb-1'])
    : Html::tag('span', Module::t('This workspace'), ['class' => 'badge bg-secondary mb-1']);
$moduleRolesHtml = static function (WorkspaceRole $role) {
    $lines = [];
    foreach ($role->modulesByRole() as $moduleRole => $labels) {
        $lines[] = Html::tag(
            'div',
            Html::tag('span', Html::encode($moduleRole), ['class' => 'badge bg-secondary me-1']) . Html::encode(implode(', ', $labels)),
            ['class' => 'mb-1']
        );
    }
    return implode('', $lines);
};
?>
<div class="workspace-role-index">
    <?php Panel::begin([
        'title' => Html::encode($this->title),
        'actions' => ['header' => $header],
    ]) ?>

    <?= GridView::widget([
        'dataProvider' => $dataProvider,
        'columns' => [
            [
                'label' => Module::t('Name'),
                'format' => 'raw',
                'contentOptions' => ['class' => 'text-wrap'],
                'value' => static function (WorkspaceRole $role) use ($moduleRolesHtml, $scopeHtml) {
                    $html = Html::tag('div', Html::encode($role->name));
                    if ($role->description) {
                        $html .= Html::tag('div', Html::encode($role->description), ['class' => 'small text-body-secondary']);
                    }
                    $html .= Html::tag('div', $scopeHtml($role) . $moduleRolesHtml($role), ['class' => 'd-lg-none mt-2 small']);
                    return $html;
                },
            ],
            [
                'label' => Module::t('Scope'),
                'format' => 'raw',
                'headerOptions' => ['class' => 'd-none d-lg-table-cell'],
                'contentOptions' => ['class' => 'd-none d-lg-table-cell'],
                'value' => $scopeHtml,
            ],
            [
                'label' => Module::t('Module roles'),
                'format' => 'raw',
                'headerOptions' => ['class' => 'd-none d-lg-table-cell'],
                'contentOptions' => ['class' => 'text-wrap d-none d-lg-table-cell'],
                'value' => $moduleRolesHtml,
            ],
            [
                'label' => Module::t('Members'),
                'value' => static fn (WorkspaceRole $role) => (int) ($memberCounts[$role->id_workspace_role] ?? 0),
            ],
            [
                'label' => '',
                'format' => 'raw',
                'contentOptions' => ['class' => 'text-end text-nowrap'],
                'value' => static function (WorkspaceRole $role) use ($workspace, $canUpdate, $canDelete, $canEditSystem, $memberCounts) {
                    $mayUpdate = $role->isSystem() ? $canEditSystem : $canUpdate;
                    $mayDelete = $role->isSystem() ? $canEditSystem : $canDelete;
                    $count = (int) ($memberCounts[$role->id_workspace_role] ?? 0);
                    $confirm = $role->isSystem()
                        ? Module::t('Delete {role}? It is removed from every workspace and its members lose the module roles it gave.', ['role' => $role->name])
                        : Module::t('Delete {role}? Its {n} members here lose the module roles it gave.', ['role' => $role->name, 'n' => $count]);
                    $buttons = [];
                    if ($mayUpdate) {
                        $buttons[] = Html::a('', ['update', 'id' => $workspace->id_workspace, 'id_role' => $role->id_workspace_role], [
                            'class' => 'btn btn-warning fa fa-pencil',
                            'title' => Module::t('Edit'),
                        ]);
                    }
                    if ($mayDelete) {
                        $buttons[] = Html::a('', ['delete', 'id' => $workspace->id_workspace, 'id_role' => $role->id_workspace_role], [
                            'class' => 'btn btn-danger fa fa-trash',
                            'title' => Module::t('Delete'),
                            'data' => ['method' => 'post', 'confirm' => $confirm],
                        ]);
                    }
                    return implode(' ', $buttons);
                },
            ],
        ],
        'layout' => '{items}{summary}{pagesizer}{pager}',
    ]) ?>

    <?php Panel::end() ?>
</div>
