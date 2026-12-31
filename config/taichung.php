<?php

return [
    'branch' => 'taichung',
    'branch_label' => '台中',

    // amount 為原價；amount_changes 為「生效日 => 新價」，依上課日期（BusinessDate）套用。
    // 資料庫金額規則由 scripts/update-taichung-validator.php 於部署時依此設定同步；
    // mongo-sync/create-activity-checkin.js 的 validator 也須保持一致。
    'activities' => [
        'asana' => [
            'label' => '體位法',
            'amount' => 300,
            'amount_changes' => [
                '2027-01-01' => 400,
            ],
        ],
        'chanting' => [
            'label' => '梵唱',
            'amount' => 100,
            'amount_changes' => [
                '2027-01-01' => 200,
            ],
        ],
    ],
];
