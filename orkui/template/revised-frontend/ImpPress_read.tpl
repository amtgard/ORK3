<?php
/**
 * One release, statement or fact sheet as a page (Controller_ImpPress::read;
 * presskit-design §8.3). No login, no form, no ImpApi. No PDF is generated
 * (spec §5.6): the page carries a print stylesheet (imp-press-public.css,
 * @media print: page chrome, links and buttons hidden; black on white).
 *
 * Data: $Read, ImpPressPublic::item() (Item {ItemId, Type, Title, Summary,
 * Audience, Date, Url}, Body, Paragraphs, Scope, AboutShort, Contact|null,
 * KitUrl, Plain, IsTeam, Preview, Email {Subject, Body} for the team);
 * $no_index (the controller's Plan Ruling P16 decision).
 *
 * Release layout: headline, subhead, "CITY — date —" run into the first
 * paragraph, the rest, quotes as <blockquote> with attribution, then
 * "About {scope}", the media contact and "###". Statement and fact sheet:
 * the paragraphs (and the fact sheet's approved ORK facts). Copy text copies
 * the server's plain text. Team viewers also get Copy as email and Edit; on
 * a preview a bar says "Draft preview — not published."
 * Text is plain: nl2br(htmlspecialchars()) paragraph by paragraph.
 */
$rdH = static fn ($s): string => htmlspecialchars(is_scalar($s) ? (string) $s : '', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$rdJs = static function (string $rel): string {
    $file = DIR_TEMPLATE . 'revised-frontend/script/' . $rel;
    return HTTP_TEMPLATE . 'revised-frontend/script/' . $rel . '?v=' . (is_file($file) ? filemtime($file) : 0);
};
$rdStr = static fn ($v): string => is_scalar($v) ? trim((string) $v) : '';
$rdDate = static function ($ymd): string {
    $s = is_scalar($ymd) ? substr((string) $ymd, 0, 10) : '';
    if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $s, $m) || !checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
        return '';
    }
    return date('F j, Y', (int) mktime(12, 0, 0, (int) $m[2], (int) $m[3], (int) $m[1]));
};

$rd = is_array($Read ?? null) ? $Read : [];
$rdItem = is_array($rd['Item'] ?? null) ? $rd['Item'] : [];
$rdBody = is_array($rd['Body'] ?? null) ? $rd['Body'] : [];
$rdScope = is_array($rd['Scope'] ?? null) ? $rd['Scope'] : [];
$rdName = $rdStr($rdScope['name'] ?? '');
$rdToken = $rdStr($rdScope['token'] ?? '');
$rdType = $rdStr($rdItem['Type'] ?? '');
$rdId = (int) ($rdItem['ItemId'] ?? 0);
$rdTitle = $rdStr($rdItem['Title'] ?? '');
$rdParas = array_values(array_filter(array_map($rdStr, is_array($rd['Paragraphs'] ?? null) ? $rd['Paragraphs'] : []), static fn ($p) => $p !== ''));
$rdDateHuman = $rdDate($rdItem['Date'] ?? '');
$rdKit = $rdStr($rd['KitUrl'] ?? '');
$rdContact = is_array($rd['Contact'] ?? null) ? $rd['Contact'] : null;
$rdAbout = $rdStr($rd['AboutShort'] ?? '');
$rdTeam = !empty($rd['IsTeam']);
$rdPreview = !empty($rd['Preview']);
$rdEmail = $rdTeam && is_array($rd['Email'] ?? null) ? $rd['Email'] : null;
$rdLabels = ['release' => 'Press release', 'statement' => 'Statement', 'factsheet' => 'Fact sheet'];

/** One paragraph of plain text: single newlines become <br>. */
$rdP = static fn (string $p): string => nl2br($rdH($p));

