<?php

namespace portalium\workspace\bundles;

use yii\web\AssetBundle;

class MemberAsset extends AssetBundle
{
    public $sourcePath = '@vendor/portalium/yii2-workspace/src/assets/member';

    public $js = [
        'js/member.js',
    ];

    public $depends = [
        'portalium\theme\bundles\AppAsset',
    ];

    public $publishOptions = [
        'forceCopy' => YII_DEBUG,
    ];

    public $jsOptions = [
        'position' => \yii\web\View::POS_END,
        'appendTimestamp' => true,
    ];
}
