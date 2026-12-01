<?php

use yii\helpers\Html;
use portalium\workspace\Module;
use yii\widgets\DetailView;
use portalium\theme\widgets\Panel;

/** @var yii\web\View $this */
/** @var portalium\workspace\models\Workspace $model */

$this->title = $model->title;
$this->params['breadcrumbs'][] = ['label' => Module::t('Workspaces'), 'url' => ['index']];
$this->params['breadcrumbs'][] = $this->title;
\yii\web\YiiAsset::register($this);
$can = static fn (string $permission) => Yii::$app->user->can($permission, ['id_module' => 'workspace', 'model' => $model]);
?>
<div class="workspace-view">



    <p>
        <?php Panel::begin([
            'title' => Html::encode($this->title),
            'actions' => [
                // Only what the controllers will allow; members without these rights used to get a 403 behind them.
                'header' => array_values(array_filter([
                    $can('workspaceWebDefaultUpdate')
                        ? Html::a(Module::t(''), ['update', 'id' => $model->id_workspace], ['class' => 'fa fa-pencil btn btn-primary'])
                        : null,
                    $can('workspaceWebMemberIndex')
                        ? Html::a('', ['/workspace/member/index', 'id' => $model->id_workspace], ['class' => 'fa fa-users btn btn-primary', 'title' => Module::t('Members')])
                        : null,
                    $can('workspaceWebDefaultView')
                        ? Html::a(Module::t(''), ['/workspace/invitation/index', 'id' => $model->id_workspace], ['class' => 'fa fa-envelope btn btn-info', 'title' => Module::t('Invitations')])
                        : null,
                    $can('workspaceWebDefaultDelete')
                        ? Html::a(Module::t(''), ['delete', 'id' => $model->id_workspace], [
                            'class' => 'fa fa-trash btn btn-danger',
                            'data' => [
                                'confirm' => Module::t('Are you sure you want to delete this item?'),
                                'method' => 'post',
                            ],
                        ])
                        : null,
                ])),
            ]
        ]) ?>
        <?= DetailView::widget([
            'model' => $model,
            'attributes' => [
                'name',
                'title',
            ],
        ]) ?>
        <?php
        Panel::end()
        ?>

</div>