<?php

declare(strict_types=1);

/**
 * Child process for BattleGameConcurrencyTest: runs one domain action over a list of games, starting
 * at a shared wall-clock barrier so two workers really overlap. Prints one JSON line:
 * {"ok": n, "fail": n, "errors": [..distinct messages..]}.
 *
 * Usage: php bgl-concurrency-worker.php <save|copy|unsave_save> <uid> <barrier-float> <id,id,...> [repeat]
 */

[$_, $action, $uid, $barrier, $ids] = $argv;
$repeat = (int) ($argv[5] ?? 1);
require dirname(__DIR__) . '/bootstrap.php';

$bg = new BattleGame();
$ok = 0;
$fail = 0;
$errors = [];
while (microtime(true) < (float) $barrier) {
    usleep(200);
}
for ($r = 0; $r < $repeat; $r++) {
    foreach (array_filter(array_map('intval', explode(',', $ids))) as $id) {
        if ($action === 'save') {
            $res = $bg->save($id, (int) $uid);
        } elseif ($action === 'copy') {
            $res = $bg->copy($id, (int) $uid);
        } else {
            $res = $bg->unsave($id, (int) $uid);
            if ($res['Status'] === 0) {
                $res = $bg->save($id, (int) $uid);
            }
        }
        if ($res['Status'] === 0) {
            $ok++;
        } else {
            $fail++;
            $errors[$res['Error']] = true;
        }
    }
}
echo json_encode(['ok' => $ok, 'fail' => $fail, 'errors' => array_keys($errors)]), "\n";
