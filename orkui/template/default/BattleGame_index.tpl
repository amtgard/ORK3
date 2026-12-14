<?php
/**
 * BattleGame_index.tpl — the battle game library (phase 1: the signed-in player's own games).
 *
 * Vars from Controller_BattleGame::index(): $Error, $SignedIn, $Mine (Rows, Total), $Page, $PageSize, $CanCreate.
 */
$h = static fn($v) => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
?>
<link rel="stylesheet" href="<?= HTTP_TEMPLATE ?>default/style/battlegame.css?v=<?= filemtime(__DIR__ . '/style/battlegame.css') ?>">
<div class="bgl-root">
<?php if (!empty($Error)) : ?>
	<div class="bgl-error" role="alert"><?= $h($Error) ?></div>
</div>
<?php return; endif; ?>

	<header class="bgl-header">
		<h1 class="bgl-title">Battle Game Library</h1>
<?php if (!empty($SignedIn) && !empty($CanCreate)) : ?>
		<a class="bgl-btn bgl-btn-primary" href="<?= UIR ?>BattleGame/create"><i class="fas fa-plus" aria-hidden="true"></i> New battle game</a>
<?php endif; ?>
	</header>

	<nav class="bgl-tabs" aria-label="Library sections">
		<a class="bgl-tab is-active" aria-current="page" href="<?= UIR ?>BattleGame/index">Mine</a>
	</nav>

<?php if (empty($SignedIn)) : ?>
	<div class="bgl-empty">
		<p>Sign in to write and keep battle games.</p>
		<a class="bgl-btn bgl-btn-primary" href="<?= UIR ?>Login/login">Sign in</a>
	</div>
<?php else :
	$rows  = $Mine['Rows'] ?? [];
	$total = (int) ($Mine['Total'] ?? 0);
	$size  = max(1, (int) $PageSize);
	$page  = max(1, (int) $Page);
	$pages = max(1, (int) ceil($total / $size));
	if (!$rows) : ?>
	<div class="bgl-empty">
		<p>You haven't written any battle games yet.</p>
<?php 	if (!empty($CanCreate)) : ?>
		<a class="bgl-btn bgl-btn-primary" href="<?= UIR ?>BattleGame/create"><i class="fas fa-plus" aria-hidden="true"></i> New battle game</a>
<?php 	endif; ?>
	</div>
<?php else : ?>
	<ul class="bgl-cards">
<?php 	foreach ($rows as $card) : ?>
		<li class="bgl-card">
			<h2 class="bgl-card-title"><a href="<?= UIR ?>BattleGame/game/<?= (int) $card['id'] ?>"><?= $h($card['title']) ?></a></h2>
<?php 		if ($card['summary'] !== '') : ?>
			<p class="bgl-card-summary"><?= $h($card['summary']) ?></p>
<?php 		endif; ?>
<?php 		if ($card['summary_line'] !== '') : ?>
			<p class="bgl-card-line"><?= $h($card['summary_line']) ?></p>
<?php 		endif; ?>
			<p class="bgl-card-meta">Updated <?= $h(date('j M Y', strtotime((string) $card['updated_at']))) ?></p>
		</li>
<?php 	endforeach; ?>
	</ul>
<?php 	if ($pages > 1) : ?>
	<nav class="bgl-pager" aria-label="Pages">
<?php 		if ($page > 1) : ?>
		<a class="bgl-btn" href="<?= UIR ?>BattleGame/index&amp;page=<?= $page - 1 ?>">Previous</a>
<?php 		endif; ?>
		<span class="bgl-pager-status">Page <?= $page ?> of <?= $pages ?></span>
<?php 		if ($page < $pages) : ?>
		<a class="bgl-btn" href="<?= UIR ?>BattleGame/index&amp;page=<?= $page + 1 ?>">Next</a>
<?php 		endif; ?>
	</nav>
<?php 	endif; ?>
<?php endif; ?>
<?php endif; ?>
</div>
