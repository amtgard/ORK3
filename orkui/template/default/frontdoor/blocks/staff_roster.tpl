<?php
/**
 * Partial: staff_roster.tpl
 * Receives: $blockFields (kicker, heading, subheading, presentation, people[]), UIR
 * people[] each: image['src','alt'], persona_name, mundane_name, role, bio, mundane_id, href, show_mundane, email?
 *
 * Cards and the dialog are the shared ones (_shared/roster_card.tpl,
 * _shared/roster_modal.tpl), so this block and org_roster behave identically.
 *
 * Contact: an author-entered `email` (a role mailbox, published on purpose) and
 * any address written into the subheading become mailto links. Only a value
 * that passes the strict address pattern is linked, and it is emitted
 * entity-encoded (OrgDisclosure::EncodeEmail, the org blocks' form) so no
 * literal "@" reaches the HTML; everything else is escaped.
 *
 * PII/consent: a person's real (mundane) name is PUBLISHED ONLY when they
 * have explicitly opted in via show_mundane. Without that consent the card shows
 * the Amtgard persona alone — even when the block's presentation is "Real name
 * leads" — so a roster can never expose a member's legal name without opt-in.
 */
$kicker       = $blockFields['kicker']       ?? '';
$heading      = $blockFields['heading']      ?? '';
$subheading   = $blockFields['subheading']   ?? '';
$presentation = (($blockFields['presentation'] ?? 'amtgard') === 'mundane') ? 'mundane' : 'amtgard';
$people       = $blockFields['people']       ?? [];

// Strict address pattern: only these characters are ever linked, and none of
// them is touched by htmlspecialchars, so matching on escaped text is safe.
$staffMailRe = '/[A-Za-z0-9._%+-]+@[A-Za-z0-9-]+(?:\.[A-Za-z0-9-]+)*\.[A-Za-z]{2,24}/';
$staffEncode = function ($addr) {
    return class_exists('OrgDisclosure') ? OrgDisclosure::EncodeEmail($addr) : htmlspecialchars($addr, ENT_QUOTES);
};

// Resolve the renderable roster BEFORE emitting anything. The consent gate below
// can drop a row entirely (a person with no persona name and no opt-in has no
// publishable name), so the heading must not be printed until we know at least
// one card survives — a published "Board of Directors" header over an empty grid
// reads as a kingdom with no leadership. Same bail as rich_text.tpl /
// kingdom_parks.tpl: nothing at all publicly, a hint for the author in preview.
$rosterCards = [];
foreach ((is_array($people) ? $people : []) as $person) {
    if (!is_array($person)) { continue; }
    $img     = (isset($person['image']) && is_array($person['image'])) ? $person['image'] : [];
    $persona = trim((string)($person['persona_name'] ?? ''));
    $mundane = trim((string)($person['mundane_name'] ?? ''));
    $role    = trim((string)($person['role'] ?? ''));
    $bio     = trim((string)($person['bio'] ?? ''));
    $mid     = (int)($person['mundane_id'] ?? 0);
    $href    = trim((string)($person['href'] ?? ''));
    $email   = trim((string)($person['email'] ?? ''));
    $contact = (preg_match('/^' . trim($staffMailRe, '/') . '$/', $email) && filter_var($email, FILTER_VALIDATE_EMAIL))
        ? $staffEncode($email) : '';

    // Consent gate: the real name is publishable ONLY when opted in.
    // Legacy rows (authored before the opt-in existed) carry no
    // show_mundane key and therefore default to withheld.
    $showMundane = !empty($person['show_mundane']);
    $mundanePub  = $showMundane ? $mundane : '';

    if ($presentation === 'mundane' && $mundanePub !== '') {
        // Real name leads only when it's actually publishable.
        $primary   = $mundanePub;
        $secondary = $persona;
    } else {
        // Persona leads — and is the forced fallback whenever the real
        // name is withheld (no consent) so it never leaks as secondary.
        $primary   = ($persona !== '') ? $persona : $mundanePub;
        $secondary = ($persona !== '' && $mundanePub !== '') ? $mundanePub : '';
    }
    if ($primary === '') { continue; }

    $link = '';
    if ($mid > 0) {
        $link = UIR . 'Player/profile/' . $mid;
    } elseif ($href !== '' && CmsSanitizer::IsSafeUrl($href)) {
        $link = $href;
    }

    // Initials for the monogram fallback (and the modal avatar).
    $nameParts = preg_split('/\s+/', $primary, -1, PREG_SPLIT_NO_EMPTY);
    $initials  = '';
    foreach (array_slice($nameParts, 0, 2) as $np) {
        $initials .= mb_strtoupper(mb_substr($np, 0, 1));
    }
    if ($initials === '') { $initials = '?'; }

    $rosterCards[] = [
        'primary'   => $primary,
        'secondary' => $secondary,
        'role'      => $role,
        'bio'       => $bio,
        'initials'  => $initials,
        'photo'     => !empty($img['src']) ? (string) $img['src'] : '',
        'photoAlt'  => (string) ($img['alt'] ?? ''),
        'link'      => $link,
        'contact'   => $contact,
    ];
}

if (empty($rosterCards)) {
    if ($fdIsPreview) {
        fdEmptyBlockNotice('This staff roster has nobody to show yet.');
    }
    return;
}
// Subheading: escaped, then any strict address in it becomes a mailto link.
$staffSubHtml = preg_replace_callback($staffMailRe, function ($m) use ($staffEncode) {
    $enc = $staffEncode($m[0]);
    return '<a class="fd-roster-sub-mail" href="mailto:' . $enc . '">' . $enc . '</a>';
}, htmlspecialchars(trim((string)$subheading), ENT_QUOTES));
?>
<div class="fd-pad fd-roster">
    <?php
    $fdHeadKicker  = (string)$kicker;
    $fdHeadTitle   = (string)$heading;
    $fdHeadSub     = '';
    $fdHeadSubHtml = (string)$staffSubHtml;
    $fdHeadClass   = '';
    include __DIR__ . '/_shared/block_head.tpl';
    ?>

    <div class="fd-roster-grid">
        <?php foreach ($rosterCards as $fdCard): ?>
            <?php include __DIR__ . '/_shared/roster_card.tpl'; ?>
        <?php endforeach; ?>
    </div>
</div>

<?php
// Contact-card modal chrome: ONE shared dialog per request, populated from the
// clicked card's data-* attributes. Shared with org_roster (same guard).
include __DIR__ . '/_shared/roster_modal.tpl';
