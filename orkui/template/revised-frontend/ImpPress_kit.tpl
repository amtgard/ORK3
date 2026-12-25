<?php
/**
 * The public press page (Controller_ImpPress::kit; spec §5.6 S-MUST-5,
 * presskit-design §8.3). No login, no form, no IMP nav, no ImpApi, no CSRF
 * token. One fast page, in the order a reporter reads it:
 *   header (Imp_public_head.tpl: name, heraldry, the accent rule)
 *   → one-liner → Media contact → News (releases and statements, newest
 *   first, each linking to ImpPress/read/{id}) → About (Brand's About stack,
 *   each length with Copy text) → Fact sheet → Press photos → Logos with
 *   usage notes and the Brand item → Documents and graphics → footer.
 * Empty sections are omitted entirely. A live press page sends no noindex
 * (Plan Ruling P16).
 *
 * Data: $Kit, ImpPressPublic::kit() (Scope, HeraldryUrl, Accent, OneLiner,
 * Contact|null, News, About, Logos, Usage, Sections {factsheet|null, photos,
 * documents, graphics}, BrandItem {Updated}, BrandPublicRoute, Brand|null,
 * BrandQr (optional), TakedownContact, PressUseUrl). Every URL in it is a
 * route ('ImpPress/…'); this page prefixes UIR.
 *
 * Brand with no member brand (Plan Ruling P18): window.ImpPressBrand (the
 * press-view brand, mark URLs rewritten here to root-relative
 * index.php?Route=ImpPress/logo/… so the browser fetches them from the press
 * route) and window.ImpPressBrandQr ({size, rows} or null), both script-safe.
 * The Brand item's buttons call ImpBrandKit with includeInternal: false. No
 * URL here points at ImpBrand/file/.
 *
 * Press photos (Ruling R26): a credit-required photo prints "Photo: {credit}"
 * beside its download; "With credit on the image" is drawn in the browser by
 * imp-press-public.js from the hires file, decoded at no more than 16
 * megapixels (the label states the output size), saved as JPEG 0.92.
 *
 * Text is plain: every body prints as nl2br(htmlspecialchars()) paragraph by
 * paragraph; nothing renders as HTML.
 *
 * Second wave (S-SHOULD-5, spec §7.6): an item that comes from an ancestor
 * (its From is the ancestor's name; '' for the scope's own) carries a
 * "From {scope}" label in News, the fact sheet, photos and documents. A
 * document made from a Print Studio template links "Customize this for your
 * park" to $Kit['Customize'][ItemId] (Model_ImpPress::public_kit fills it
 * only for a signed-in viewer with a role here, so a reporter never sees it).
 */
$kpH = static fn ($s): string => htmlspecialchars(is_scalar($s) ? (string) $s : '', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$kpJs = static function (string $rel): string {
    $file = DIR_TEMPLATE . 'revised-frontend/script/' . $rel;
    return HTTP_TEMPLATE . 'revised-frontend/script/' . $rel . '?v=' . (is_file($file) ? filemtime($file) : 0);
};
$kpFlags = JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE;
$kpStr = static fn ($v): string => is_scalar($v) ? trim((string) $v) : '';
$kpList = static fn ($v): array => is_array($v) ? array_values(array_filter($v, 'is_array')) : [];

/** A route ('ImpPress/…') as a page link. */
$kpUrl = static fn (string $route): string => UIR . ltrim($route, '/');
/** A route as a root-relative URL (same origin, for fetch and <img>). */
$kpRoot = static function (string $route): string {
    $u = UIR . ltrim($route, '/');
    $path = (string) parse_url($u, PHP_URL_PATH);
    $query = parse_url($u, PHP_URL_QUERY);
    if ($path === '' || $path[0] !== '/') {
        $path = '/' . $path;
    }
    return $path . (is_string($query) && $query !== '' ? '?' . $query : '');
};
/** 'YYYY-MM-DD…' to 'December 7, 2026'; '' when it is not a date. */
$kpDate = static function ($ymd): string {
    $s = is_scalar($ymd) ? substr((string) $ymd, 0, 10) : '';
    if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $s, $m) || !checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
        return '';
    }
    return date('F j, Y', (int) mktime(12, 0, 0, (int) $m[2], (int) $m[3], (int) $m[1]));
};
/** 1024-based, as ImpPressCore.formatBytes: "812 KB", "2.4 MB". */
$kpBytes = static function ($n): string {
    $n = max(0, (int) $n);
    $trim = static function (float $v): string {
        $s = number_format($v, 1, '.', '');
        return substr($s, -2) === '.0' ? substr($s, 0, -2) : $s;
    };
    if ($n < 1024) {
        return $n . ($n === 1 ? ' byte' : ' bytes');
    }
    if ($n < 1048576) {
        return (int) round($n / 1024) . ' KB';
    }
    if ($n < 1073741824) {
        return $trim($n / 1048576) . ' MB';
    }
    return $trim($n / 1073741824) . ' GB';
};
/** Plain text as paragraphs: blank lines split, single newlines become <br>. */
$kpParas = static function (string $text) use ($kpH): string {
    $out = '';
    foreach (preg_split('/\n[ \t]*\n/u', str_replace(["\r\n", "\r"], "\n", $text)) ?: [] as $p) {
        $p = trim($p);
        if ($p !== '') {
            $out .= '<p>' . nl2br($kpH($p)) . '</p>';
        }
    }
    return $out;
};
/** The output size of the credited download: the master, scaled to at most 16 megapixels. */
$kpCreditSize = static function (int $w, int $h): array {
    $max = 16777216;
    if ($w <= 0 || $h <= 0 || $w * $h <= $max) {
        return [max(0, $w), max(0, $h)];
    }
    $s = sqrt($max / ($w * $h));
    return [max(1, (int) floor($w * $s)), max(1, (int) floor($h * $s))];
};

