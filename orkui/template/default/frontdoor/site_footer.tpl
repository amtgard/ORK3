<?php
/*
 * site_footer.tpl — footer for the Amtgard-level public pages (home, CMS pages,
 * news). The legal links and the trademark line used to come from the ORK's own
 * footer, which these pages no longer load.
 */
$siteUir = defined('UIR') ? UIR : 'index.php?Route=';
?>
<footer class="org-footer">
    <nav class="fd-footer-links" aria-label="Footer">
        <a class="org-footer-tie" href="<?= htmlspecialchars($siteUir, ENT_QUOTES) ?>Directory">Online Record Keeper</a>
        <a class="org-footer-tie" href="<?= htmlspecialchars($siteUir, ENT_QUOTES) ?>Page/view/privacy-policy">Privacy Policy</a>
        <a class="org-footer-tie" href="<?= htmlspecialchars($siteUir, ENT_QUOTES) ?>Page/view/terms-of-service">Terms of Service</a>
    </nav>
    <p class="fd-footer-legal">Amtgard is a registered trademark of Amtgard International, Inc., a 501(c)(3) non-profit organization.</p>
</footer>
