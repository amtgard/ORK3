<?php
/**
 * Shared partial: _shared/block_head.tpl — the heading unit the people blocks
 * share (staff_roster, org_roster, org_chart), so adjacent blocks start the
 * same way.
 *
 * Caller sets, before including:
 *   $fdHeadKicker, $fdHeadTitle, $fdHeadSub   raw strings ('' = omitted)
 *   $fdHeadClass                              extra class on the wrapper
 *   $fdHeadSubHtml (optional)                 pre-built, ALREADY-ESCAPED sub
 *                                             line; wins over $fdHeadSub
 *
 * The author's kicker is a content field, so it stays — but it is grouped with
 * the heading it labels in one <hgroup> (a single unit, tight to the title),
 * not floated above it as a free-standing eyebrow. Everything else is escaped
 * here. Emits nothing when all three are empty.
 *
 * Lives under _shared/ so render_blocks.tpl can never reach it as a block type.
 */
$fdHeadKicker = trim((string)($fdHeadKicker ?? ''));
$fdHeadTitle  = trim((string)($fdHeadTitle ?? ''));
$fdHeadSub    = trim((string)($fdHeadSub ?? ''));
$fdHeadSubHtml = isset($fdHeadSubHtml) ? (string)$fdHeadSubHtml : '';
if ($fdHeadSubHtml === '' && $fdHeadSub !== '') {
    $fdHeadSubHtml = htmlspecialchars($fdHeadSub, ENT_QUOTES);
}
if ($fdHeadKicker !== '' || $fdHeadTitle !== '' || $fdHeadSubHtml !== ''):
?>
<hgroup class="fd-roster-head <?= htmlspecialchars((string)($fdHeadClass ?? ''), ENT_QUOTES) ?>">
    <?php if ($fdHeadKicker !== ''): ?>
        <p class="fd-kicker fd-kicker-d"><?= htmlspecialchars($fdHeadKicker, ENT_QUOTES) ?></p>
    <?php endif; ?>
    <?php if ($fdHeadTitle !== ''): ?>
        <h2 class="fd-sec-title"><?= htmlspecialchars($fdHeadTitle, ENT_QUOTES) ?></h2>
    <?php endif; ?>
    <?php if ($fdHeadSubHtml !== ''): ?>
        <p class="fd-roster-sub"><?= $fdHeadSubHtml ?></p>
    <?php endif; ?>
</hgroup>
<?php
endif;
unset($fdHeadKicker, $fdHeadTitle, $fdHeadSub, $fdHeadSubHtml, $fdHeadClass);
