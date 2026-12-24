<?php
/**
 * Partial: org_chart.tpl — DYNAMIC block: the live reporting tree from the ORK
 * org structure (seat.parent_seat_id), every root drawn side by side.
 *
 * Receives: $blockFields { kicker?, heading?, subheading?, body_slugs[]?,
 * show_vacant?, show_contact? }, UIR, $fdIsPreview.
 *
 * Self-sources through Model_OrgStructure::public_chart (OrgPublic::Chart) via
 * _shared/org_source.tpl (options, version-stamped cache, failure veto).
 * OrgPublic already prunes vacant leaves unless show_vacant is on (a vacant seat
 * with shown descendants stays, so a reporting line is never broken) and
 * promotes a seat whose parent is filtered out to a root.
 *
 * Markup is a CSS tree over nested semantic lists: each root is its own <ul>
 * (labelled), each node an <li> holding the seat title and its holders' PRIMARY
 * names (persona-first per the consent rule; the real name only ever reaches the
 * contact card, as on the roster), collapsed to "+N more" past ORGC_HOLDERS_SHOWN.
 * Connector lines are pseudo-elements in blocks.css; below the mobile
 * breakpoint the same lists fall back to a plain indented outline, and a long
 * run of siblings folds behind a <details> (desktop keeps it expanded).
 *
 * Interactive, progressively: each shown holder's name is a <button> carrying
 * the roster's data-fd-* contract, so it opens the ONE shared #fdRosterModal
 * (_shared/roster_modal.tpl). A single-holder node stretches its button over
 * the whole box. Without JS the names still read; nothing is hover-only.
 *
 * Vacancy: a vacant ROOT is structural (Circle of Monarchs, Board of
 * Directors) and prints no "Vacant"; two or more vacant leaves under one parent
 * collapse into a single quiet "Open seats" node (one that publishes a role
 * address keeps its own node).
 *
 * ESCAPING / CONTACT (same contract as org_roster): `contact` arrives ALREADY
 * entity-encoded and passes only the strict "&#NN;" gate, emitted as-is; every
 * other value is raw and escaped here with htmlspecialchars(ENT_QUOTES). With
 * show_contact off NO contact is emitted anywhere — no mailto, no text, no
 * data-fd-contact (OrgPublic blanks it too). With it on, a seat's role mailbox
 * is a real mailto link on the node, never nested inside the button.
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
// Phone fold: a sibling run longer than this keeps its first $orgcFoldKeep
// visible and folds the rest behind a <details> (CSS shows them all on desktop).
$orgcFoldAt   = 6;
$orgcFoldKeep = 3;
$orgcContactOn = $fdOrgOpts['show_contact'];
// The one value emitted unescaped — see org_roster.tpl for the same gate.
$orgcMail = function ($v) use ($orgcContactOn) {
    $v = (string)$v;
    return ($orgcContactOn && preg_match('/^(?:&#\d{1,7};)+$/', $v)) ? $v : '';
};
$orgcEsc = function ($v) {
    return htmlspecialchars((string)$v, ENT_QUOTES);
};

/** A node with no publishable holder and no children: a vacant leaf. */
$orgcIsVacantLeaf = function (array $node) {
    foreach ((isset($node['holders']) && is_array($node['holders'])) ? $node['holders'] : array() as $h) {
        if (trim((string)($h['primary'] ?? '')) !== '') {
            return false;
        }
    }
    return empty($node['children']) || !is_array($node['children']);
};

/**
 * One node and (recursively) its children. A closure, not a named function,
 * so two org_chart blocks on one page cannot redeclare it.
 */
