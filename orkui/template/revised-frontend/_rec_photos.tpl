<?php
/* Read-only recommendation photo thumbnails for the server-rendered Kingdom and
   Park Recommendations tabs. Same markup as ornAwardPhotos.thumbs()
   (script/award-photos.js); the lightbox picks it up.
   Expects: $rec (a PlayerAwardRecommendations row; Photos may be absent on a
   stale cached row). */
$_rpList = is_array($rec['Photos'] ?? null) ? array_values($rec['Photos']) : [];
if ($_rpList) { ?>
<div class="pn-rec-photos"><div class="pn-ai-photos">
<?php foreach ($_rpList as $_rpI => $_rp) {
	$_rpCap  = (string) ($_rp['Caption'] ?? '');
	$_rpName = 'Photo ' . ($_rpI + 1) . ' of ' . count($_rpList);
	$_rpUrl  = htmlspecialchars((string) $_rp['Url'], ENT_QUOTES);
?><figure class="pn-ai-photo"><a class="pn-ai-photo-thumb" href="<?= $_rpUrl ?>" data-full="<?= $_rpUrl ?>" data-caption="<?= htmlspecialchars($_rpCap, ENT_QUOTES) ?>" data-group="trec-<?= (int) $rec['RecommendationsId'] ?>"<?php if ($_rpCap === '') { ?> aria-label="<?= $_rpName ?>"<?php } ?> target="_blank" rel="noopener"><img src="<?= htmlspecialchars((string) (($_rp['SmallUrl'] ?? '') ?: $_rp['Url']), ENT_QUOTES) ?>" alt="<?= htmlspecialchars($_rpCap !== '' ? $_rpCap : $_rpName, ENT_QUOTES) ?>" loading="lazy"></a><?php if ($_rpCap !== '') { ?><figcaption class="pn-ai-photo-cap"><?= htmlspecialchars($_rpCap) ?></figcaption><?php } ?></figure>
<?php } ?>
</div></div>
<?php }
