<?php
/**
 * Players downloads (Controller_ImpPress::downloads; spec §5.6 S-MUST-11,
 * presskit-design §8.3): the scope's live documents and graphics at
 * audience Players or Public, for any signed-in player. Always noindex.
 *
 * Two frames, the same rows (Task 54):
 *   $ImpShell set        a viewer with a role at the scope: the Marketing
 *                        shell (Imp_header.tpl, the gate's shell data);
 *   $ImpPublicChrome     anyone else signed in: the public page chrome
 *                        (Imp_public_head.tpl), no IMP nav.
 *
 * Data: $Downloads, ImpPressPublic::downloads() (Scope, Items [{ItemId,
 * Type, Title, Summary, Ext, Bytes, Updated, Url, From}]). A DataTable
 * #impp-downloads (Title + description · File [type · size] · Updated ·
 * From, only when a file comes from another scope · Download button), the
 * title and the button link to ImpPress/file/{id}; empty: "Nothing to
 * download yet." (the team also sees what makes a file appear).
 */
$dlH = static fn ($s): string => htmlspecialchars(is_scalar($s) ? (string) $s : '', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$dlJs = static function (string $rel): string {
    $file = DIR_TEMPLATE . 'revised-frontend/script/' . $rel;
    return HTTP_TEMPLATE . 'revised-frontend/script/' . $rel . '?v=' . (is_file($file) ? filemtime($file) : 0);
};
$dlCss = static function (string $rel): string {
    $file = DIR_TEMPLATE . $rel;
    return HTTP_TEMPLATE . $rel . '?v=' . (is_file($file) ? filemtime($file) : 0);
};
$dlStr = static fn ($v): string => is_scalar($v) ? trim((string) $v) : '';
$dlDate = static function ($ymd): string {
    $s = is_scalar($ymd) ? substr((string) $ymd, 0, 10) : '';
    if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $s, $m) || !checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
        return '';
    }
    return date('F j, Y', (int) mktime(12, 0, 0, (int) $m[2], (int) $m[3], (int) $m[1]));
};
/** 1024-based, as ImpPressCore.formatBytes. */
$dlBytes = static function ($n): string {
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

$dl = is_array($Downloads ?? null) ? $Downloads : [];
$dlScope = is_array($dl['Scope'] ?? null) ? $dl['Scope'] : [];
$dlName = $dlStr($dlScope['name'] ?? '');
$dlItems = is_array($dl['Items'] ?? null) ? array_values(array_filter($dl['Items'], 'is_array')) : [];
$dlShell = is_array($ImpShell ?? null) && $ImpShell !== [];
$dlTypes = ['document' => 'Document', 'graphic' => 'Graphic'];

if ($dlShell) {
    include __DIR__ . '/Imp_header.tpl';
    ?>
<link rel="stylesheet" href="<?= $dlH($dlCss('revised-frontend/style/imp-press-public.css')) ?>">
    <?php
} else {
    $impPublicName = $dlName;
    $impPublicSubtitle = 'Downloads';
    $impPublicMark = '';
    $impPublicAccent = '';
    $impPublicNoindex = true;
    $impPublicCss = ['revised-frontend/style/imp-press-public.css'];
    include __DIR__ . '/Imp_public_head.tpl';
}
?>
<?php if ($dlItems !== []): ?>
<link rel="stylesheet" href="https://cdn.datatables.net/1.13.8/css/jquery.dataTables.min.css">
<?php endif; ?>
    <div class="impp-public impp-downloads<?= $dlShell ? ' impp-in-shell' : ' imp-public-body' ?>" id="impp-downloads-page">
        <div class="impp-dl-head">
            <h2 class="impp-h"><i class="fas fa-download" aria-hidden="true"></i>Downloads for players</h2>
            <p class="impp-muted">Documents and graphics <?= $dlH($dlName) ?> shares with its players.</p>
        </div>
        <?php if ($dlItems === []): ?>
            <p class="impp-empty">Nothing to download yet.</p>
            <?php if ($dlShell): ?>
                <p class="impp-muted">Publish a document or graphic to Players or Public and it shows here.<?php if ($dlStr($dlScope['token'] ?? '') !== ''): ?> <a href="<?= $dlH(UIR . 'ImpPress/index/' . $dlStr($dlScope['token'])) ?>">Go to the Press Kit</a><?php endif; ?></p>
            <?php endif; ?>
        <?php else:
            // The From column shows only when some file comes from another scope.
            $dlShowFrom = false;
            foreach ($dlItems as $dlI) {
                $dlF = $dlStr($dlI['From'] ?? '');
                if ($dlF !== '' && $dlF !== $dlName) {
                    $dlShowFrom = true;
                    break;
                }
            }
            ?>
            <div class="rp-table-area impp-dl-area">
                <table class="impp-dl-table" id="impp-downloads">
                    <thead>
                        <tr>
                            <th scope="col">Title</th>
                            <th scope="col">File</th>
                            <th scope="col">Updated</th>
                            <?php if ($dlShowFrom): ?><th scope="col">From</th><?php endif; ?>
                            <th scope="col" class="impp-dl-act"><span class="rp-sr-only">Download</span></th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($dlItems as $dlI):
                            $dlExt = strtoupper($dlStr($dlI['Ext'] ?? ''));
                            $dlTitle = $dlStr($dlI['Title'] ?? '') !== '' ? $dlStr($dlI['Title']) : 'Download';
                            $dlUpd = $dlStr($dlI['Updated'] ?? '');
                            $dlFrom = $dlStr($dlI['From'] ?? '');
                            $dlUrl = UIR . $dlStr($dlI['Url'] ?? '');
                            $dlKind = $dlExt !== '' ? $dlExt : ($dlTypes[$dlStr($dlI['Type'] ?? '')] ?? 'File');
                            ?>
                            <tr>
                                <td data-label="Title">
                                    <a href="<?= $dlH($dlUrl) ?>" download aria-label="<?= $dlH($dlTitle . ($dlStr($dlI['Summary'] ?? '') !== '' ? ': ' . $dlStr($dlI['Summary']) : '') . ($dlExt !== '' ? ', ' . $dlExt : '')) ?>"><?= $dlH($dlTitle) ?></a>
                                    <?php if ($dlStr($dlI['Summary'] ?? '') !== ''): ?><div class="impp-muted"><?= $dlH($dlI['Summary']) ?></div><?php endif; ?>
                                </td>
                                <td data-label="File" data-order="<?= (int) ($dlI['Bytes'] ?? 0) ?>"><?= $dlH($dlKind . ' · ' . $dlBytes($dlI['Bytes'] ?? 0)) ?></td>
                                <td data-label="Updated" data-order="<?= $dlH($dlUpd) ?>"><?= $dlH($dlDate($dlUpd)) ?></td>
                                <?php if ($dlShowFrom): ?><td data-label="From"><?= $dlH($dlFrom !== '' ? $dlFrom : $dlName) ?></td><?php endif; ?>
                                <td class="impp-dl-act" data-label="Download">
                                    <a class="impp-btn impp-btn-primary" href="<?= $dlH($dlUrl) ?>" download aria-label="<?= $dlH('Download ' . $dlTitle) ?>"><i class="fas fa-download" aria-hidden="true"></i><span>Download</span></a>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </div><?php /* .impp-public */ ?>
</div><?php /* .rp-root, opened in Imp_header.tpl or Imp_public_head.tpl */ ?>

<?php if ($dlItems !== []): ?>
<script src="https://cdn.datatables.net/1.13.8/js/jquery.dataTables.min.js"></script>
<?php endif; ?>
<script src="<?= $dlH($dlJs('imp/imp-press-public.js')) ?>"></script>
