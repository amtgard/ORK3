<?php
/**
 * IMP queues (Controller_Imp::queues, managers): photos players donated here
 * ($Donations, as cards: a photo is judged by looking), share requests waiting at
 * this scope ([k,0] and Amtgard only; $Shares is null on parks) and the
 * takedown reports filed against photos this scope owns or holds by share.
 *
 * imp-admin.js draws both DataTables from window.ImpConfig and keeps them
 * current through ImpAjax/queue after every decision. &share= / &report= /
 * &donation= (ImpConfig.focusShare / focusReport / focusDonation) bring that row into view and focus.
 * $OtherApprovals (Needs-you items from the other Marketing modules) lists
 * under the two tables with a Review link to each item's own page.
 */
include __DIR__ . '/Imp_header.tpl';

$impH  = static fn ($s): string => htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
$impJs = static fn (string $rel): string => HTTP_TEMPLATE . 'revised-frontend/script/' . $rel
    . '?v=' . filemtime(DIR_TEMPLATE . 'revised-frontend/script/' . $rel);

$qName     = (string) $ImpScope['name'];
$qIsPark   = (int) $ImpScope['park_id'] > 0;
$qIsAmtgard = (int) $ImpScope['kingdom_id'] === 0 && !$qIsPark;
$qShares   = is_array($Shares ?? null) ? array_values($Shares) : null;
$qTakedowns = is_array($Takedowns ?? null) ? array_values($Takedowns) : [];
$qDonations = is_array($Donations ?? null) ? array_values($Donations) : [];
$qOther    = is_array($OtherApprovals ?? null) ? array_values($OtherApprovals) : [];
/** A positive id from the query string, else 0. */
$qFocus    = static function (string $name): int {
    $v = $_GET[$name] ?? '';
    return is_scalar($v) ? max(0, (int) $v) : 0;
};

if ($qIsAmtgard) {
    $qShareLede = 'Kingdoms ask to share a photo with all of Amtgard. Approving lets every kingdom and park use it.';
} else {
    $qShareLede = 'Parks ask to share a photo with ' . $qName . '. Approving lets every park in ' . $qName . ' use it.';
}
if ($qIsAmtgard) {
    $qReportLede = 'Reports on every photo, from every kingdom and park, come here.';
} elseif ($qIsPark) {
    $qReportLede = 'Reports on photos that ' . $qName . ' uploaded come here. Reports on your kingdom’s or Amtgard’s photos go to their officers.';
} else {
    $qReportLede = 'Reports on photos that ' . $qName . ' uploaded or agreed to share come here. A park’s own photos go to that park’s officers, and photos owned by Amtgard to Amtgard’s officers.';
}

