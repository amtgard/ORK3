<?php
/* Read-only recommendation photo thumbnails for the server-rendered Kingdom and
   Park Recommendations tabs, and the profile's Artisan Portfolio card. Same markup
   as ornAwardPhotos.thumbs() (script/award-photos.js); the lightbox picks it up.
   Expects: $rec (a PlayerAwardRecommendations row; Photos may be absent on a
   stale cached row). The card passes $rpPhotos and $rpGroup instead. */
$_rpList  = $rpPhotos ?? ($rec['Photos'] ?? null);
$_rpList  = is_array($_rpList) ? array_values($_rpList) : [];
$_rpGroup = $rpGroup ?? 'trec-' . (int) ($rec['RecommendationsId'] ?? 0);
if ($_rpList) { ?>
<div class="pn-rec-photos"><div class="pn-ai-photos">
<?php foreach ($_rpList as $_rpI => $_rp) {
	$_rpCap  = (string) ($_rp['Caption'] ?? '');
	$_rpName = 'Photo ' . ($_rpI + 1) . ' of ' . count($_rpList);
	$_rpUrl  = htmlspecialchars((string) $_rp['Url'], ENT_QUOTES);
	$_rpBy   = is_array($_rp['Artisans'] ?? null) ? array_values($_rp['Artisans']) : [];
	$_rpLinks = [];
	foreach ($_rpBy as $_rpA) {
		$_rpNote   = (string) ($_rpA['Note'] ?? '');   // absent on a stale cached row
		$_rpLinks[] = '<a href="' . UIR . 'Player/portfolio/' . (int) $_rpA['MundaneId'] . '">' . htmlspecialchars((string) $_rpA['Persona'], ENT_QUOTES) . '</a>'
			. ($_rpNote !== '' ? ' (' . htmlspecialchars($_rpNote, ENT_QUOTES) . ')' : '');
	}
?><figure class="pn-ai-photo"><a class="pn-ai-photo-thumb" href="<?= $_rpUrl ?>" data-full="<?= $_rpUrl ?>" data-caption="<?= htmlspecialchars($_rpCap, ENT_QUOTES) ?>" data-group="<?= htmlspecialchars($_rpGroup, ENT_QUOTES) ?>"<?php if ($_rpBy) { ?> data-artisans="<?= htmlspecialchars((string) json_encode($_rpBy), ENT_QUOTES) ?>"<?php } ?><?php if ($_rpCap === '') { ?> aria-label="<?= $_rpName ?>"<?php } ?> target="_blank" rel="noopener"><img src="<?= htmlspecialchars((string) (($_rp['SmallUrl'] ?? '') ?: $_rp['Url']), ENT_QUOTES) ?>" alt="<?= htmlspecialchars($_rpCap !== '' ? $_rpCap : $_rpName, ENT_QUOTES) ?>" loading="lazy"></a><?php if ($_rpCap !== '') { ?><figcaption class="pn-ai-photo-cap"><?= htmlspecialchars($_rpCap) ?></figcaption><?php } ?><?php if ($_rpLinks) { ?><div class="pn-ai-photo-by">Made by <?= implode(', ', $_rpLinks) ?></div><?php } ?></figure>
<?php } ?>
</div></div>
<?php }
unset($rpPhotos, $rpGroup);
