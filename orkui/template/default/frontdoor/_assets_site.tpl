<?php
/*
 * _assets_site.tpl — page chrome (header, breadcrumbs, title, footer) for every
 * public page: the Amtgard site and the kingdom and park sites. Include it after
 * _assets_public.tpl; orgsite.css wins ties against the sheets before it.
 *
 * Expects $fdDir (filesystem) and $fdAssetBase (URL) already in scope.
 */
?>
<link rel="stylesheet" href="<?= $fdAssetBase ?>css/orgsite.css?v=<?= @filemtime($fdDir . 'css/orgsite.css') ?>">
