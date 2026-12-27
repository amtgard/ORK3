<?php
/**
 * My photos (Controller_Imp::myphotos): any signed-in player's own side of the
 * photo library. $Donated (ImpDonation::mine()), $TaggedIn (ImpPhotoPlayer::
 * mine()), $Reports (ImpTakedown::mine()), $OptedOut, $CanDonate; &sent=N after
 * a donation. imp-myphotos.js takes a photo back, takes the player's name off,
 * asks for a takedown and flips the tagging switch.
 */
$impH = static fn ($s): string => htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
$impJs = static fn (string $rel): string => HTTP_TEMPLATE . 'revised-frontend/script/' . $rel
    . '?v=' . filemtime(DIR_TEMPLATE . 'revised-frontend/script/' . $rel);
$mpDay = static fn (string $at): string => date('M j, Y', (int) strtotime($at));
$mpCan = !empty($CanDonate);
$mpDonated = is_array($Donated ?? null) ? $Donated : [];
$mpTagged = is_array($TaggedIn ?? null) ? $TaggedIn : [];
$mpReports = is_array($Reports ?? null) ? $Reports : [];
$mpSent = is_scalar($_GET['sent'] ?? null) ? min(999, max(0, (int) $_GET['sent'])) : 0;
$mpStates = [
    'waiting'  => ['Waiting for the team', 'imp-badge-wait'],
    'library'  => ['In the library', 'imp-badge-ok'],
    'review'   => ['Hidden while officers check it', 'imp-badge-wait'],
    'declined' => ['Not used', 'imp-badge-no'],
    'down'     => ['Removed', 'imp-badge-no'],
];
$mpOutcomes = ['open' => 'Officers are checking it', 'removed' => 'Removed', 'reinstated' => 'Kept'];

$impPlainIcon = 'fa-images';
$impPlainTitle = 'My photos';
$impPlainLede = 'Photos you shared, and photos you’re tagged in';
$impPlainActions = $mpCan ? '<a class="rp-btn-ghost" href="' . $impH(UIR . 'Imp/donate') . '"><i class="fas fa-camera" aria-hidden="true"></i> Share photos</a>' : '';
include __DIR__ . '/Imp_plain_head.tpl';

/** One photo card. $canSee: the player may still look at it. */
$mpCard = static function (array $ph, bool $canSee, string $badge, string $body, string $buttons) use ($impH): string {
    $id = (int) $ph['PhotoId'];
    $img = $canSee
        ? '<a class="imp-pcard-img" href="' . $impH(UIR . 'Imp/file/' . $id . '.display') . '" target="_blank" rel="noopener"><img loading="lazy" src="' . $impH(UIR . 'Imp/file/' . $id . '.thumb') . '" alt="' . $impH($ph['Title']) . '"></a>'
        : '<span class="imp-pcard-img is-gone"><i class="fas fa-image" aria-hidden="true"></i></span>';
    return '<li class="imp-pcard" data-id="' . $id . '" data-title="' . $impH($ph['Title']) . '">' . $img
        . '<div class="imp-pcard-body"><strong class="imp-pcard-title">' . $impH($ph['Title']) . '</strong>' . $badge . $body
        . ($buttons !== '' ? '<div class="imp-pcard-actions">' . $buttons . '</div>' : '')
        . '<div class="imp-pcard-slot"></div></div></li>';
};
$mpBtn = static fn (string $act, string $icon, string $label): string => '<button type="button" class="imp-btn imp-btn-quiet imp-btn-sm" data-act="' . $act
    . '"><i class="fas ' . $icon . '" aria-hidden="true"></i>' . $impH($label) . '</button>';
