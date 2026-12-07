<?php
/**
 * Partial: org_roster.tpl — DYNAMIC block: the live staff listing from the ORK
 * org structure, grouped by body.
 *
 * Receives: $blockFields { kicker?, heading?, subheading?, body_slugs[]?,
 * show_vacant?, show_contact? }, UIR, $fdIsPreview.
 *
 * Self-sources through Model_OrgStructure::public_roster (OrgPublic::Roster,
 * the anonymous-safe projection) via _shared/org_source.tpl, which owns the
 * options, the version-stamped cache and the failure veto.
 *
 * Reuses staff_roster's card + modal: the same _shared/roster_card.tpl, the
 * same data-fd-* contract, and the ONE shared #fdRosterModal
 * (_shared/roster_modal.tpl). One card per current holder (a seat may have
 * several); the seat title is the card's role line.
 *
 * Vacancy: a seat that heads other seats (has_children: Circle of Monarchs,
 * Board of Directors, Executive Committee) is a GROUP, not a person — vacant,
 * it gets no card, and no mention unless it has a role mailbox (then it joins
 * the open-seats line as a link). Other vacant seats (only with show_vacant)
 * collapse into ONE quiet "Open seats: A, B, …" line after their group's
 * cards; a seat's role address links its name there.
 *
 * With three or more groups, a row of jump links to each group heading leads
 * the block (the keyboard skip past long groups, and the phone's index).
 *
 * ESCAPING CONTRACT (see OrgPublic): `contact` arrives ALREADY entity-encoded
 * and is emitted as-is (re-escaping would print "&#64;" literally). Every other
 * value — names, title, bio, body name, photo, profile route — is raw and is
 * escaped here with htmlspecialchars(ENT_QUOTES).
 *
 * CONTACT is a template decision: with show_contact off, no contact value is
 * emitted ANYWHERE — no text, no mailto, no data-fd-contact attribute.
 *
 * Renders NOTHING publicly when there is nobody to show (never a heading over
 * an empty grid); preview gets the author hint.
 */
$fdOrgKind = 'roster';
include __DIR__ . '/_shared/org_source.tpl';

$orgrKicker  = isset($blockFields['kicker']) && is_scalar($blockFields['kicker']) ? trim((string)$blockFields['kicker']) : '';
$orgrHeading = isset($blockFields['heading']) && is_scalar($blockFields['heading']) ? trim((string)$blockFields['heading']) : '';
$orgrSub     = isset($blockFields['subheading']) && is_scalar($blockFields['subheading']) ? trim((string)$blockFields['subheading']) : '';
$orgrContact = $fdOrgOpts['show_contact'];
// The one value emitted unescaped. OrgPublic hands it over already encoded as
// "&#NN;" entities only; anything else (a future shape change, a corrupted
// cache entry) is dropped rather than trusted raw.
$orgrMail = function ($v) use ($orgrContact) {
    $v = (string)$v;
    return ($orgrContact && preg_match('/^(?:&#\d{1,7};)+$/', $v)) ? $v : '';
};

// Resolve every card BEFORE emitting anything, so an empty result prints nothing.
$orgrGroups = array();
foreach ($fdOrgData as $orgrGroup) {
    if (!is_array($orgrGroup) || empty($orgrGroup['seats']) || !is_array($orgrGroup['seats'])) {
        continue;
    }
    $cards = array();
    $open  = array();
    foreach ($orgrGroup['seats'] as $seat) {
        $title   = (string)($seat['title'] ?? '');
        $holders = (isset($seat['holders']) && is_array($seat['holders'])) ? $seat['holders'] : array();
        $shown   = 0;
        foreach ($holders as $h) {
            $primary = trim((string)($h['primary'] ?? ''));
            if ($primary === '') {
                continue;
            }
            $initials = '';
            foreach (array_slice(preg_split('/\s+/', $primary, -1, PREG_SPLIT_NO_EMPTY), 0, 2) as $np) {
                $initials .= mb_strtoupper(mb_substr($np, 0, 1));
            }
            $route = (string)($h['profile_url'] ?? '');
            $cards[] = array(
                'primary'   => $primary,
                'secondary' => trim((string)($h['secondary'] ?? '')),
                'role'      => $title,
                'bio'       => trim((string)($h['bio'] ?? '')),
                'photo'     => trim((string)($h['photo'] ?? '')),
                'initials'  => $initials !== '' ? $initials : '?',
                'link'      => $route !== '' ? UIR . $route : '',
                // Already entity-encoded by OrgPublic — never escaped again.
                'contact'   => $orgrMail($h['contact'] ?? ''),
            );
            $shown++;
        }
        // A vacant grouping seat is structure, not an empty chair: say nothing
        // -- unless it has a role mailbox, which is still a way to reach it.
        $openMail = $orgrMail($seat['contact'] ?? '');
        if ($shown === 0 && $fdOrgOpts['show_vacant'] && trim($title) !== ''
            && (empty($seat['has_children']) || $openMail !== '')) {
            $open[] = array('role' => trim($title), 'contact' => $openMail);
        }
    }
    if (!empty($cards) || !empty($open)) {
        $orgrGroups[] = array('name' => (string)($orgrGroup['body']['name'] ?? ''), 'cards' => $cards, 'open' => $open);
    }
}

