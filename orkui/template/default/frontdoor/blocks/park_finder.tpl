<?php
/**
 * Partial: park_finder.tpl
 * Receives: $blockFields (kicker, heading, intro, miles, limit), UIR.
 *
 * "Find Amtgard near you": the visitor shares their location or types a place,
 * and the nearest active parks come back as cards (distance, next meeting and
 * where, the forecast for that day, links to the park). This partial renders
 * the form only and fetches nothing; frontdoor.js calls FinderAjax/near and
 * builds the cards with textContent, so no park data is ever written as HTML.
 *
 * No map on purpose: an interactive Google map bills per load. Every card links
 * out to directions, and the Atlas link below is the map for those who want it.
 */
$pfKicker  = (string) ($blockFields['kicker'] ?? '');
$pfHeading = (string) ($blockFields['heading'] ?? '');
$pfIntro   = (string) ($blockFields['intro'] ?? '');
$pfMiles   = fdClampLimit($blockFields['miles'] ?? null, Park::NEARBY_DISTANCE_DEFAULT, Park::NEARBY_DISTANCE_MAX);
$pfLimit   = fdClampLimit($blockFields['limit'] ?? null, Park::NEARBY_LIMIT_DEFAULT, Park::NEARBY_LIMIT_MAX);
?>
<section class="fd-pad fd-section-light fdb-finder" data-fdb-finder
         data-endpoint="<?= htmlspecialchars(UIR . 'FinderAjax/near', ENT_QUOTES) ?>"
         data-miles="<?= (int) $pfMiles ?>" data-limit="<?= (int) $pfLimit ?>">
    <?php if ($pfKicker !== ''): ?>
        <div class="fd-kicker fd-kicker-d"><?= htmlspecialchars($pfKicker, ENT_QUOTES) ?></div>
    <?php endif; ?>
    <?php if ($pfHeading !== ''): ?>
        <h2 class="fd-sec-title"><?= htmlspecialchars($pfHeading, ENT_QUOTES) ?></h2>
    <?php endif; ?>
    <?php if ($pfIntro !== ''): ?>
        <p class="fdb-finder-intro"><?= nl2br(htmlspecialchars($pfIntro, ENT_QUOTES)) ?></p>
    <?php endif; ?>

    <form class="fdb-finder-form" role="search" data-fdb-finder-form>
        <button type="button" class="fdb-finder-btn fdb-finder-locate" data-fdb-finder-locate>
            Use my location
        </button>
        <span class="fdb-finder-or" aria-hidden="true">or</span>
        <input class="fdb-finder-input" type="search" name="q" maxlength="120"
               aria-label="City, region or postal code"
               placeholder="City, region or postal code" autocomplete="off" enterkeyhint="search">
        <button type="submit" class="fdb-finder-btn fdb-finder-go">Search</button>
    </form>

    <p class="fdb-finder-status" role="status" aria-live="polite" data-fdb-finder-status></p>
    <div class="fdb-finder-results" data-fdb-finder-results></div>

    <p class="fdb-finder-more">
        <a class="fd-link" data-cta="park_finder" href="<?= htmlspecialchars(UIR . 'Atlas', ENT_QUOTES) ?>">Browse every park on the map &rarr;</a>
    </p>
    <noscript>
        <p class="fdb-finder-more">This search needs JavaScript. You can still browse every park on the map above.</p>
    </noscript>
</section>