$impConfig = [
    'page'      => 'queues',
    'uir'       => UIR,
    'csrf'      => (string) ($ImpCsrf ?? ''),
    'scope'     => (string) $ImpScope['token'],
    'scopeName' => $qName,
    'isAmtgard' => $qIsAmtgard,
    'isPark'    => $qIsPark,
    'libraryUrl' => UIR . 'Imp/index/' . $ImpScope['token'],
    'shares'    => $qShares,
    'takedowns' => $qTakedowns,
    'donations' => $qDonations,
    'declineReasons' => (object) (is_array($DeclineReasons ?? null) ? $DeclineReasons : []),
    'otherCount' => count($qOther),
    'focusShare' => $qFocus('share'),
    'focusReport' => $qFocus('report'),
    'focusDonation' => $qFocus('donation'),
];
?>
<link rel="stylesheet" href="https://cdn.datatables.net/1.13.8/css/jquery.dataTables.min.css">

    <div class="imp-admin">
        <p class="imp-lede">
            What needs a decision for <strong><?= $impH($qName) ?></strong>.
            Your name is kept with each decision.
        </p>
        <div class="imp-msg imp-msg-error" id="imp-q-error" role="alert" hidden></div>

        <section class="imp-section" aria-labelledby="imp-donations-title">
            <div class="imp-section-head">
                <h2 id="imp-donations-title">Donated photos <span class="imp-count-pill" id="imp-donations-n"><?= count($qDonations) ?></span></h2>
                <p>Players offered these to <?= $impH($qName) ?>. Accepting puts a photo in the library for you<?= $qIsPark ? '' : ' and every group below' ?> to use. Check that everyone in it is an adult.
                    <button type="button" class="imp-btn imp-btn-link" id="imp-donate-copy" data-url="<?= $impH(UIR . 'Imp/donate/' . $ImpScope['token']) ?>">Copy the link players use</button></p>
            </div>
            <div class="imp-msg imp-msg-ok imp-section-msg" id="imp-donations-msg" role="status" hidden></div>
            <div class="rp-table-area imp-donations" id="imp-donations"></div>
        </section>

        <?php if ($qShares !== null): ?>
            <section class="imp-section" aria-labelledby="imp-shares-title">
                <div class="imp-section-head">
                    <h2 id="imp-shares-title">Requests to share a photo with more groups <span class="imp-count-pill" id="imp-shares-n"><?= count($qShares) ?></span></h2>
                    <p><?= $impH($qShareLede) ?> Rejecting sends your reason to the uploader.</p>
                </div>
                <div class="imp-msg imp-msg-ok imp-section-msg" id="imp-shares-msg" role="status" hidden></div>
                <div class="rp-table-area imp-table-area">
                    <div class="imp-bulkbar" id="imp-shares-bulk" hidden>
                        <label class="imp-check"><input type="checkbox" id="imp-shares-all"><span>Select all on this page</span></label>
                        <button type="button" class="imp-btn imp-btn-primary" id="imp-shares-approve" disabled>Approve selected</button>
                    </div>
                    <table class="imp-dt" id="imp-shares" style="width:100%">
                        <thead>
                            <tr>
                                <th class="imp-col-pick"><span class="rp-sr-only">Select</span></th>
                                <th class="imp-col-photo">Photo</th>
                                <th class="imp-col-from">From</th>
                                <th class="imp-col-when">Requested</th>
                                <th class="imp-col-credit">Credit</th>
                                <th class="imp-col-actions"><span class="rp-sr-only">Decision</span></th>
                            </tr>
                        </thead>
                        <tbody></tbody>
                    </table>
                </div>
            </section>
        <?php else: ?>
            <p class="imp-note">
                <i class="fas fa-circle-info" aria-hidden="true"></i>
                <span>Requests to share photos from <?= $impH($qName) ?> go to your kingdom’s officers.</span>
            </p>
        <?php endif; ?>

        <section class="imp-section" aria-labelledby="imp-reports-title">
            <div class="imp-section-head">
                <h2 id="imp-reports-title">Reported photos <span class="imp-count-pill" id="imp-reports-n"><?= count($qTakedowns) ?></span></h2>
                <p><?= $impH($qReportLede) ?></p>
            </div>
            <div class="imp-msg imp-msg-ok imp-section-msg" id="imp-reports-msg" role="status" hidden></div>
            <div class="rp-table-area imp-table-area">
                <table class="imp-dt" id="imp-reports" style="width:100%">
                    <thead>
                        <tr>
                            <th class="imp-col-photo">Photo</th>
                            <th class="imp-col-reason">Reason</th>
                            <th class="imp-col-details">Details</th>
                            <th class="imp-col-when">Reported</th>
                            <th class="imp-col-actions"><span class="rp-sr-only">Decision</span></th>
                        </tr>
                    </thead>
                    <tbody></tbody>
                </table>
            </div>
        </section>

        <?php if ($qOther !== []): ?>
            <section class="imp-section" aria-labelledby="imp-other-title">
                <div class="imp-section-head">
                    <h2 id="imp-other-title">Other approvals <span class="imp-count-pill"><?= count($qOther) ?></span></h2>
                    <p>Waiting in the other Marketing tools. Each opens where you decide it.</p>
                </div>
                <?php /* The report-list layout: what + Review on one line, who and how long underneath. */ ?>
                <ul class="imp-report-list imp-other-list">
                    <?php foreach ($qOther as $qItem): ?>
                        <?php
                        $qSub = [];
                        if ((string) ($qItem['Who'] ?? '') !== '') {
                            $qSub[] = 'from ' . $impH($qItem['Who']);
                        }
                        if ((string) ($qItem['Waited'] ?? '') !== '') {
                            $qSub[] = 'waiting ' . $impH($qItem['Waited']);
                        }
                        $qRoute = (string) ($qItem['Route'] ?? '');
                        ?>
                        <li>
                            <span class="imp-report-title"><?= $impH($qItem['What'] ?? '') ?></span>
                            <?php if ($qRoute !== ''): ?>
                                <a class="imp-btn imp-btn-secondary" href="<?= $impH(UIR . $qRoute) ?>">Review</a>
                            <?php endif; ?>
                            <?php if ($qSub !== []): ?>
                                <span class="imp-report-sub"><?= implode(' &middot; ', $qSub) ?></span>
                            <?php endif; ?>
                        </li>
                    <?php endforeach; ?>
                </ul>
            </section>
        <?php endif; ?>
    </div>
</div><?php /* .imp-root, opened in Imp_header.tpl */ ?>

<script>window.ImpConfig = <?= json_encode($impConfig, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE) ?>;</script>
<script src="<?= $impJs('revised.js') ?>"></script>
<script src="https://cdn.datatables.net/1.13.8/js/jquery.dataTables.min.js"></script>
<script src="<?= $impJs('imp/imp-api.js') ?>"></script>
<script src="<?= $impJs('imp/imp-admin.js') ?>"></script>
