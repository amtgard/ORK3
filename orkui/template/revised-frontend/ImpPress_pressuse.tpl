<?php
/**
 * The Amtgard Press Use text, public (Controller_ImpPress::pressuse, no login).
 *
 * docs/legal/amtgard-press-use-v1.md rendered by GuideDoc::render, as
 * Imp_release.tpl renders the media release. Variables:
 *   $PressUseHtml     rendered HTML; h2/h3 carry ids
 *   $PressUseToc      list of {id, text, level}
 *   $PressUseVersion  ImpPressConsent's version, e.g. 'press-1.0'
 *   $Error            set when the Markdown file is missing
 *
 * The Markdown's h1 is dropped (the header band carries the title). Its
 * first block, the DRAFT notice while the text awaits legal review, stays
 * and is styled as a warning by imp.css.
 */
$puH = static fn ($s): string => htmlspecialchars(is_scalar($s) ? (string) $s : '', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$puHtml = (string) preg_replace('#<h1>.*?</h1>#s', '', (string) ($PressUseHtml ?? ''), 1);
$puToc = array_values(array_filter(
    is_array($PressUseToc ?? null) ? $PressUseToc : [],
    static fn ($t) => is_array($t) && (int) ($t['level'] ?? 0) === 2
));
$puError = trim(is_scalar($Error ?? null) ? (string) $Error : '');
$puCss = static function (string $rel): string {
    $file = DIR_TEMPLATE . $rel;
    return HTTP_TEMPLATE . $rel . '?v=' . (is_file($file) ? filemtime($file) : 0);
};
?>
<link rel="stylesheet" href="<?= $puH($puCss('revised-frontend/style/revised.css')) ?>">
<link rel="stylesheet" href="<?= $puH($puCss('default/style/reports.css')) ?>">
<link rel="stylesheet" href="<?= $puH($puCss('revised-frontend/style/imp.css')) ?>">

<div class="rp-root imp-root">
    <div class="rp-header">
        <div class="rp-header-left">
            <div class="rp-header-icon-title">
                <i class="fas fa-newspaper rp-header-icon" aria-hidden="true"></i>
                <h1 class="rp-header-title">Amtgard Press Use</h1>
            </div>
            <div class="imp-scope"><span>When news media may run a photo from the ORK photo library</span></div>
        </div>
    </div>

    <?php if ($puError !== ''): ?>
        <div class="rp-body">
            <div class="rp-table-area"><p role="alert"><?= $puH($puError) ?></p></div>
        </div>
    <?php else: ?>
        <div class="imp-doc-layout">
            <?php if ($puToc): ?>
                <nav class="imp-doc-toc" aria-labelledby="imp-pu-toc-h">
                    <h2 id="imp-pu-toc-h">On this page</h2>
                    <ol>
                        <?php foreach ($puToc as $t): ?>
                            <li><a href="#<?= $puH($t['id'] ?? '') ?>"><?= $puH($t['text'] ?? '') ?></a></li>
                        <?php endforeach; ?>
                    </ol>
                </nav>
            <?php endif; ?>
            <article class="imp-doc">
                <p class="imp-doc-meta">Press Use version <?= $puH($PressUseVersion ?? '') ?>.
                    Each uploader chooses Press Use for their own photos and can withdraw it.</p>
                <p class="imp-doc-meta">Every photo is also under the
                    <a href="<?= $puH(UIR . 'Imp/release') ?>">Amtgard Media Release</a>, which says how to ask for a photo to be removed.</p>
                <div class="imp-md"><?= $puHtml ?></div>
            </article>
        </div>
    <?php endif; ?>
</div>