$kpKit = is_array($Kit ?? null) ? $Kit : [];
$kpScope = is_array($kpKit['Scope'] ?? null) ? $kpKit['Scope'] : [];
$kpToken = $kpStr($kpScope['token'] ?? '');
$kpName = $kpStr($kpScope['name'] ?? '');
$kpSections = is_array($kpKit['Sections'] ?? null) ? $kpKit['Sections'] : [];

$kpAbout = $kpList($kpKit['About'] ?? []);
$kpOne = $kpStr($kpKit['OneLiner'] ?? '');
if ($kpOne === '' && isset($kpAbout[0])) {
    $kpOne = $kpStr($kpAbout[0]['one'] ?? '');
}
$kpContact = is_array($kpKit['Contact'] ?? null) ? $kpKit['Contact'] : null;
if ($kpContact !== null && $kpStr($kpContact['Name'] ?? '') === '' && $kpStr($kpContact['Email'] ?? '') === '' && $kpStr($kpContact['Phone'] ?? '') === '') {
    $kpContact = null;
}
$kpVisit = is_array($kpKit['Visit'] ?? null) ? $kpKit['Visit'] : [];
$kpDays = $kpList($kpVisit['Days'] ?? []);
$kpLinks = $kpList($kpVisit['Links'] ?? []);
$kpNews = $kpList($kpKit['News'] ?? []);
$kpFacts = is_array($kpSections['factsheet'] ?? null) ? $kpSections['factsheet'] : null;
$kpPhotos = $kpList($kpSections['photos'] ?? []);
$kpDocs = array_merge($kpList($kpSections['documents'] ?? []), $kpList($kpSections['graphics'] ?? []));
$kpLogos = $kpList($kpKit['Logos'] ?? []);
$kpUsage = array_values(array_filter(array_map($kpStr, is_array($kpKit['Usage'] ?? null) ? $kpKit['Usage'] : []), static fn ($u) => $u !== ''));
$kpBrandRoute = $kpStr($kpKit['BrandPublicRoute'] ?? '');
$kpTakedown = $kpStr($kpKit['TakedownContact'] ?? '');
$kpPressUse = $kpStr($kpKit['PressUseUrl'] ?? '') !== '' ? $kpStr($kpKit['PressUseUrl']) : 'ImpPress/pressuse';
$kpBrandUpdated = $kpDate(is_array($kpKit['BrandItem'] ?? null) ? ($kpKit['BrandItem']['Updated'] ?? '') : '');

