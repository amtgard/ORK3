<?php
/**
 * _todo_links.tpl — "What do you want to do?": the everyday jobs, each going
 * straight to the screen that does it, and only those this person may do.
 * Expects $caps, $scopeQ and $h.
 */
$cmsJobs = array(
    array('create',  'Cms/quickpost', 'fa-bullhorn',   'Post an update',         'A few lines and a photo'),
    array('publish', 'Cms/quickpost#notice', 'fa-exclamation-circle', 'Put up a notice', 'One line across every page'),
    array('create',  'Cms/edit/new',  'fa-file-alt',   'Add a page',             'Start from a ready-made layout'),
    array('edit',    'Cms/index',     'fa-pen',        'Change a page',          'Words, photos, buttons'),
    array('media',   'Cms/media',     'fa-images',     'Add photos or a PDF',    'Then use them on any page'),
    array('nav',     'Cms/nav',       'fa-bars',       'Change the menu',        'Add, rename or reorder items'),
    array('roles',   'Cms/people',    'fa-user-plus',  'Let someone help',       'Give a person access'),
);
?>
<div class="cms-quick-row">
    <?php foreach ($cmsJobs as $job):
        if (empty($caps[$job[0]])) {
            continue;
        }
        list($jobRoute, $jobAnchor) = array_pad(explode('#', $job[1]), 2, '');
    ?>
        <a class="cms-quick-card"<?= $job[1] === 'Cms/edit/new' ? ' id="cmsDashNewPage"' : '' ?> href="<?= UIR . $jobRoute . $h($scopeQ) . ($jobAnchor !== '' ? '#' . $jobAnchor : '') ?>">
            <span class="cms-quick-ico"><i class="fas <?= $job[2] ?>" aria-hidden="true"></i></span>
            <span class="cms-quick-text"><strong><?= $job[3] ?></strong><span><?= $job[4] ?></span></span>
        </a>
    <?php endforeach; ?>
</div>
