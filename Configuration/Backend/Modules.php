<?php

declare(strict_types=1);

use RootBa\SparkInt\Controller\Backend\NewsAdminController;

return [
    'web_spark_news' => [
        'parent' => 'web',
        'position' => ['after' => 'web_list'],
        'access' => 'user',
        'workspaces' => '*',
        'path' => '/module/web/spark-news',
        'iconIdentifier' => 'content-news',
        'inheritNavigationComponentFromMainModule' => false,
        'navigationComponent' => '',
        'labels' => 'LLL:EXT:spark_int/Resources/Private/Language/locallang_mod.xlf',
        'extensionName' => 'SparkInt',
        'controllerActions' => [
            NewsAdminController::class => [
                'index',
                'templates',
                'useTemplate',
                'duplicateTemplate',
                'duplicate',
                'toggleHidden',
                'toggleTopNews',
            ],
        ],
    ],
];