$orgcRender = function (array $node, string $parentBody, int $depth) use (&$orgcRender, $orgcShown, $orgcMail, $orgcEsc, $orgcIsVacantLeaf, $orgcFoldAt, $orgcFoldKeep) {
    $title = trim((string)($node['title'] ?? ''));
    if ($title === '' || $depth > 32) {
        return '';
    }
    $body     = trim((string)($node['body'] ?? ''));
    $seatMail = $orgcMail($node['contact'] ?? '');
    $people   = array();
    foreach ((isset($node['holders']) && is_array($node['holders'])) ? $node['holders'] : array() as $h) {
        $n = trim((string)($h['primary'] ?? ''));
        if ($n !== '') {
            $h['primary'] = $n;
            $people[] = $h;
        }
    }
    $total  = count($people);
    $vacant = $total === 0;
    $more   = 0;
    if ($total > $orgcShown + 1) {
        $more   = $total - $orgcShown;
        $people = array_slice($people, 0, $orgcShown);
    }

    // Children first: vacant leaves without a published address fold into one
    // quiet "Open seats" node at the end of the run.
    $kidsHtml = array();
    $openLeaves = array();
    $childList = (isset($node['children']) && is_array($node['children'])) ? $node['children'] : array();
    foreach ($childList as $child) {
        if (!is_array($child)) {
            continue;
        }
        if ($orgcIsVacantLeaf($child) && $orgcMail($child['contact'] ?? '') === '' && trim((string)($child['title'] ?? '')) !== '') {
            $openLeaves[] = $child;
            continue;
        }
        $k = $orgcRender($child, $body, $depth + 1);
        if ($k !== '') {
            $kidsHtml[] = $k;
        }
    }
    if (count($openLeaves) === 1) {
        $kidsHtml[] = $orgcRender($openLeaves[0], $body, $depth + 1);
    } elseif (count($openLeaves) > 1) {
        $titles = array();
        foreach ($openLeaves as $leaf) {
            $titles[] = $orgcEsc(trim((string)$leaf['title']));
        }
        $kidsHtml[] = '<li class="fd-orgc-item"><div class="fd-orgc-node is-vacant is-openlist">'
            . '<span class="fd-orgc-title">Open seats</span>'
            . '<span class="fd-orgc-holders fd-orgc-vacant">' . implode(', ', $titles) . '</span>'
            . '</div></li>';
    }
    $hasKids = !empty($kidsHtml);

    $classes = 'fd-orgc-node';
    if (!$vacant) {
        $classes .= ' is-filled' . (count($people) === 1 ? ' is-single' : '');
    } elseif ($hasKids) {
        $classes .= ' is-group';
    } else {
        $classes .= ' is-vacant';
    }
    $out = '<li class="fd-orgc-item"><div class="' . $classes . '">';
    // The body name labels a node only where it changes, and never when it
    // would just repeat the seat title ("Board of Directors" / "Board of Directors").
    if ($body !== '' && $body !== $parentBody && mb_strtolower($body) !== mb_strtolower($title)) {
        $out .= '<span class="fd-orgc-body">' . $orgcEsc($body) . '</span>';
    }
    $out .= '<span class="fd-orgc-title">' . $orgcEsc($title) . '</span>';
    if ($vacant) {
        // A vacant structural root (it heads other seats) is a group, not an
        // empty chair: it prints no "Vacant". Deeper vacant seats still say so.
        if (!($hasKids && $depth === 0)) {
            $out .= '<span class="fd-orgc-holders fd-orgc-vacant">Vacant</span>';
        }
    } else {
        $btns = array();
        foreach ($people as $h) {
            $primary = $h['primary'];
            $initials = '';
            foreach (array_slice(preg_split('/\s+/', $primary, -1, PREG_SPLIT_NO_EMPTY), 0, 2) as $np) {
                $initials .= mb_strtoupper(mb_substr($np, 0, 1));
            }
            $route = (string)($h['profile_url'] ?? '');
            $mail  = $orgcMail($h['contact'] ?? '');
            if ($mail === '') {
                $mail = $seatMail;
            }
            $btns[] = '<button type="button" class="fd-orgc-name fd-orgc-open fd-roster-card-modal" aria-haspopup="dialog"'
                . ' data-fd-name="' . $orgcEsc($primary) . '"'
                . ' data-fd-secondary="' . $orgcEsc(trim((string)($h['secondary'] ?? ''))) . '"'
                . ' data-fd-role="' . $orgcEsc($title) . '"'
                . ' data-fd-bio="' . $orgcEsc(trim((string)($h['bio'] ?? ''))) . '"'
                . ' data-fd-initials="' . $orgcEsc($initials !== '' ? $initials : '?') . '"'
                . ' data-fd-img="' . $orgcEsc(trim((string)($h['photo'] ?? ''))) . '"'
                . ($route !== '' ? ' data-fd-link="' . $orgcEsc(UIR . $route) . '"' : '')
                // Already entity-encoded by OrgPublic — never escaped again.
                . ($mail !== '' ? ' data-fd-contact="' . $mail . '"' : '')
                . '>' . $orgcEsc($primary) . '</button>';
        }
        $out .= '<span class="fd-orgc-holders">' . implode('<span class="fd-orgc-sep">, </span>', $btns)
            . ($more > 0 ? ' <span class="fd-orgc-more">+' . (int)$more . ' more</span>' : '')
            . '</span>';
    }
    if ($seatMail !== '') {
        // A sibling of the name button(s), so it is its own link and tab stop.
        $out .= '<a class="fd-orgc-contact" href="mailto:' . $seatMail . '"><i class="fas fa-envelope" aria-hidden="true"></i> <span>' . $seatMail . '</span></a>';
    }
    $out .= '</div>';

    if ($hasKids) {
        $n = count($kidsHtml);
        if ($n > $orgcFoldAt) {
            $folded = $n - $orgcFoldKeep;
            foreach ($kidsHtml as $i => $k) {
                if ($i >= $orgcFoldKeep) {
                    // Each item opens with exactly '<li class="fd-orgc-item"'.
                    $kidsHtml[$i] = '<li class="fd-orgc-item is-folded"' . substr($k, strlen('<li class="fd-orgc-item"'));
                }
            }
            $kidsHtml[] = '<li class="fd-orgc-foldctl"><details class="fd-orgc-fold"><summary>'
                . '<span class="fd-orgc-fold-show">Show ' . (int)$folded . ' more under ' . $orgcEsc($title) . '</span>'
                . '<span class="fd-orgc-fold-hide">Show fewer</span>'
                . '</summary></details></li>';
        }
        $out .= '<ul class="fd-orgc-children" role="list">' . implode('', $kidsHtml) . '</ul>';
    }
    return $out . '</li>';
};
?>
<div class="fd-pad fd-orgc">
    <?php
    $fdHeadKicker = $orgcKicker;
    $fdHeadTitle  = $orgcHeading;
    $fdHeadSub    = $orgcSub;
    $fdHeadClass  = 'fd-orgc-head';
    include __DIR__ . '/_shared/block_head.tpl';
    ?>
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
<?php include __DIR__ . '/_shared/roster_modal.tpl'; ?>
