<?php
/**
 * Partial: org_chart.tpl — DYNAMIC block: the live reporting tree from the ORK
 * org structure (seat.parent_seat_id), every root drawn side by side.
 *
 * Receives: $blockFields { kicker?, heading?, subheading?, body_slugs[]?,
 * show_vacant? }, UIR, $fdIsPreview.
 *
 * Self-sources through Model_OrgStructure::public_chart (OrgPublic::Chart) via
 * _shared/org_source.tpl (options, version-stamped cache, failure veto).
 * OrgPublic already prunes vacant leaves unless show_vacant is on (a vacant seat
 * with shown descendants stays, so a reporting line is never broken) and
 * promotes a seat whose parent is filtered out to a root.
 *
 * Markup is a CSS tree over nested semantic lists — no JS, nothing hover-only:
 * each root is its own <ul> (labelled), each node an <li> holding the seat title
 * and its holders' PRIMARY names (persona-first per the consent rule; the real
 * name is never shown here), collapsed to "+N more" past ORGC_HOLDERS_SHOWN.
 * Connector lines are pseudo-elements in blocks.css; below the mobile
 * breakpoint the same lists fall back to a plain indented outline.
 *
 * Every value is raw text from OrgPublic and is escaped here. No contact data
 * is ever rendered by this block.
 *
 * Renders NOTHING publicly when the forest is empty; preview gets a hint.
 */
$fdOrgKind = 'chart';
include __DIR__ . '/_shared/org_source.tpl';

$orgcKicker  = isset($blockFields['kicker']) && is_scalar($blockFields['kicker']) ? trim((string)$blockFields['kicker']) : '';
$orgcHeading = isset($blockFields['heading']) && is_scalar($blockFields['heading']) ? trim((string)$blockFields['heading']) : '';
$orgcSub     = isset($blockFields['subheading']) && is_scalar($blockFields['subheading']) ? trim((string)$blockFields['subheading']) : '';

$orgcRoots = array();
foreach ($fdOrgData as $orgcNode) {
    if (is_array($orgcNode) && trim((string)($orgcNode['title'] ?? '')) !== '') {
        $orgcRoots[] = $orgcNode;
    }
}
if (empty($orgcRoots)) {
    if (!empty($fdIsPreview)) {
        fdEmptyBlockNotice('This org chart has no seats to show yet. Build the structure under ORK Admin &rsaquo; Org structure, or check the bodies this block lists.');
    }
    return;
}

// Names shown per node before the rest collapse into "+N more". One extra name
// is shown rather than a "+1 more" that hides nothing worth hiding.
$orgcShown = 3;

/**
 * One node and (recursively) its children. A closure, not a named function,
 * so two org_chart blocks on one page cannot redeclare it.
 */
$orgcRender = function (array $node, string $parentBody, int $depth) use (&$orgcRender, $orgcShown) {
    $title = trim((string)($node['title'] ?? ''));
    if ($title === '' || $depth > 32) {
        return '';
    }
    $body  = trim((string)($node['body'] ?? ''));
    $names = array();
    foreach ((isset($node['holders']) && is_array($node['holders'])) ? $node['holders'] : array() as $h) {
        $n = trim((string)($h['primary'] ?? ''));
        if ($n !== '') {
            $names[] = $n;
        }
    }
    $vacant = empty($names);
    $more   = 0;
    if (count($names) > $orgcShown + 1) {
        $more  = count($names) - $orgcShown;
        $names = array_slice($names, 0, $orgcShown);
    }

    $out = '<li class="fd-orgc-item">'
        . '<div class="fd-orgc-node' . ($vacant ? ' is-vacant' : '') . '">';
    if ($body !== '' && $body !== $parentBody) {
        $out .= '<span class="fd-orgc-body">' . htmlspecialchars($body, ENT_QUOTES) . '</span>';
    }
    $out .= '<span class="fd-orgc-title">' . htmlspecialchars($title, ENT_QUOTES) . '</span>';
    if ($vacant) {
        $out .= '<span class="fd-orgc-holders fd-orgc-vacant">Vacant</span>';
    } else {
        $esc = array();
        foreach ($names as $n) {
            $esc[] = '<span class="fd-orgc-name">' . htmlspecialchars($n, ENT_QUOTES) . '</span>';
        }
        $out .= '<span class="fd-orgc-holders">' . implode('<span class="fd-orgc-sep">, </span>', $esc)
            . ($more > 0 ? ' <span class="fd-orgc-more">+' . (int)$more . ' more</span>' : '')
            . '</span>';
    }
    $out .= '</div>';

    $kids = '';
    foreach ((isset($node['children']) && is_array($node['children'])) ? $node['children'] : array() as $child) {
        if (is_array($child)) {
            $kids .= $orgcRender($child, $body, $depth + 1);
        }
    }
    if ($kids !== '') {
        $out .= '<ul class="fd-orgc-children" role="list">' . $kids . '</ul>';
    }
    return $out . '</li>';
};
?>
<div class="fd-pad fd-orgc">
    <?php if ($orgcKicker !== '' || $orgcHeading !== '' || $orgcSub !== ''): ?>
        <div class="fd-orgc-head">
            <?php if ($orgcKicker !== ''): ?>
                <div class="fd-kicker fd-kicker-d"><?= htmlspecialchars($orgcKicker, ENT_QUOTES) ?></div>
            <?php endif; ?>
            <?php if ($orgcHeading !== ''): ?>
                <h2 class="fd-sec-title"><?= htmlspecialchars($orgcHeading, ENT_QUOTES) ?></h2>
            <?php endif; ?>
            <?php if ($orgcSub !== ''): ?>
                <p class="fd-roster-sub"><?= htmlspecialchars($orgcSub, ENT_QUOTES) ?></p>
            <?php endif; ?>
        </div>
    <?php endif; ?>
    <div class="fd-orgc-forest">
        <?php foreach ($orgcRoots as $orgcRoot): ?>
            <div class="fd-orgc-tree">
                <ul class="fd-orgc-root" role="list" aria-label="<?= htmlspecialchars('Reporting structure: ' . trim((string)$orgcRoot['title']), ENT_QUOTES) ?>">
                    <?= $orgcRender($orgcRoot, '', 0) ?>
                </ul>
            </div>
        <?php endforeach; ?>
    </div>
</div>
