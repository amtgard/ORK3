<?php

declare(strict_types=1);

/**
 * Child process for BattleGameConcurrencyTest: runs one domain action over a list of games, starting
 * at a shared wall-clock barrier so two workers really overlap. Prints one JSON line:
 * {"ok": n, "fail": n, "errors": [..distinct messages..]}.
 *
 * Usage: php bgl-concurrency-worker.php <save|copy|unsave_save|transfer_self|field_save|layout_save|field_create_park|field_create_kingdom>
 *        <uid> <barrier-float> <id,id,...> [repeat] [rev, field_save and layout_save only]
 * field_create_*: each id is the park or kingdom that keeps the new field.
 */

[$_, $action, $uid, $barrier, $ids] = $argv;
$repeat = (int) ($argv[5] ?? 1);
require dirname(__DIR__) . '/bootstrap.php';

$bg = new BattleGame();
$fieldRev = (int) ($argv[6] ?? 1);
$fields = new BattleGameField();
$layouts = new BattleGameLayout();
$ok = 0;
$fail = 0;
$errors = [];
while (microtime(true) < (float) $barrier) {
    usleep(200);
}
for ($r = 0; $r < $repeat; $r++) {
    foreach (array_filter(array_map('intval', explode(',', $ids))) as $id) {
        if ($action === 'field_save') {
            // Every worker posts the revision it "loaded"; the map text is the same, the rev is what is checked.
            $res = $fields->saveDoc($id, (int) $uid, json_encode(json_decode((string) file_get_contents(dirname(__DIR__) . '/fixtures/battlegame-maps/field-valid-l-shape.json'), true)['doc']), $fieldRev);
            if ($res['Status'] !== 0 && !empty($res['Stale'])) {
                $res = ['Status' => 1, 'Error' => 'stale'];
            }
        } elseif ($action === 'layout_save') {
            // The stored document is re-posted; only the revision it claims to have loaded decides who wins.
            $row = $layouts->getRow($id);
            $res = $layouts->saveDoc($id, (int) $uid, (string) $row['doc'], $fieldRev);
            if ($res['Status'] !== 0 && !empty($res['Stale'])) {
                $res = ['Status' => 1, 'Error' => 'stale'];
            }
        } elseif ($action === 'field_create_park' || $action === 'field_create_kingdom') {
            $meta = ['name' => 'BGLRACE field',   // not BGLTEST: found by creator in teardown, not by a parallel suite's name sweep
                     'address' => '', 'notes' => '', 'surface' => 'grass', 'environment' => 'outdoor', 'park_id' => 0];
            $raw  = json_encode(json_decode((string) file_get_contents(dirname(__DIR__) . '/fixtures/battlegame-maps/field-valid-rect.json'), true)['doc']);
            $res  = $fields->create((int) $uid, substr($action, 13), $id, $meta, $raw);
        } elseif ($action === 'save') {
            $res = $bg->save($id, (int) $uid);
        } elseif ($action === 'transfer_self') {
            $res = $bg->transfer($id, (int) $uid, 'player', (int) $uid);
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
