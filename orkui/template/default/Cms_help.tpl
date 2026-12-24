<?php
/**
 * Cms_help.tpl — six short guides. PLAIN PHP, never Smarty.
 * Name the buttons exactly as they appear; change them here when they change there.
 */
$cmsActive  = 'help';
$cmsTitle   = 'Help';
$cmsSub     = 'How to do the everyday things';
$cmsActions = '';
include __DIR__ . '/cms/_shell_top.tpl';
$guides = array(
    'Post news or a notice' => array(
        'On the Dashboard, choose <strong>Post an update</strong>.',
        'Write a few lines. Add a photo and say what it shows.',
        'Choose <strong>Post now</strong>, or pick a day and time first to have it appear by itself.',
        'For something urgent, such as a cancelled park day, use <strong>Put up a notice</strong> below it. That is one line across the top of every page, and it takes itself down.',
    ),
    'Change a page' => array(
        'Open <strong>Pages</strong> and choose the page.',
        'Click the part you want to change. To add something, use <strong>Add block</strong>.',
        'Choose <strong>Save</strong> as often as you like. A page that is already live does not change for visitors yet.',
        'Use <strong>Preview</strong> to see it, then publish your changes.',
        'Changed your mind? <strong>Earlier versions</strong>, in the menu beside Publish, puts an old one back.',
    ),
    'Add a page and put it in the menu' => array(
        'On the Dashboard, choose <strong>Add a page</strong> and pick a layout.',
        'Give it a title and fill it in.',
        'In the page’s settings, tick <strong>Show in the menu</strong>.',
        'Publish it. To move it within the menu, open <strong>Menu</strong>, use the arrows, then <strong>Save menu</strong>.',
    ),
    'Add photos and files' => array(
        'Open <strong>Photos and files</strong> and drop them in, up to 5 MB each.',
        'Say what each photo shows, so people who cannot see it know too.',
        'To put many on a page at once, add a <strong>Photo gallery</strong> block and choose <strong>Add photos</strong>.',
        'For a PDF, add a <strong>Files to download</strong> block and choose <strong>Upload or choose a PDF</strong>.',
        'Only use photos you may publish, and ask first when children can be recognised.',
    ),
    'Officers, park days and events' => array(
        'These come from the ORK by themselves. There is nothing to type here after an election or when a park moves its day.',
        'If one is wrong, correct it in the ORK: on the kingdom’s or park’s own page there. The site follows within a few minutes.',
        'Messages from a <strong>Contact form</strong> block go to whoever is Monarch, Prime Minister or Regent at that moment.',
    ),
    'Let someone help, and hand over' => array(
        'Open <strong>People</strong> and add the person. Choose the least they need: a Contributor can write drafts, a Publisher can put them live.',
        'Give an end date if they are helping for one term or one event.',
        'New officers have access while they hold the office. When you take office, look through the list and remove whoever should no longer be there.',
    ),
);
?>
<div class="cms-help-list">
    <?php foreach ($guides as $title => $steps): ?>
        <details>
            <summary><?= htmlspecialchars($title, ENT_QUOTES) ?></summary>
            <ol><?php foreach ($steps as $step): ?><li><?= $step ?></li><?php endforeach; ?></ol>
        </details>
    <?php endforeach; ?>
</div>
<?php include __DIR__ . '/cms/_shell_bottom.tpl'; ?>
