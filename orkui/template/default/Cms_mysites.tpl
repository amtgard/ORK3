<?php
/**
 * Cms_mysites.tpl — every website this person can edit.
 * PLAIN PHP (extract()+include), NEVER Smarty.
 *
 * Receives (from Controller_Cms::mysites): $Sites list of ['type','id','name','scope']
 */
$h = function ($v) {
    return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
};
$kinds = array('global' => 'Amtgard', 'kingdom' => 'Kingdom', 'park' => 'Park');
?>
<link rel="stylesheet" href="<?= HTTP_TEMPLATE ?>default/cms/css/cms-admin.css?v=<?= filemtime(__DIR__ . '/cms/css/cms-admin.css') ?>">
<div class="cms-mysites">
    <h1>My websites</h1>
    <ul class="cms-recent-list">
        <?php foreach ($Sites as $s): ?>
        <li class="cms-recent-item">
            <div class="cms-recent-main">
                <div class="cms-recent-title"><?= $h($s['name']) ?></div>
                <div class="cms-recent-meta"><?= $h($kinds[$s['type']]) ?></div>
            </div>
            <a class="cms-btn" href="<?= UIR ?>Cms/dashboard<?= $s['scope'] === '' ? '' : '&amp;scope=' . $h($s['scope']) ?>">Open</a>
        </li>
        <?php endforeach; ?>
    </ul>
</div>
