<?php
/**
 * Shared partial: _shared/roster_modal.tpl — the ONE contact-card dialog that
 * every roster-style block's cards open (staff_roster, org_roster).
 *
 * Emitted once per request however many roster blocks a page carries; the
 * $GLOBALS['__fd_roster_modal_emitted'] guard is the contract both blocks share.
 * frontdoor.js populates it from the clicked .fd-roster-card-modal's data-*
 * attributes (fdName, fdSecondary, fdRole, fdBio, fdInitials, fdImg, fdLink,
 * fdContact) — every value lands via textContent / setAttribute, never HTML.
 *
 * fdContact (org_roster only) is an entity-encoded address: the browser decodes
 * the attribute, the script writes it as a mailto: link. A block that must not
 * publish contact simply never emits the attribute; the link then stays hidden.
 *
 * Lives under _shared/ so render_blocks.tpl (which dispatches on
 * blocks/{type}.tpl) can never reach it as a block type.
 */
if (empty($GLOBALS['__fd_roster_modal_emitted'])):
    $GLOBALS['__fd_roster_modal_emitted'] = true;
?>
<div class="fd-rmodal" id="fdRosterModal" hidden aria-hidden="true">
    <div class="fd-rmodal-backdrop" data-fd-close></div>
    <div class="fd-rmodal-card" role="dialog" aria-modal="true" aria-labelledby="fdRModalName" tabindex="-1">
        <button type="button" class="fd-rmodal-close" data-fd-close aria-label="Close">&times;</button>
        <div class="fd-rmodal-avatar" id="fdRModalAvatar" aria-hidden="true"></div>
        <h3 class="fd-rmodal-name fd-serif" id="fdRModalName"></h3>
        <div class="fd-rmodal-secondary" id="fdRModalSecondary" hidden></div>
        <div class="fd-rmodal-role" id="fdRModalRole" hidden></div>
        <div class="fd-rmodal-bio" id="fdRModalBio" hidden></div>
        <a class="fd-rmodal-contact" id="fdRModalContact" hidden><i class="fas fa-envelope" aria-hidden="true"></i> <span></span></a>
        <a class="fd-rmodal-profile" id="fdRModalProfile" hidden><i class="fas fa-external-link-alt"></i> View full profile &rarr;</a>
    </div>
</div>
<?php endif; ?>
