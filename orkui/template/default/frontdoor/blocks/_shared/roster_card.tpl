<?php
/**
 * Shared partial: _shared/roster_card.tpl — ONE person card, shared by
 * staff_roster and org_roster so both blocks look and behave the same.
 *
 * Caller sets $fdCard before including:
 *   primary, secondary, role, bio, photo, initials, link   raw text
 *   photoAlt? an author-written alt; '' by default, since the name sits right
 *             beside the photo and would only be read twice
 *   contact   an ALREADY entity-encoded address that has passed the caller's
 *             strict "&#NN;" gate (and its show_contact gate), or ''
 *
 * Structure (stretched-button pattern): the card is a plain container; the
 * person's NAME is the one real <button> (aria-haspopup="dialog") carrying the
 * data-fd-* contract the shared #fdRosterModal reads, and its ::after covers
 * the card so the whole card still clicks. The mailto link is a SIBLING raised
 * above that overlay, so it is a real link and its own tab stop — one tab stop
 * per card, plus one per published address.
 *
 * A card whose dialog would add nothing beyond what the card already shows (no
 * bio, contact, photo or profile link) is not interactive at all: no button,
 * no "View details".
 *
 * Every raw value is escaped here; `contact` is emitted as-is (re-escaping it
 * would print "&#64;" literally).
 */
$fdc = $fdCard;
$fdcEsc = function ($v) {
    return htmlspecialchars((string)$v, ENT_QUOTES);
};
$fdcContact = (string)($fdc['contact'] ?? '');
$fdcPhoto   = (string)($fdc['photo'] ?? '');
$fdcLink    = (string)($fdc['link'] ?? '');
$fdcBio     = (string)($fdc['bio'] ?? '');
$fdcOpens   = $fdcBio !== '' || $fdcContact !== '' || $fdcPhoto !== '' || $fdcLink !== '';
?>
<div class="fd-roster-card<?= $fdcOpens ? ' is-interactive' : '' ?>">
    <?php if ($fdcPhoto !== ''): ?>
        <img class="fd-roster-photo" src="<?= $fdcEsc($fdcPhoto) ?>" alt="<?= $fdcEsc($fdc['photoAlt'] ?? '') ?>" loading="lazy">
    <?php else: ?>
        <div class="fd-roster-photo fd-roster-photo-empty" aria-hidden="true"><?= $fdcEsc($fdc['initials']) ?></div>
    <?php endif; ?>
    <div class="fd-roster-text">
        <?php if ($fdcOpens): ?>
            <button type="button" class="fd-roster-name fd-roster-open fd-roster-card-modal" aria-haspopup="dialog"
                    data-fd-name="<?= $fdcEsc($fdc['primary']) ?>"
                    data-fd-secondary="<?= $fdcEsc($fdc['secondary']) ?>"
                    data-fd-role="<?= $fdcEsc($fdc['role']) ?>"
                    data-fd-bio="<?= $fdcEsc($fdcBio) ?>"
                    data-fd-initials="<?= $fdcEsc($fdc['initials']) ?>"
                    data-fd-img="<?= $fdcEsc($fdcPhoto) ?>"
                    <?php if ($fdcLink !== ''): ?>data-fd-link="<?= $fdcEsc($fdcLink) ?>"<?php endif; ?>
                    <?php if ($fdcContact !== ''): ?>data-fd-contact="<?= $fdcContact ?>"<?php endif; ?>><?= $fdcEsc($fdc['primary']) ?></button>
        <?php else: ?>
            <div class="fd-roster-name"><?= $fdcEsc($fdc['primary']) ?></div>
        <?php endif; ?>
        <?php if ((string)$fdc['secondary'] !== ''): ?>
            <div class="fd-roster-secondary"><?= $fdcEsc($fdc['secondary']) ?></div>
        <?php endif; ?>
        <?php if ((string)$fdc['role'] !== ''): ?>
            <div class="fd-roster-role"><?= $fdcEsc($fdc['role']) ?></div>
        <?php endif; ?>
        <?php if ($fdcBio !== ''): ?>
            <div class="fd-roster-bio"><?= nl2br($fdcEsc($fdcBio)) ?></div>
        <?php endif; ?>
        <?php if ($fdcContact !== ''): ?>
            <a class="fd-orgr-contact" href="mailto:<?= $fdcContact ?>"><i class="fas fa-envelope" aria-hidden="true"></i> <span><?= $fdcContact ?></span></a>
        <?php endif; ?>
        <?php if ($fdcOpens): ?>
            <span class="fd-roster-more" aria-hidden="true"><span class="fd-roster-more-text">View details</span> <i class="fas fa-arrow-right"></i></span>
        <?php endif; ?>
    </div>
</div>
<?php
unset($fdc, $fdcEsc, $fdcContact, $fdcPhoto, $fdcLink, $fdcBio, $fdcOpens);
