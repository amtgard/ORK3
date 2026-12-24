<?php
/**
 * Partial: contact_form.tpl — a form that reaches this group's current officers
 * (Monarch, Prime Minister, Regent) without showing anyone's address. Kingdom
 * and park sites only. Posts to ContactAjax/send; js/frontdoor.js keeps the
 * visitor on the page, and it still works without.
 * Receives: $blockFields {heading, intro}, $SiteSlug, $SiteNavScope*
 */
$cfScope = (string) ($SiteNavScopeType ?? 'global');
$cfOpen  = false;
if (class_exists('APIModel') && ($cfScope === 'kingdom' || $cfScope === 'park')) {
    try {
        $cfOpen = (bool) (new APIModel('CmsContact'))->CanReceive($cfScope, (int) ($SiteNavScopeId ?? 0));
    } catch (\Throwable $e) {
        $cfOpen = false;
    }
}
if (!$cfOpen) {
    if ($fdIsPreview) {
        fdEmptyBlockNotice($cfScope === 'kingdom' || $cfScope === 'park'
            ? 'The contact form is hidden because no current Monarch, Prime Minister or Regent has an email address in the ORK.'
            : 'The contact form works on kingdom and park sites only.');
    }
    return;
}
$cfHeading = trim((string) ($blockFields['heading'] ?? ''));
$cfIntro   = trim((string) ($blockFields['intro'] ?? ''));
$cfId      = 'fdb-contact-' . substr(md5(uniqid('', true)), 0, 6);
$cfAction  = parse_url(UIR, PHP_URL_PATH) . '?Route=ContactAjax/send';
?>
<div class="fd-pad fdb-contact">
    <?php if ($cfHeading !== ''): ?>
        <h2 class="fd-sec-title"><?= htmlspecialchars($cfHeading, ENT_QUOTES) ?></h2>
    <?php endif; ?>
    <?php if ($cfIntro !== ''): ?>
        <p><?= nl2br(htmlspecialchars($cfIntro, ENT_QUOTES)) ?></p>
    <?php endif; ?>
    <form method="post" action="<?= htmlspecialchars($cfAction, ENT_QUOTES) ?>" data-fd-contact>
        <input type="hidden" name="site" value="<?= htmlspecialchars((string) ($SiteSlug ?? ''), ENT_QUOTES) ?>">
        <label for="<?= $cfId ?>-n">Your name</label>
        <input id="<?= $cfId ?>-n" name="name" type="text" maxlength="80" autocomplete="name" required>
        <label for="<?= $cfId ?>-e">Your email, so they can reply</label>
        <input id="<?= $cfId ?>-e" name="email" type="email" maxlength="190" autocomplete="email" required>
        <label for="<?= $cfId ?>-m">Message</label>
        <textarea id="<?= $cfId ?>-m" name="message" rows="6" maxlength="4000" required></textarea>
        <?php // Hidden from people. Whoever fills this in is a robot. ?>
        <div class="fdb-contact-trap" aria-hidden="true"><label>Leave this empty <input type="text" name="website" tabindex="-1" autocomplete="off"></label></div>
        <button type="submit" class="fd-btn-gold"<?= $fdIsPreview ? ' disabled' : '' ?>>Send</button>
        <p class="fdb-contact-note" role="status" aria-live="polite">Goes to the current officers. Your message is not kept on this website.</p>
    </form>
</div>
