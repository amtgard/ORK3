<?php

/**
 * BattleGameRandomSlots — CA-03's server slot: the "Surprise me" button in the library toolbar (slot library_toolbar). The current
 * filters ride along as JSON in a data attribute; battlegame-x-random.js posts them to the `random` action. Cuttable with CA-03.
 *
 * NOTE: startup.php instantiates every class in system/lib/ork3 with `new X()`; the constructor stays public and default.
 */
final class BattleGameRandomSlots
{
    /** @param array $ctx {scope, filters: the normalised library filters, uid, route} */
    public static function toolbar(array $ctx): string
    {
        $f = (array) ($ctx['filters'] ?? []);
        // Paging is not a filter; the result is one game.
        unset($f['page'], $f['per_page']);
        $json = json_encode($f, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_PARTIAL_OUTPUT_ON_ERROR);
        $json = is_string($json) && strlen($json) <= 3500 ? $json : '{}';
        return "\t\t" . '<button type="button" class="bgl-btn" id="bgx-random" data-filters="' . htmlspecialchars($json, ENT_QUOTES, 'UTF-8') . '">'
            . '<i class="fas fa-dice" aria-hidden="true"></i> Surprise me</button>' . "\n"
            . "\t\t" . '<div class="bgx-random-result" id="bgx-random-result" role="status" aria-live="polite" hidden></div>' . "\n";
    }
}
