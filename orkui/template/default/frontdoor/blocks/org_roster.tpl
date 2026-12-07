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
 * Reuses staff_roster's card + modal: the same fd-roster-* classes, the same
 * data-fd-* contract, and the ONE shared #fdRosterModal (_shared/roster_modal.tpl).
 * One card per current holder (a seat may have several); the seat title is the
 * card's role line. A vacant seat (only with show_vacant) is a muted, inert card.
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
    foreach ($orgrGroup['seats'] as $seat) {
        $title   = (string)($seat['title'] ?? '');
        $holders = (isset($seat['holders']) && is_array($seat['holders'])) ? $seat['holders'] : array();
        if (empty($holders)) {
            if ($fdOrgOpts['show_vacant']) {
                $cards[] = array(
                    'vacant'  => true,
                    'role'    => $title,
                    'contact' => $orgrMail($seat['contact'] ?? ''),
                );
            }
            continue;
        }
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
                'vacant'    => false,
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
        }
    }
    if (!empty($cards)) {
        $orgrGroups[] = array('name' => (string)($orgrGroup['body']['name'] ?? ''), 'cards' => $cards);
    }
}

if (empty($orgrGroups)) {
    if (!empty($fdIsPreview)) {
        fdEmptyBlockNotice('This org roster has nobody to show yet. Assign holders under ORK Admin &rsaquo; Org structure, or check the bodies this block lists.');
    }
    return;
}
?>
<div class="fd-pad fd-roster fd-orgr">
    <?php if ($orgrKicker !== '' || $orgrHeading !== '' || $orgrSub !== ''): ?>
        <div class="fd-orgr-head">
            <?php if ($orgrKicker !== ''): ?>
                <div class="fd-kicker fd-kicker-d"><?= htmlspecialchars($orgrKicker, ENT_QUOTES) ?></div>
            <?php endif; ?>
            <?php if ($orgrHeading !== ''): ?>
                <h2 class="fd-sec-title"><?= htmlspecialchars($orgrHeading, ENT_QUOTES) ?></h2>
            <?php endif; ?>
            <?php if ($orgrSub !== ''): ?>
                <p class="fd-roster-sub"><?= htmlspecialchars($orgrSub, ENT_QUOTES) ?></p>
            <?php endif; ?>
        </div>
    <?php endif; ?>

    <?php foreach ($orgrGroups as $orgrGroup): ?>
        <section class="fd-orgr-body">
            <?php if ($orgrGroup['name'] !== ''): ?>
                <h3 class="fd-orgr-body-title"><?= htmlspecialchars($orgrGroup['name'], ENT_QUOTES) ?></h3>
            <?php endif; ?>
            <div class="fd-roster-grid">
                <?php foreach ($orgrGroup['cards'] as $card): ?>
                    <?php if ($card['vacant']): ?>
                        <div class="fd-roster-card fd-orgr-vacant">
                            <div class="fd-roster-photo fd-roster-photo-empty fd-orgr-vacant-photo" aria-hidden="true"><i class="fas fa-user"></i></div>
                            <div class="fd-roster-name fd-serif">Vacant</div>
                            <?php if ($card['role'] !== ''): ?>
                                <div class="fd-roster-role"><?= htmlspecialchars($card['role'], ENT_QUOTES) ?></div>
                            <?php endif; ?>
                            <?php if ($card['contact'] !== ''): ?>
                                <a class="fd-orgr-contact" href="mailto:<?= $card['contact'] ?>"><i class="fas fa-envelope" aria-hidden="true"></i> <?= $card['contact'] ?></a>
                            <?php endif; ?>
                        </div>
                        <?php continue; ?>
                    <?php endif; ?>
                    <div class="fd-roster-card fd-roster-card-modal" role="button" tabindex="0" aria-haspopup="dialog"
                         aria-label="<?= htmlspecialchars('View ' . $card['primary'], ENT_QUOTES) ?>"
                         data-fd-name="<?= htmlspecialchars($card['primary'], ENT_QUOTES) ?>"
                         data-fd-secondary="<?= htmlspecialchars($card['secondary'], ENT_QUOTES) ?>"
                         data-fd-role="<?= htmlspecialchars($card['role'], ENT_QUOTES) ?>"
                         data-fd-bio="<?= htmlspecialchars($card['bio'], ENT_QUOTES) ?>"
                         data-fd-initials="<?= htmlspecialchars($card['initials'], ENT_QUOTES) ?>"
                         data-fd-img="<?= htmlspecialchars($card['photo'], ENT_QUOTES) ?>"
                         <?php if ($card['link'] !== ''): ?>data-fd-link="<?= htmlspecialchars($card['link'], ENT_QUOTES) ?>"<?php endif; ?>
                         <?php if ($card['contact'] !== ''): ?>data-fd-contact="<?= $card['contact'] ?>"<?php endif; ?>>
                        <?php if ($card['photo'] !== ''): ?>
                            <img class="fd-roster-photo" src="<?= htmlspecialchars($card['photo'], ENT_QUOTES) ?>" alt="<?= htmlspecialchars($card['primary'], ENT_QUOTES) ?>" loading="lazy">
                        <?php else: ?>
                            <div class="fd-roster-photo fd-roster-photo-empty" aria-hidden="true"><?= htmlspecialchars($card['initials'], ENT_QUOTES) ?></div>
                        <?php endif; ?>
                        <div class="fd-roster-name fd-serif"><?= htmlspecialchars($card['primary'], ENT_QUOTES) ?></div>
                        <?php if ($card['secondary'] !== ''): ?>
                            <div class="fd-roster-secondary"><?= htmlspecialchars($card['secondary'], ENT_QUOTES) ?></div>
                        <?php endif; ?>
                        <?php if ($card['role'] !== ''): ?>
                            <div class="fd-roster-role"><?= htmlspecialchars($card['role'], ENT_QUOTES) ?></div>
                        <?php endif; ?>
                        <?php if ($card['bio'] !== ''): ?>
                            <div class="fd-roster-bio"><?= nl2br(htmlspecialchars($card['bio'], ENT_QUOTES)) ?></div>
                        <?php endif; ?>
                        <?php if ($card['contact'] !== ''): ?>
                            <div class="fd-orgr-contact"><i class="fas fa-envelope" aria-hidden="true"></i> <?= $card['contact'] ?></div>
                        <?php endif; ?>
                        <div class="fd-roster-more">View details &rarr;</div>
                    </div>
                <?php endforeach; ?>
            </div>
        </section>
    <?php endforeach; ?>
</div>
<?php include __DIR__ . '/_shared/roster_modal.tpl'; ?>