$impPublicName = $rdName;
$impPublicSubtitle = $rdLabels[$rdType] ?? 'Press kit';
$impPublicMark = '';
$impPublicAccent = '';
$impPublicNoindex = !empty($no_index);
$impPublicCss = ['revised-frontend/style/imp-press-public.css'];
include __DIR__ . '/Imp_public_head.tpl';
?>
    <div class="impp-public impp-read imp-public-body" id="impp-read">
        <p class="impp-status rp-sr-only" id="impp-status" role="status" aria-live="polite"></p>

        <?php if ($rdPreview): ?>
            <p class="impp-preview-bar" role="note"><i class="fas fa-eye" aria-hidden="true"></i> Draft preview — not published.</p>
        <?php endif; ?>

        <div class="impp-read-tools impp-noprint">
            <?php if ($rdKit !== ''): ?>
                <a class="impp-back" href="<?= $rdH(UIR . $rdKit) ?>"><i class="fas fa-arrow-left" aria-hidden="true"></i> <?= $rdH($rdName) ?> press kit</a>
            <?php endif; ?>
            <div class="impp-actions">
                <button type="button" class="impp-btn impp-btn-primary" data-impp-copy="#impp-read-plain"><i class="fas fa-copy" aria-hidden="true"></i><span>Copy text</span></button>
                <?php if ($rdEmail !== null): ?>
                    <button type="button" class="impp-btn" data-impp-copy="#impp-read-email"><i class="fas fa-envelope" aria-hidden="true"></i><span>Copy as email</span></button>
                <?php endif; ?>
                <?php if ($rdTeam && $rdToken !== '' && $rdId > 0): ?>
                    <a class="impp-btn impp-btn-quiet" href="<?= $rdH(UIR . 'ImpPress/edit/' . $rdToken . '&item=' . $rdId) ?>"><i class="fas fa-pen" aria-hidden="true"></i><span>Edit</span></a>
                <?php endif; ?>
            </div>
            <textarea class="impp-copy-src" id="impp-read-plain" hidden readonly tabindex="-1" aria-hidden="true"><?= $rdH($rd['Plain'] ?? '') ?></textarea>
            <?php if ($rdEmail !== null): ?>
                <textarea class="impp-copy-src" id="impp-read-email" hidden readonly tabindex="-1" aria-hidden="true"><?= $rdH('Subject: ' . $rdStr($rdEmail['Subject'] ?? '') . "\n\n" . (is_scalar($rdEmail['Body'] ?? null) ? (string) $rdEmail['Body'] : '')) ?></textarea>
            <?php endif; ?>
        </div>

        <article class="impp-card impp-article" aria-labelledby="impp-read-title">
            <p class="impp-print-only impp-print-issuer"><?= $rdH($rdName) ?> · <?= $rdH($rdLabels[$rdType] ?? 'Press kit') ?></p>
            <?php if ($rdType === 'release'): ?>
                <h2 class="impp-read-title" id="impp-read-title"><?= $rdH($rdStr($rdBody['headline'] ?? '') !== '' ? $rdBody['headline'] : $rdTitle) ?></h2>
                <?php if ($rdStr($rdBody['subhead'] ?? '') !== ''): ?>
                    <p class="impp-read-subhead"><?= $rdH($rdBody['subhead']) ?></p>
                <?php endif; ?>
                <?php
                $rdCity = $rdStr($rdBody['city'] ?? '');
                $rdLead = implode(' — ', array_filter([mb_strtoupper($rdCity, 'UTF-8'), $rdDate($rdBody['date'] ?? '')], static fn ($s) => $s !== ''));
                ?>
                <div class="impp-prose">
                    <?php foreach ($rdParas as $rdI => $rdPara): ?>
                        <?php if ($rdI === 0 && $rdLead !== ''): ?>
                            <p><strong class="impp-dateline"><?= $rdH($rdLead) ?> —</strong> <?= $rdP($rdPara) ?></p>
                        <?php else: ?>
                            <p><?= $rdP($rdPara) ?></p>
                        <?php endif; ?>
                    <?php endforeach; ?>
                    <?php if ($rdParas === [] && $rdLead !== ''): ?>
                        <p><strong class="impp-dateline"><?= $rdH($rdLead) ?></strong></p>
                    <?php endif; ?>
                    <?php foreach (is_array($rdBody['quotes'] ?? null) ? $rdBody['quotes'] : [] as $rdQ):
                        if (!is_array($rdQ) || $rdStr($rdQ['text'] ?? '') === '') {
                            continue;
                        }
                        ?>
                        <blockquote class="impp-quote">
                            <p>“<?= $rdP($rdStr($rdQ['text'])) ?>”</p>
                            <?php if ($rdStr($rdQ['who'] ?? '') !== ''): ?>
                                <footer>— <?= $rdH($rdQ['who']) ?></footer>
                            <?php endif; ?>
                        </blockquote>
                    <?php endforeach; ?>
                </div>
                <?php if ($rdAbout !== ''): ?>
                    <h3 class="impp-sub">About <?= $rdH($rdName) ?></h3>
                    <div class="impp-prose">
                        <?php foreach (preg_split('/\n[ \t]*\n/u', str_replace(["\r\n", "\r"], "\n", $rdAbout)) ?: [] as $rdAp): ?>
                            <?php if (trim($rdAp) !== ''): ?><p><?= $rdP(trim($rdAp)) ?></p><?php endif; ?>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
                <?php if ($rdContact !== null):
                    $rdCParts = array_values(array_filter([$rdStr($rdContact['Name'] ?? ''), $rdStr($rdContact['Email'] ?? ''), $rdStr($rdContact['Phone'] ?? '')], static fn ($s) => $s !== ''));
                    ?>
                    <?php if ($rdCParts !== []): ?>
                        <p class="impp-read-contact"><strong>Media contact:</strong> <?= $rdH(implode(', ', $rdCParts)) ?></p>
                    <?php endif; ?>
                <?php endif; ?>
                <p class="impp-endmark" aria-hidden="true">###</p>
            <?php else: ?>
                <h2 class="impp-read-title" id="impp-read-title"><?= $rdH($rdTitle) ?></h2>
                <?php if ($rdDateHuman !== ''): ?>
                    <p class="impp-meta"><time datetime="<?= $rdH(substr($rdStr($rdItem['Date'] ?? ''), 0, 10)) ?>"><?= $rdH($rdDateHuman) ?></time></p>
                <?php endif; ?>
                <?php
                $rdFacts = $rdType === 'factsheet' && is_array($rdBody['facts'] ?? null) ? $rdBody['facts'] : null;
                $rdFLines = [];
                foreach ($rdFacts !== null && is_array($rdFacts['lines'] ?? null) ? $rdFacts['lines'] : [] as $rdL) {
                    if (is_array($rdL) && $rdStr($rdL['text'] ?? '') !== '') {
                        $rdFLines[] = $rdStr($rdL['text']);
                    }
                }
                ?>
                <?php if ($rdFLines !== []): ?>
                    <ul class="impp-fact-lines">
                        <?php foreach ($rdFLines as $rdL): ?><li><?= $rdH($rdL) ?></li><?php endforeach; ?>
                    </ul>
                    <?php if ($rdDate($rdFacts['as_of'] ?? '') !== ''): ?>
                        <p class="impp-muted">From the ORK, as of <?= $rdH($rdDate($rdFacts['as_of'])) ?>.</p>
                    <?php endif; ?>
                <?php endif; ?>
                <div class="impp-prose">
                    <?php foreach ($rdParas as $rdPara): ?>
                        <p><?= $rdP($rdPara) ?></p>
                    <?php endforeach; ?>
                </div>
                <?php if ($rdContact !== null && $rdStr($rdContact['Email'] ?? '') !== ''): ?>
                    <p class="impp-read-contact"><strong>Media contact:</strong> <?= $rdH(implode(', ', array_filter([$rdStr($rdContact['Name'] ?? ''), $rdStr($rdContact['Email'] ?? '')], static fn ($s) => $s !== ''))) ?></p>
                <?php endif; ?>
            <?php endif; ?>
        </article>
    </div>
</div><?php /* .imp-public, opened in Imp_public_head.tpl */ ?>

<script src="<?= $rdH($rdJs('imp/imp-press-public.js')) ?>"></script>
