<?php
/**
 * 依 config/taichung.php 的價格，更新 ActivityCheckin validator 的金額規則。
 * 由 01-render-deploy.sh 在容器啟動時執行；規則已是最新則不寫入。
 * 只替換金額規則（$and[1].$or），不動欄位驗證與任何課程紀錄。
 */

use MongoDB\Driver\Command;
use MongoDB\Driver\Manager;

const COLLECTION = 'ActivityCheckin';

function buildPriceRules(array $activities)
{
    $rules = [];
    foreach ($activities as $type => $activity) {
        $changes = $activity['amount_changes'] ?? [];
        ksort($changes);
        $dates = array_keys($changes);
        $amounts = array_merge([$activity['amount']], array_values($changes));

        foreach ($amounts as $i => $amount) {
            $rule = [
                'ActivityType' => $type,
                'ActivityName' => $activity['label'],
                'Amount' => $amount,
            ];
            $range = [];
            if ($i > 0) {
                $range['$gte'] = $dates[$i - 1];
            }
            if (isset($dates[$i])) {
                $range['$lt'] = $dates[$i];
            }
            if ($range) {
                $rule['BusinessDate'] = $range;
            }
            $rules[] = $rule;
        }
    }

    return $rules;
}

try {
    $config = require __DIR__ . '/../config/taichung.php';
    $rules = buildPriceRules($config['activities']);

    $db = getenv('DB_DATABASE');
    $manager = new Manager(getenv('DB_DSN'), ['serverSelectionTimeoutMS' => 10000]);
    $found = $manager->executeCommand($db, new Command([
        'listCollections' => 1,
        'filter' => ['name' => COLLECTION],
    ]))->toArray();

    $validator = $found[0]->options->validator ?? null;
    if (!isset($validator->{'$and'}[1]->{'$or'})) {
        throw new RuntimeException('找不到預期的金額規則，未做任何變更');
    }

    if (json_encode($validator->{'$and'}[1]->{'$or'}) === json_encode($rules)) {
        echo "[taichung-validator] 金額規則已是最新\n";
        exit(0);
    }

    $validator->{'$and'}[1]->{'$or'} = $rules;
    $manager->executeCommand($db, new Command([
        'collMod' => COLLECTION,
        'validator' => $validator,
    ]));
    echo "[taichung-validator] 金額規則已更新\n";
    foreach ($rules as $rule) {
        echo '[taichung-validator] ' . json_encode($rule, JSON_UNESCAPED_UNICODE) . "\n";
    }
} catch (Throwable $e) {
    // 只記類別與代碼，連線錯誤訊息可能含主機資訊
    $detail = $e instanceof RuntimeException && get_class($e) === 'RuntimeException' ? $e->getMessage() : '代碼 ' . $e->getCode();
    echo '[taichung-validator] 更新失敗：' . get_class($e) . ' ' . $detail . "\n";
    exit(1);
}