$impConfig = ['uir' => UIR, 'csrf' => (string) ($ImpCsrf ?? '')];
?>
    <div class="imp-mine" id="imp-mine">
        <?php if ($mpSent > 0): ?>
            <div class="imp-msg imp-msg-ok" role="status"><i class="fas fa-circle-check" aria-hidden="true"></i>
                <span><strong>Thank you!</strong> <?= $mpSent === 1 ? 'Your photo is' : 'Your ' . $mpSent . ' photos are' ?> with the group’s Marketing team. You’ll get a notification on your ORK profile when they decide.</span></div>
        <?php endif; ?>
        <div class="imp-msg imp-msg-ok" id="imp-mine-msg" role="status" hidden></div>
        <div class="imp-msg imp-msg-error" id="imp-mine-error" role="alert" hidden></div>

        <section class="imp-section" aria-labelledby="imp-mine-given-h">
            <div class="imp-section-head">
                <h2 id="imp-mine-given-h" tabindex="-1">Photos you shared</h2>
                <p>A group uses a photo only after its team accepts it. Until then you can take it back.</p>
            </div>
            <?php if ($mpDonated === []): ?>
                <p class="imp-mine-empty">None yet.<?php if ($mpCan): ?> <a class="imp-link" href="<?= $impH(UIR) ?>Imp/donate">Share photos with your park or kingdom</a><?php endif; ?></p>
            <?php else: ?>
                <ul class="imp-pcards">
                    <?php foreach ($mpDonated as $ph): ?>
                        <?php
                        [$label, $class] = $mpStates[$ph['State']] ?? ['', ''];
                        $body = '<p class="imp-pcard-sub">' . $impH($ph['Group']) . ' &middot; ' . $impH($mpDay($ph['DonatedAt'])) . '</p>';
                        if ($ph['Reason'] !== '') {
                            $body .= '<p class="imp-pcard-note">' . $impH($ph['Reason']) . ($ph['Note'] !== '' ? ': “' . $impH($ph['Note']) . '”' : '') . '</p>';
                        }
                        $buttons = $ph['State'] === 'waiting' ? $mpBtn('withdraw', 'fa-rotate-left', 'Take it back')
                            : ($ph['State'] === 'library' ? $mpBtn('report', 'fa-flag', 'Ask to remove it') : '');
                        if ($ph['PressUse'] && in_array($ph['State'], ['waiting', 'library'], true)) {
                            $buttons .= $mpBtn('press', 'fa-newspaper', 'Stop news media using it');
                        }
                        echo $mpCard($ph, in_array($ph['State'], ['waiting', 'library'], true), '<span class="imp-badge ' . $class . '">' . $impH($label) . '</span>', $body, $buttons);
                        ?>
                    <?php endforeach; ?>
                </ul>
            <?php endif; ?>
        </section>

        <section class="imp-section" aria-labelledby="imp-mine-in-h">
            <div class="imp-section-head">
                <h2 id="imp-mine-in-h" tabindex="-1">Photos you’re tagged in</h2>
                <p>Only you and Marketing teams who can use the photo see your tag. It isn’t shown in public.</p>
            </div>
            <label class="imp-check imp-mine-switch">
                <input type="checkbox" id="imp-tag-optout"<?= !empty($OptedOut) ? ' checked' : '' ?>>
                <span><strong>Don’t let anyone tag me in photos.</strong> Turning this on also takes your name off the photos below.</span>
            </label>
            <?php if ($mpTagged === []): ?>
                <p class="imp-mine-empty">You aren’t tagged in any photos.</p>
            <?php else: ?>
                <ul class="imp-pcards" id="imp-mine-in">
                    <?php foreach ($mpTagged as $ph): ?>
                        <?= $mpCard($ph, true, '', '<p class="imp-pcard-sub">' . $impH($ph['Group']) . ' &middot; Photo: ' . $impH($ph['Credit']) . '</p>',
                            $mpBtn('untag', 'fa-user-xmark', 'Take my name off') . $mpBtn('report', 'fa-flag', 'Ask to remove it')) ?>
                    <?php endforeach; ?>
                </ul>
            <?php endif; ?>
        </section>

        <?php if ($mpReports !== []): ?>
            <section class="imp-section" aria-labelledby="imp-mine-rep-h">
                <div class="imp-section-head"><h2 id="imp-mine-rep-h">Photos you asked to remove</h2></div>
                <ul class="imp-report-list">
                    <?php foreach ($mpReports as $r): ?>
                        <li>
                            <span class="imp-report-title"><?= $impH($r['Title'] !== '' ? $r['Title'] : 'A photo') ?></span>
                            <span class="imp-badge"><?= $impH($mpOutcomes[$r['Status']] ?? $r['Status']) ?></span>
                            <span class="imp-report-sub">Asked <?= $impH($mpDay($r['FiledAt'])) ?><?= $r['DecisionNote'] !== '' ? ' &middot; “' . $impH($r['DecisionNote']) . '”' : '' ?></span>
                        </li>
                    <?php endforeach; ?>
                </ul>
            </section>
        <?php endif; ?>
    </div>
</div><?php /* .imp-root, opened in Imp_plain_head.tpl */ ?>

<script>window.ImpConfig = <?= json_encode($impConfig, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE) ?>;</script>
<script src="<?= $impJs('imp/imp-api.js') ?>"></script>
<script src="<?= $impJs('imp/imp-myphotos.js') ?>"></script>