if (empty($orgrGroups)) {
    if (!empty($fdIsPreview)) {
        fdEmptyBlockNotice('This org roster has nobody to show yet. Assign holders under ORK Admin &rsaquo; Org structure, or check the bodies this block lists.');
    }
    return;
}

// Unique per block on the page, for the jump links' targets.
$GLOBALS['__fd_orgr_seq'] = (int)($GLOBALS['__fd_orgr_seq'] ?? 0) + 1;
$orgrIdBase = 'fd-orgr-' . (int)$GLOBALS['__fd_orgr_seq'] . '-';
$orgrNamed = array();
foreach ($orgrGroups as $i => $g) {
    if ($g['name'] !== '') {
        $orgrNamed[$i] = $g['name'];
    }
}
?>
<div class="fd-pad fd-roster fd-orgr">
    <?php
    $fdHeadKicker = $orgrKicker;
    $fdHeadTitle  = $orgrHeading;
    $fdHeadSub    = $orgrSub;
    $fdHeadClass  = 'fd-orgr-head';
    include __DIR__ . '/_shared/block_head.tpl';
    ?>

    <?php if (count($orgrNamed) >= 3): ?>
        <nav class="fd-orgr-jump" aria-label="Jump to a group">
            <?php foreach ($orgrNamed as $i => $name): ?>
                <a href="#<?= $orgrIdBase . (int)$i ?>"><?= htmlspecialchars($name, ENT_QUOTES) ?></a>
            <?php endforeach; ?>
        </nav>
    <?php endif; ?>

    <?php foreach ($orgrGroups as $orgrI => $orgrGroup): ?>
        <section class="fd-orgr-body"<?= $orgrGroup['name'] !== '' ? ' aria-labelledby="' . $orgrIdBase . (int)$orgrI . '"' : '' ?>>
            <?php if ($orgrGroup['name'] !== ''): ?>
                <h3 class="fd-orgr-body-title" id="<?= $orgrIdBase . (int)$orgrI ?>"><?= htmlspecialchars($orgrGroup['name'], ENT_QUOTES) ?></h3>
            <?php endif; ?>
            <?php if (!empty($orgrGroup['cards'])): ?>
                <div class="fd-roster-grid">
                    <?php foreach ($orgrGroup['cards'] as $fdCard): ?>
                        <?php include __DIR__ . '/_shared/roster_card.tpl'; ?>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
            <?php if (!empty($orgrGroup['open'])): ?>
                <?php
                $orgrOpen = array();
                foreach ($orgrGroup['open'] as $o) {
                    $orgrOpen[] = $o['contact'] !== ''
                        ? '<a href="mailto:' . $o['contact'] . '">' . htmlspecialchars($o['role'], ENT_QUOTES)
                            . ' <i class="fas fa-envelope" aria-hidden="true"></i></a>'
                        : htmlspecialchars($o['role'], ENT_QUOTES);
                }
                ?>
                <p class="fd-orgr-open"><span class="fd-orgr-open-label">Open seats:</span> <?= implode(', ', $orgrOpen) ?></p>
            <?php endif; ?>
        </section>
    <?php endforeach; ?>
</div>
<?php include __DIR__ . '/_shared/roster_modal.tpl'; ?>
