<?php

return [
    'branch' => 'taichung',
    'branch_label' => '台中',

    // amount 為原價；amount_changes 為「生效日 => 新價」，依上課日期（BusinessDate）套用。
    // 調價時須同步更新 mongo-sync/create-activity-checkin.js 的 validator 並執行 --run。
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