// The press-view brand, every mark URL root-relative (the bare 'ImpPress/logo/…'
// route would resolve against the page's path). Anything not on the press route is dropped.
$kpBrand = is_array($kpKit['Brand'] ?? null) ? $kpKit['Brand'] : null;
if ($kpBrand !== null) {
    foreach (is_array($kpBrand['marks'] ?? null) ? $kpBrand['marks'] : [] as $kpI => $kpMark) {
        if (!is_array($kpMark) || !is_array($kpMark['versions'] ?? null)) {
            continue;
        }
        foreach ($kpMark['versions'] as $kpV => $kpFile) {
            if (!is_array($kpFile)) {
                continue;
            }
            foreach (['url', 'master', 'thumb'] as $kpF) {
                $kpU = is_string($kpFile[$kpF] ?? null) ? $kpFile[$kpF] : '';
                $kpFile[$kpF] = strncmp($kpU, 'ImpPress/logo/', 14) === 0 ? $kpRoot($kpU) : '';
            }
            $kpBrand['marks'][$kpI]['versions'][$kpV] = $kpFile;
        }
    }
    // Press-mode sources are {name, publicOn} rows (ImpBrand::built). The page and
    // ImpBrandCore (aboutStack: 'About ' + sources[from]) both want the rung name:
    // flatten to strings so neither prints "About" alone or "About [object Object]".
    if (is_array($kpBrand['sources'] ?? null)) {
        foreach ($kpBrand['sources'] as $kpT => $kpRow) {
            $kpBrand['sources'][$kpT] = is_array($kpRow) ? $kpStr($kpRow['name'] ?? '') : $kpStr($kpRow);
        }
    }
}
$kpQr = null;
if (is_array($kpKit['BrandQr'] ?? null) && is_array($kpKit['BrandQr']['rows'] ?? null)) {
    $kpQr = ['size' => (int) ($kpKit['BrandQr']['size'] ?? 0), 'rows' => array_values(array_map('strval', $kpKit['BrandQr']['rows']))];
}
$kpBrandSources = $kpBrand !== null && is_array($kpBrand['sources'] ?? null) ? $kpBrand['sources'] : [];
$kpFrom = static function (string $from) use ($kpToken, $kpName, $kpBrandSources, $kpStr): string {
    if ($from === '' || $from === $kpToken) {
        return $kpName;
    }
    $n = $kpStr($kpBrandSources[$from] ?? '');
    return $n !== '' ? $n : ($from === 'a' ? 'Amtgard' : '');
};

/** '{W}×{H}' of a {W, H} pair; '' when either is unknown. */
$kpDim = static fn (array $f): string => (int) ($f['W'] ?? 0) > 0 && (int) ($f['H'] ?? 0) > 0 ? (int) $f['W'] . '×' . (int) $f['H'] : '';
$kpTypeLabel = ['release' => 'Press release', 'statement' => 'Statement', 'factsheet' => 'Fact sheet'];
$kpDocIcon = static function (string $type, string $ext): string {
    if ($type === 'graphic') {
        return 'fa-file-image';
    }
    return $ext === 'pdf' ? 'fa-file-pdf' : ($ext === 'docx' ? 'fa-file-word' : 'fa-file-lines');
};
$kpAboutLengths = [['one', 'One line'], ['short', 'Short'], ['long', 'Long']];
// Print Studio links for documents made from a template (team viewers only): ItemId => route.
$kpCustomize = is_array($kpKit['Customize'] ?? null) ? $kpKit['Customize'] : [];
$kpCustomizeLabel = (int) ($kpScope['park_id'] ?? 0) > 0 ? 'Customize this for your park' : 'Make your own copy';
/** "From {scope}" for an item that comes from an ancestor; '' for the scope's own. */
$kpFromTag = static function (array $row) use ($kpStr, $kpH): string {
    $from = $kpStr($row['From'] ?? '');
    return $from === '' ? '' : '<span class="impp-kind impp-from">From ' . $kpH($from) . '</span>';
};
$kpCopyN = 0;

