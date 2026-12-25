<?php
/**
 * The Amtgard Media Release, public (Controller_Imp::release, no login).
 *
 * docs/legal/amtgard-media-release-v1.md rendered by GuideDoc. Variables:
 *   $ReleaseHtml     rendered HTML; h2/h3 carry ids
 *   $ReleaseToc      list of {id, text, level}
 *   $ReleaseVersion  ImpPhoto::RELEASE_VERSION, e.g. 'amr-1.0'
 *   $Error           set when the Markdown file is missing
 *
 * The Markdown's h1 is dropped (the header band carries the title). Its first
 * block, the DRAFT notice while the text awaits legal review, stays and is
 * styled as a warning by imp.css.
 */
$relH     = static fn ($s): string => htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
$relHtml  = (string) preg_replace('#<h1>.*?</h1>#s', '', (string) ($ReleaseHtml ?? ''), 1);
$relToc   = array_values(array_filter(
    is_array($ReleaseToc ?? null) ? $ReleaseToc : [],
    static fn ($t) => (int) $t['level'] === 2
));
$relError = trim((string) ($Error ?? ''));
$relCss   = static fn (string $rel): string => HTTP_TEMPLATE . $rel . '?v=' . filemtime(DIR_TEMPLATE . $rel);
?>
<link rel="stylesheet" href="<?= $relCss('revised-frontend/style/revised.css') ?>">
<link rel="stylesheet" href="<?= $relCss('default/style/reports.css') ?>">
<link rel="stylesheet" href="<?= $relCss('revised-frontend/style/imp.css') ?>">

<div class="rp-root imp-root">
    <div class="rp-header">
        <div class="rp-header-left">
            <div class="rp-header-icon-title">
                <i class="fas fa-file-signature rp-header-icon" aria-hidden="true"></i>
                <h1 class="rp-header-title">Amtgard Media Release</h1>
            </div>
            <div class="imp-scope"><span>The terms every photo in the ORK photo library is shared under</span></div>
        </div>
    </div>

    <?php if ($relError !== ''): ?>
        <div class="rp-body">
            <div class="rp-table-area"><p role="alert"><?= $relH($relError) ?></p></div>
        </div>
    <?php else: ?>
        <div class="imp-doc-layout">
            <?php if ($relToc): ?>
                <nav class="imp-doc-toc" aria-labelledby="imp-rel-toc-h">
                    <h2 id="imp-rel-toc-h">On this page</h2>
                    <ol>
                        <?php foreach ($relToc as $t): ?>
                            <li><a href="#<?= $relH($t['id']) ?>"><?= $relH($t['text']) ?></a></li>
                        <?php endforeach; ?>
                    </ol>
                </nav>
            <?php endif; ?>
            <article class="imp-doc">
                <p class="imp-doc-meta">Release version <?= $relH($ReleaseVersion ?? '') ?>.
                    Each photo stays under the version it was uploaded with.</p>
                <?php /* PLACEHOLDER: the takedown role address is set before launch (docs/imp-deploy.md §0). */ ?>
                <p class="imp-doc-meta">To ask for a photo to be taken down, write to
                    <strong>[takedown contact address — set before launch]</strong>. You don't need an ORK account.</p>
                <p class="imp-doc-meta">News media may run a photo only when its uploader also chose
                    <a href="<?= UIR ?>ImpPress/pressuse">Amtgard Press Use</a> for it.</p>
                <div class="imp-md"><?= $relHtml ?></div>
            </article>
        </div>
    <?php endif; ?>
</div>
