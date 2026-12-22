<?php
/**
 * BattleGameX_kit.tpl — CA-09, a park's prop kit. Vars from Controller_BattleGameX: $KitConfig (JSON for the script).
 * Everything is drawn by battlegame-x-kit.js with textContent; the JSON below is encoded with the JSON_HEX flags.
 */
$h = static fn($v) => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
$park     = $KitConfig['park'];
$BglShell = ['title' => $park['name'] . ' prop kit', 'icon' => 'fa-box-open', 'section' => 'kit',
	'chips' => [['fa-tree', $park['name'], UIR . 'Park/profile/' . (int) $park['id']]]];
if ((int) $park['id'] !== (int) ($BglNav['park_id'] ?? 0)) {
	$BglShell += ['park_id' => (int) $park['id'], 'exact' => true, 'crumbs' => [
		['Battle games', UIR . 'BattleGame/index'], [$park['name'], UIR . 'BattleGame/index/Park/' . (int) $park['id']], ['Prop kit', null]]];
}
?>
<link rel="stylesheet" href="<?= HTTP_TEMPLATE ?>default/style/reports.css?v=<?= filemtime(__DIR__ . '/style/reports.css') ?>">
<link rel="stylesheet" href="https://cdn.datatables.net/1.13.8/css/jquery.dataTables.min.css">
<link rel="stylesheet" href="<?= HTTP_TEMPLATE ?>default/style/battlegame.css?v=<?= filemtime(__DIR__ . '/style/battlegame.css') ?>">
<link rel="stylesheet" href="<?= HTTP_TEMPLATE ?>default/style/battlegame-x-kit.css?v=<?= filemtime(__DIR__ . '/style/battlegame-x-kit.css') ?>">
<div class="rp-root qt-page bgl-root bgx-kit-page">
<?php include __DIR__ . '/BattleGame_shell.tpl'; ?>
	<div class="rp-context"><i class="fas fa-info-circle rp-context-icon" aria-hidden="true"></i><span>What this park keeps for battle games. <?= !empty($KitConfig['canEdit']) ? 'Games that need these are offered first in the suggestions. Only your park\'s players see notes.' : 'Officers keep this list.' ?></span></div>
	<div class="rp-table-area" id="bgx-kit"><noscript><p class="bgl-error">The prop kit needs JavaScript.</p></noscript></div>
</div>
<script src="https://cdn.datatables.net/1.13.8/js/jquery.dataTables.min.js"></script>
<script>window.BglKit = <?= json_encode($KitConfig, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;</script>
<script src="<?= HTTP_TEMPLATE ?>default/script/battlegame-x-kit.js?v=<?= filemtime(__DIR__ . '/script/battlegame-x-kit.js') ?>"></script>