$impPublicName = $kpName;
$impPublicSubtitle = 'Press kit';
$impPublicMark = $kpStr($kpKit['HeraldryUrl'] ?? '') !== '' ? $kpRoot($kpStr($kpKit['HeraldryUrl'])) : '';
$impPublicAccent = $kpStr($kpKit['Accent'] ?? '');
$impPublicNoindex = false;
$impPublicCss = ['revised-frontend/style/imp-press-public.css'];
include __DIR__ . '/Imp_public_head.tpl';
?>
    <div class="impp-public imp-public-body" id="impp-kit" data-impp-fonts="<?= $kpH(HTTP_TEMPLATE . 'revised-frontend/style/fonts/') ?>">
        <p class="impp-status rp-sr-only" id="impp-status" role="status" aria-live="polite"></p>

        <?php if ($kpOne !== ''): ?>
            <section class="impp-sec impp-oneliner" id="press-oneliner" aria-label="In one line">
                <p class="impp-lede"><?= $kpH($kpOne) ?></p>
            </section>
        <?php endif; ?>

        <?php if ($kpContact !== null):
            $kpCEmail = $kpStr($kpContact['Email'] ?? '');
            $kpCPhone = $kpStr($kpContact['Phone'] ?? '');
            $kpCTel = (string) preg_replace('/[^0-9+]/', '', $kpCPhone);
            $kpCReply = $kpStr($kpContact['Reply'] ?? '');
            ?>
            <section class="impp-sec impp-contact" id="press-contact" aria-labelledby="press-contact-h">
                <h2 class="impp-h" id="press-contact-h"><i class="fas fa-address-card" aria-hidden="true"></i>Media contact</h2>
                <div class="impp-card">
                    <?php if ($kpStr($kpContact['Name'] ?? '') !== ''): ?>
                        <p class="impp-contact-name"><?= $kpH($kpContact['Name']) ?></p>
                    <?php endif; ?>
                    <ul class="impp-contact-ways">
                        <?php if ($kpCEmail !== ''): ?>
                            <li><a class="impp-link-btn" href="mailto:<?= $kpH($kpCEmail) ?>"><i class="fas fa-envelope" aria-hidden="true"></i><?= $kpH($kpCEmail) ?></a></li>
                        <?php endif; ?>
                        <?php if ($kpCTel !== ''): ?>
                            <li><a class="impp-link-btn" href="tel:<?= $kpH($kpCTel) ?>"><i class="fas fa-phone" aria-hidden="true"></i><?= $kpH($kpCPhone) ?></a></li>
                        <?php endif; ?>
                    </ul>
                    <?php if ($kpCReply !== ''): ?>
                        <p class="impp-muted"><?= $kpH($kpCReply) ?></p>
                    <?php endif; ?>
                </div>
            </section>
        <?php endif; ?>

        <?php if ($kpDays !== [] || $kpLinks !== []): ?>
            <section class="impp-sec impp-visit" id="press-visit" aria-labelledby="press-visit-h">
                <h2 class="impp-h" id="press-visit-h"><i class="fas fa-location-dot" aria-hidden="true"></i><?= $kpDays !== [] ? 'Visit us' : 'Find us' ?></h2>
                <div class="impp-card">
                    <?php if ($kpDays !== []): ?>
                        <ul class="impp-visit-days">
                            <?php foreach ($kpDays as $kpDay): ?>
                                <li>
                                    <strong><?= $kpH($kpDay['When'] ?? '') ?></strong>
                                    <span class="impp-visit-what"><?= $kpH($kpDay['What'] ?? '') ?><?= !empty($kpDay['Online']) ? ', online' : '' ?></span>
                                    <?php if ($kpStr($kpDay['Place'] ?? '') !== ''): ?>
                                        <span class="impp-visit-place"><?= $kpH($kpDay['Place']) ?> <a href="<?= $kpH($kpDay['MapUrl'] ?? '') ?>" target="_blank" rel="noopener" aria-label="<?= $kpH('Map of ' . $kpStr($kpDay['Place'])) ?>">Map</a></span>
                                    <?php endif; ?>
                                </li>
                            <?php endforeach; ?>
                        </ul>
                    <?php endif; ?>
                    <?php if ($kpLinks !== []): ?>
                        <ul class="impp-contact-ways impp-visit-links">
                            <?php foreach ($kpLinks as $kpLink): ?>
                                <li><a class="impp-link-btn" href="<?= $kpH($kpLink['Url'] ?? '') ?>" rel="noopener"><?= $kpH(($kpStr($kpLink['Label'] ?? '') !== 'ORK' && $kpStr($kpLink['Label'] ?? '') !== $kpStr($kpLink['Text'] ?? '') ? $kpStr($kpLink['Label'] ?? '') . ': ' : '') . $kpStr($kpLink['Text'] ?? '')) ?></a></li>
                            <?php endforeach; ?>
                        </ul>
                    <?php endif; ?>
                </div>
            </section>
        <?php endif; ?>

        <?php if ($kpNews !== []): ?>
            <section class="impp-sec impp-news" id="press-news" aria-labelledby="press-news-h">
                <h2 class="impp-h" id="press-news-h"><i class="fas fa-newspaper" aria-hidden="true"></i>News</h2>
                <ul class="impp-news-list">
                    <?php foreach ($kpNews as $kpN):
                        $kpNType = $kpStr($kpN['Type'] ?? '');
                        $kpNDate = $kpDate($kpN['Date'] ?? '');
                        ?>
                        <li class="impp-news-item">
                            <p class="impp-meta">
                                <span class="impp-kind"><?= $kpH($kpTypeLabel[$kpNType] ?? 'News') ?></span>
                                <?php if ($kpNDate !== ''): ?><span aria-hidden="true"> · </span><time datetime="<?= $kpH(substr($kpStr($kpN['Date'] ?? ''), 0, 10)) ?>"><?= $kpH($kpNDate) ?></time><?php endif; ?>
                                <?php if ($kpFromTag($kpN) !== ''): ?><span aria-hidden="true"> · </span><?= $kpFromTag($kpN) ?><?php endif; ?>
                            </p>
                            <h3 class="impp-news-title"><a href="<?= $kpH($kpUrl($kpStr($kpN['Url'] ?? ''))) ?>"><?= $kpH($kpN['Title'] ?? '') ?></a></h3>
                            <?php if ($kpStr($kpN['Summary'] ?? '') !== ''): ?>
                                <p class="impp-summary"><?= $kpH($kpN['Summary']) ?></p>
                            <?php endif; ?>
                        </li>
                    <?php endforeach; ?>
                </ul>
            </section>
        <?php endif; ?>

        <?php if ($kpAbout !== []): ?>
            <section class="impp-sec impp-about" id="press-about" aria-labelledby="press-about-h">
                <h2 class="impp-h" id="press-about-h"><i class="fas fa-circle-info" aria-hidden="true"></i>About</h2>
                <?php foreach ($kpAbout as $kpA):
                    $kpAFrom = $kpFrom($kpStr($kpA['from'] ?? ''));
                    ?>
                    <div class="impp-card impp-about-block">
                        <h3 class="impp-sub"><?= $kpH($kpAFrom !== '' ? 'About ' . $kpAFrom : 'About') ?></h3>
                        <?php foreach ($kpAboutLengths as [$kpLen, $kpLenLabel]):
                            $kpText = $kpStr($kpA[$kpLen] ?? '');
                            if ($kpText === '') {
                                continue;
                            }
                            $kpCopyN++;
                            $kpCopyId = 'impp-copy-' . $kpCopyN;
                            ?>
                            <div class="impp-about-len">
                                <div class="impp-about-head">
                                    <span class="impp-kind"><?= $kpH($kpLenLabel) ?></span>
                                    <button type="button" class="impp-btn impp-btn-quiet" data-impp-copy="#<?= $kpH($kpCopyId) ?>" aria-label="<?= $kpH('Copy text: ' . ($kpAFrom !== '' ? 'About ' . $kpAFrom : 'About') . ', ' . strtolower($kpLenLabel)) ?>"><i class="fas fa-copy" aria-hidden="true"></i><span>Copy text</span></button>
                                </div>
                                <div class="impp-prose"><?= $kpParas($kpText) ?></div>
                                <textarea class="impp-copy-src" id="<?= $kpH($kpCopyId) ?>" hidden readonly tabindex="-1" aria-hidden="true"><?= $kpH($kpText) ?></textarea>
                            </div>
                        <?php endforeach; ?>
                    </div>
                <?php endforeach; ?>
            </section>
        <?php endif; ?>

        <?php if ($kpFacts !== null):
            $kpF = is_array($kpFacts['Facts'] ?? null) ? $kpFacts['Facts'] : null;
            $kpFLines = $kpF !== null ? $kpList($kpF['Lines'] ?? []) : [];
            $kpFAsOf = $kpF !== null ? $kpDate($kpF['AsOf'] ?? '') : '';
            $kpFParas = is_array($kpFacts['Paragraphs'] ?? null) ? array_values(array_filter(array_map($kpStr, $kpFacts['Paragraphs']), static fn ($p) => $p !== '')) : [];
            ?>
            <section class="impp-sec impp-facts" id="press-facts" aria-labelledby="press-facts-h">
                <h2 class="impp-h" id="press-facts-h"><i class="fas fa-list-check" aria-hidden="true"></i>Fact sheet</h2>
                <div class="impp-card">
                    <?php if ($kpFromTag($kpFacts) !== ''): ?>
                        <p class="impp-meta"><?= $kpFromTag($kpFacts) ?></p>
                    <?php endif; ?>
                    <?php if (!in_array($kpStr($kpFacts['Summary'] ?? ''), ['', $kpStr($kpFacts['Title'] ?? '')], true)): ?>
                        <p class="impp-summary"><?= $kpH($kpFacts['Summary']) ?></p>
                    <?php endif; ?>
                    <?php if ($kpFLines !== []): ?>
                        <ul class="impp-fact-lines">
                            <?php foreach ($kpFLines as $kpL): ?>
                                <?php if ($kpStr($kpL['text'] ?? '') !== ''): ?>
                                    <li><?= $kpH($kpL['text']) ?></li>
                                <?php endif; ?>
                            <?php endforeach; ?>
                        </ul>
                        <?php if ($kpFAsOf !== ''): ?><p class="impp-muted">From the ORK, as of <?= $kpH($kpFAsOf) ?>.</p><?php endif; ?>
                    <?php endif; ?>
                    <?php foreach (array_slice($kpFParas, 0, 2) as $kpP): ?>
                        <p class="impp-para"><?= nl2br($kpH($kpP)) ?></p>
                    <?php endforeach; ?>
                    <?php if (count($kpFParas) > 2): ?>
                        <p class="impp-more"><a href="<?= $kpH($kpUrl($kpStr($kpFacts['Url'] ?? ''))) ?>">Read the full fact sheet <i class="fas fa-arrow-right" aria-hidden="true"></i></a></p>
                    <?php endif; ?>
                </div>
            </section>
        <?php endif; ?>

        <?php if ($kpPhotos !== []): ?>
            <section class="impp-sec impp-photos" id="press-photos" aria-labelledby="press-photos-h">
                <h2 class="impp-h" id="press-photos-h"><i class="fas fa-camera" aria-hidden="true"></i>Press photos</h2>
                <ul class="impp-photo-grid">
                    <?php foreach ($kpPhotos as $kpPh):
                        $kpCredit = $kpStr($kpPh['CreditLine'] ?? '');
                        if ($kpCredit === '' && $kpStr($kpPh['Credit'] ?? '') !== '') {
                            $kpCredit = 'Photo: ' . $kpStr($kpPh['Credit']);
                        }
                        $kpReq = !empty($kpPh['CreditRequired']) && $kpCredit !== '';
                        $kpCaption = $kpStr($kpPh['Caption'] ?? '');
                        $kpTitle = $kpStr($kpPh['Title'] ?? '') !== '' ? $kpStr($kpPh['Title']) : ($kpCaption !== '' ? $kpCaption : 'Press photo');
                        $kpHi = is_array($kpPh['Hires'] ?? null) ? $kpPh['Hires'] : [];
                        [$kpOutW, $kpOutH] = $kpCreditSize((int) ($kpHi['W'] ?? 0), (int) ($kpHi['H'] ?? 0));
                        ?>
                        <li class="impp-photo">
                            <figure class="impp-photo-fig">
                                <span class="impp-thumb"><img src="<?= $kpH($kpUrl($kpStr($kpPh['Thumb'] ?? ''))) ?>" alt="<?= $kpH($kpCaption !== '' ? $kpCaption : $kpTitle) ?>" loading="lazy" decoding="async"></span>
                                <?php if ($kpCaption !== ''): ?>
                                    <figcaption class="impp-caption"><?= $kpH($kpCaption) ?></figcaption>
                                <?php endif; ?>
                            </figure>
                            <div class="impp-photo-dl">
                                <?php if ($kpFromTag($kpPh) !== ''): ?>
                                    <p class="impp-meta"><?= $kpFromTag($kpPh) ?></p>
                                <?php endif; ?>
                                <?php if ($kpReq): ?>
                                    <p class="impp-credit"><?= $kpH($kpCredit) ?></p>
                                <?php elseif ($kpCredit !== ''): ?>
                                    <p class="impp-credit-opt">Credit not required. If you credit: <?= $kpH($kpCredit) ?></p>
                                <?php endif; ?>
                                <?php if ($kpCredit !== '' && $kpStr($kpHi['Url'] ?? '') !== ''): ?>
                                    <button type="button" class="impp-btn<?= $kpReq ? ' impp-btn-primary' : '' ?>" data-impp-credit-src="<?= $kpH($kpRoot($kpStr($kpHi['Url']))) ?>" data-impp-credit="<?= $kpH($kpCredit) ?>" data-impp-name="<?= $kpH($kpTitle) ?>" data-impp-out-w="<?= $kpOutW ?>" data-impp-out-h="<?= $kpOutH ?>" data-impp-full-w="<?= (int) ($kpHi['W'] ?? 0) ?>" data-impp-full-h="<?= (int) ($kpHi['H'] ?? 0) ?>" aria-label="<?= $kpH('Download ' . $kpTitle . ' with the credit on the image') ?>"><i class="fas fa-download" aria-hidden="true"></i><span>Download with credit on it</span><?php if ($kpOutW > 0): ?><span class="impp-dim"> · <?= $kpOutW . '×' . $kpOutH ?></span><?php endif; ?></button>
                                <?php endif; ?>
                                <a class="impp-btn<?= $kpReq ? '' : ' impp-btn-primary' ?>" href="<?= $kpH($kpUrl($kpStr($kpHi['Url'] ?? ''))) ?>" download aria-label="<?= $kpH('Download ' . $kpTitle . ', full size' . ($kpDim($kpHi) !== '' ? ' ' . $kpDim($kpHi) : '')) ?>"><i class="fas fa-download" aria-hidden="true"></i><span>Download full size</span><?php if ($kpDim($kpHi) !== ''): ?><span class="impp-dim"> · <?= $kpH($kpDim($kpHi)) ?></span><?php endif; ?></a>
                            </div>
                        </li>
                    <?php endforeach; ?>
                </ul>
            </section>
        <?php endif; ?>

        <?php if ($kpLogos !== [] || $kpBrand !== null): ?>
            <section class="impp-sec impp-logos" id="press-logos" aria-labelledby="press-logos-h">
                <h2 class="impp-h" id="press-logos-h"><i class="fas fa-shield-halved" aria-hidden="true"></i>Logos</h2>
                <?php if ($kpLogos !== []): ?>
                    <ul class="impp-logo-list">
                        <?php foreach ($kpLogos as $kpLg):
                            $kpLgName = $kpStr($kpLg['Name'] ?? '') !== '' ? $kpStr($kpLg['Name']) : 'Logo';
                            $kpLgFrom = $kpFrom($kpStr($kpLg['From'] ?? ''));
                            $kpVars = $kpList($kpLg['Variants'] ?? []);
                            $kpPreview = isset($kpVars[0]) ? $kpStr($kpVars[0]['Url'] ?? '') : '';
                            ?>
                            <li class="impp-card impp-logo">
                                <?php if ($kpPreview !== ''): ?>
                                    <span class="impp-logo-tile"><img src="<?= $kpH($kpUrl($kpPreview)) ?>" alt="<?= $kpH($kpLgName) ?>" loading="lazy" decoding="async"></span>
                                <?php endif; ?>
                                <div class="impp-logo-body">
                                    <h3 class="impp-sub"><?= $kpH($kpLgName) ?></h3>
                                    <?php if ($kpLgFrom !== '' && $kpLgFrom !== $kpName): ?><p class="impp-muted"><?= $kpH($kpLgFrom) ?></p><?php endif; ?>
                                    <div class="impp-actions">
                                        <?php foreach ($kpVars as $kpVr):
                                            $kpVrLabel = $kpStr($kpVr['Label'] ?? '');
                                            $kpVrFmt = strtoupper($kpStr($kpVr['Ext'] ?? ''))
                                                . ((int) ($kpVr['W'] ?? 0) > 0 ? ' · ' . (int) $kpVr['W'] . '×' . (int) ($kpVr['H'] ?? 0) : '');
                                            ?>
                                            <a class="impp-btn" href="<?= $kpH($kpUrl($kpStr($kpVr['Url'] ?? ''))) ?>" download aria-label="<?= $kpH('Download ' . $kpLgName . ($kpVrLabel !== '' ? ', ' . $kpVrLabel : '') . ', ' . $kpVrFmt) ?>"><i class="fas fa-download" aria-hidden="true"></i><span><?= $kpH($kpVrLabel !== '' ? $kpVrLabel : 'Download') ?></span><span class="impp-dim"> · <?= $kpH($kpVrFmt) ?></span></a>
                                        <?php endforeach; ?>
                                    </div>
                                </div>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                <?php endif; ?>
                <?php if ($kpUsage !== []): ?>
                    <div class="impp-card impp-usage">
                        <h3 class="impp-sub">Usage notes</h3>
                        <ul>
                            <?php foreach ($kpUsage as $kpU): ?>
                                <li><?= $kpH($kpU) ?></li>
                            <?php endforeach; ?>
                        </ul>
                    </div>
                <?php endif; ?>
                <?php if ($kpBrand !== null): ?>
                    <div class="impp-card impp-brand-item">
                        <div class="impp-brand-head">
                            <h3 class="impp-sub">Brand sheet and logo pack</h3>
                            <?php if ($kpBrandUpdated !== ''): ?><p class="impp-muted">Updated <?= $kpH($kpBrandUpdated) ?></p><?php endif; ?>
                        </div>
                        <p class="impp-summary">Our colors, fonts and logos on one page, and every logo in one zip.</p>
                        <div class="impp-actions">
                            <button type="button" class="impp-btn impp-btn-primary" id="impp-brand-sheet"><i class="fas fa-file-pdf" aria-hidden="true"></i><span>Download brand sheet (PDF)</span></button>
                            <button type="button" class="impp-btn" id="impp-brand-logos"><i class="fas fa-file-zipper" aria-hidden="true"></i><span>Download logos (zip)</span></button>
                            <?php if ($kpBrandRoute !== ''): ?>
                                <a class="impp-btn impp-btn-quiet" href="<?= $kpH($kpUrl($kpBrandRoute)) ?>"><i class="fas fa-palette" aria-hidden="true"></i><span>Brand guide</span></a>
                            <?php endif; ?>
                        </div>
                    </div>
                <?php elseif ($kpBrandRoute !== ''): ?>
                    <p class="impp-more"><a href="<?= $kpH($kpUrl($kpBrandRoute)) ?>"><i class="fas fa-palette" aria-hidden="true"></i> Brand guide</a></p>
                <?php endif; ?>
            </section>
        <?php endif; ?>

        <?php if ($kpDocs !== []): ?>
            <section class="impp-sec impp-docs" id="press-documents" aria-labelledby="press-documents-h">
                <h2 class="impp-h" id="press-documents-h"><i class="fas fa-folder-open" aria-hidden="true"></i>Documents and graphics</h2>
                <ul class="impp-doc-list">
                    <?php foreach ($kpDocs as $kpD):
                        $kpDExt = strtolower($kpStr($kpD['Ext'] ?? ''));
                        $kpDTitle = $kpStr($kpD['Title'] ?? '') !== '' ? $kpStr($kpD['Title']) : 'Download';
                        $kpDFmt = implode(' · ', array_filter([
                            strtoupper($kpDExt),
                            (int) ($kpD['Bytes'] ?? 0) > 0 ? $kpBytes($kpD['Bytes']) : '',
                            $kpDate($kpD['Updated'] ?? '') !== '' ? 'Updated ' . $kpDate($kpD['Updated']) : '',
                        ], static fn ($s) => $s !== ''));
                        ?>
                        <li class="impp-card impp-doc">
                            <i class="fas <?= $kpH($kpDocIcon($kpStr($kpD['Type'] ?? ''), $kpDExt)) ?> impp-doc-icon" aria-hidden="true"></i>
                            <div class="impp-doc-body">
                                <h3 class="impp-sub"><a href="<?= $kpH($kpUrl($kpStr($kpD['Url'] ?? ''))) ?>" download aria-label="<?= $kpH($kpDTitle . ($kpStr($kpD['Summary'] ?? '') !== '' ? ': ' . $kpStr($kpD['Summary']) : '') . ', ' . strtoupper($kpDExt)) ?>"><?= $kpH($kpDTitle) ?></a></h3>
                                <?php if ($kpStr($kpD['Summary'] ?? '') !== ''): ?><p class="impp-summary"><?= $kpH($kpD['Summary']) ?></p><?php endif; ?>
                                <p class="impp-muted"><?= $kpH($kpDFmt) ?></p>
                                <?php if ($kpFromTag($kpD) !== ''): ?><p class="impp-meta"><?= $kpFromTag($kpD) ?></p><?php endif; ?>
                                <?php $kpCust = $kpStr($kpCustomize[(int) ($kpD['ItemId'] ?? 0)] ?? ''); ?>
                                <?php if ($kpCust !== ''): ?>
                                    <a class="impp-btn impp-btn-quiet" href="<?= $kpH($kpUrl($kpCust)) ?>" aria-label="<?= $kpH($kpCustomizeLabel . ': ' . $kpDTitle . ', in Print Studio') ?>"><i class="fas fa-pen-ruler" aria-hidden="true"></i><span><?= $kpH($kpCustomizeLabel) ?></span></a>
                                <?php endif; ?>
                            </div>
                        </li>
                    <?php endforeach; ?>
                </ul>
            </section>
        <?php endif; ?>

        <footer class="impp-foot">
            <p>Photos may be used for coverage of <?= $kpH($kpName) ?> under the <a href="<?= $kpH($kpUrl($kpPressUse)) ?>">Press Use terms</a>; a photo marked “Photo: …” must run with that credit. Logos may be used as described in the usage notes.</p>
            <p class="impp-removal"><strong>Ask for a photo to be removed:</strong>
                <?php if ($kpTakedown !== ''): ?><a href="mailto:<?= $kpH($kpTakedown) ?>"><?= $kpH($kpTakedown) ?></a><?php else: ?><a href="<?= $kpH($kpUrl('Imp/release#9-removal')) ?>">see section 9 of the Amtgard Media Release</a><?php endif; ?></p>
            <p><a href="<?= $kpH($kpUrl($kpPressUse)) ?>"><i class="fas fa-scale-balanced" aria-hidden="true"></i> Press use terms</a></p>
            <?php if ($kpLogos === [] && $kpBrand === null && $kpBrandRoute !== ''): /* no Logos section to carry it */ ?>
                <p class="impp-foot-brand"><a href="<?= $kpH($kpUrl($kpBrandRoute)) ?>"><i class="fas fa-palette" aria-hidden="true"></i> Brand guide</a></p>
            <?php endif; ?>
        </footer>
    </div>
</div><?php /* .imp-public, opened in Imp_public_head.tpl */ ?>

<script>window.ImpPressBrand = <?= (json_encode($kpBrand, $kpFlags) ?: 'null') ?>;</script>
<script>window.ImpPressBrandQr = <?= (json_encode($kpQr, $kpFlags) ?: 'null') ?>;</script>
<script src="<?= $kpH($kpJs('imp/imp-core.js')) ?>"></script>
<script src="<?= $kpH($kpJs('imp/imp-press-core.js')) ?>"></script>
<?php if ($kpBrand !== null): ?>
<script src="<?= $kpH($kpJs('imp/imp-fonts.js')) ?>"></script>
<script src="<?= $kpH($kpJs('imp/imp-brand-core.js')) ?>"></script>
<script src="<?= $kpH($kpJs('imp/imp-pdf.js')) ?>"></script>
<script src="<?= $kpH($kpJs('imp/imp-brand-sheet.js')) ?>"></script>
<script src="<?= $kpH($kpJs('imp/imp-brand-kit.js')) ?>"></script>
<?php endif; ?>
<script src="<?= $kpH($kpJs('imp/imp-press-public.js')) ?>"></script>
