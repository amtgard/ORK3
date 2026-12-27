<?php
/**
 * IMP upload (Controller_Imp::upload), and with $Donate the same form for any
 * player giving photos to a group (Controller_Imp::donate): its own plain
 * header, an event instead of an album, no free tags, and $DonateGroups to
 * switch between the groups the player can give to.
 *
 * One page for one photo or a whole batch: the photos on top, then what they
 * share: the album ($AlbumChoices: recent events and this group's albums;
 * &album= or &event= preselects one), title, tags, the photographer, the
 * Amtgard Media Release credit choice and the four attestations
 * ($Attestation, from ImpPhoto::attestationText(), worded for every photo
 * shown), then the optional, unchecked Press Use checkbox ($PressUseVersion).
 * imp-upload.js posts each photo to ImpAjax/upload with its own attestation.
 */
$impH = static fn ($s): string => htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
$impDonate = !empty($Donate);
if ($impDonate) {
    $impPlainIcon = 'fa-camera';
    $impPlainTitle = 'Share your photos';
    $impPlainLede = 'Give photos to ' . $ImpScope['name'] . ' to help tell people about the game';
    $impPlainActions = '<a class="rp-btn-ghost" href="' . $impH(UIR . 'Imp/myphotos') . '"><i class="fas fa-images" aria-hidden="true"></i> My photos</a>';
    include __DIR__ . '/Imp_plain_head.tpl';
} else {
    include __DIR__ . '/Imp_header.tpl';
}
$impJs = static fn (string $rel): string => HTTP_TEMPLATE . 'revised-frontend/script/' . $rel
    . '?v=' . filemtime(DIR_TEMPLATE . 'revised-frontend/script/' . $rel);
$impAttest = is_array($Attestation ?? null) ? $Attestation : [];
$impPersona = (string) ($UploaderPersona ?? '');
$impPressVersion = (string) ($PressUseVersion ?? '');
$impChoices = is_array($AlbumChoices ?? null) ? $AlbumChoices : ['Events' => [], 'Albums' => []];
$impDay = static fn (string $ymd): string => $ymd === '' ? '' : ', ' . date('M j, Y', (int) strtotime($ymd));
$impWantAlbum = (int) (is_scalar($_GET['album'] ?? null) ? $_GET['album'] : 0);
$impWantEvent = (int) (is_scalar($_GET['event'] ?? null) ? $_GET['event'] : 0);
// The first match wins: both lists are latest first. An event that has an album is listed as that album.
$impPicked = '';
foreach ($impChoices['Albums'] as $impA) {
    if ($impPicked === '' && (($impWantAlbum > 0 && $impA['AlbumId'] === $impWantAlbum) || ($impWantEvent > 0 && $impA['EventId'] === $impWantEvent))) {
        $impPicked = 'a' . $impA['AlbumId'];
    }
}
foreach ($impChoices['Events'] as $impE) {
    if ($impPicked === '' && $impWantEvent > 0 && $impE['EventId'] === $impWantEvent) {
        $impPicked = 'e' . $impE['EventId'] . '-' . $impE['DetailId'];
    }
}
$impConfig = [
    'uir'        => UIR,
    'csrf'       => (string) ($ImpCsrf ?? ''),
    'scope'      => (string) $ImpScope['token'],
    'persona'    => $impPersona,
    'donate'     => $impDonate,
    'libraryUrl' => $impDonate ? UIR . 'Imp/myphotos' : UIR . 'Imp/index/' . $ImpScope['token'],
    'attestKeys' => array_keys($impAttest),
    'cap'        => (int) ($UploadCap ?? 200),
    'choices'    => ['events' => $impChoices['Events'], 'albums' => $impChoices['Albums']],
];
?>
    <form class="imp-upload" id="imp-upload-form" novalidate>
        <div class="imp-upload-col">
            <?php if ($impDonate): ?>
                <div class="imp-donate-intro">
                    <?php if (count($DonateGroups) > 1): ?>
                        <label class="imp-donate-to" for="imp-donate-to">Give them to
                            <select class="imp-input" id="imp-donate-to">
                                <?php foreach ($DonateGroups as $impG): ?>
                                    <option value="<?= $impH($impG['Token']) ?>"<?= $impG['Token'] === $ImpScope['token'] ? ' selected' : '' ?>><?= $impH($impG['Name']) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </label>
                    <?php endif; ?>
                    <p><?= $impH($ImpScope['name']) ?>&rsquo;s Marketing team looks at every photo before it&rsquo;s used on posts, flyers and the like.
                        You keep your copyright, and you can take a photo back until they decide.</p>
                    <p class="imp-form-rule"><i class="fas fa-triangle-exclamation" aria-hidden="true"></i>Only photos of adults. Nobody in them may be under 18.</p>
                </div>
            <?php endif; ?>
            <section class="imp-card" aria-labelledby="imp-up-photo-h">
                <div class="imp-card-head"><h2 id="imp-up-photo-h">Photos</h2></div>
                <div class="imp-card-body">
                    <ul class="imp-shots" id="imp-shots" aria-label="Photos to upload" hidden></ul>
                    <div class="imp-preview-wrap" id="imp-preview-wrap" hidden>
                        <div class="imp-preview" id="imp-preview" tabindex="0" role="group"
                             aria-label="The most important part of the photo. Click or tap it, or use the arrow keys."
                             aria-describedby="imp-focal-readout">
                            <img id="imp-preview-img" alt="">
                            <span class="imp-focal" id="imp-focal" aria-hidden="true"></span>
                        </div>
                        <div class="imp-preview-bar">
                            <span><i class="fas fa-crosshairs" aria-hidden="true"></i>
                                Tap the most important part. Posts keep it in view.
                                <span class="rp-sr-only" id="imp-focal-readout" aria-live="polite"></span></span>
                            <button type="button" class="imp-btn imp-btn-secondary" id="imp-remove">Remove this photo</button>
                        </div>
                        <div class="imp-field imp-people-field">
                            <label class="imp-label" for="imp-people">Who is in this photo? <span class="imp-label-opt">(optional)</span></label>
                            <input type="text" id="imp-people" placeholder="Type a player&rsquo;s persona" aria-describedby="imp-people-hint">
                            <p class="imp-hint" id="imp-people-hint">They get a notification and can take their name off. Tags aren&rsquo;t shown in public.
                                <button type="button" class="imp-btn imp-btn-link" id="imp-people-all" hidden>Tag them in every photo here</button></p>
                        </div>
                    </div>
                    <label class="imp-drop" id="imp-drop" for="imp-file">
                        <i class="fas fa-cloud-arrow-up" aria-hidden="true"></i>
                        <strong id="imp-drop-text">Choose photos or drop them here</strong>
                        <span>One or many at once. JPEG, PNG or WebP; large ones are made smaller for you.</span>
                        <input type="file" id="imp-file" class="rp-sr-only" multiple accept="image/jpeg,image/png,image/webp">
                    </label>
                    <div class="imp-msg imp-msg-info" id="imp-file-note" role="status" hidden></div>
                    <div class="imp-msg imp-msg-error" id="imp-file-error" role="alert" hidden></div>
                </div>
            </section>

            <section class="imp-card" aria-labelledby="imp-up-details-h">
                <div class="imp-card-head"><h2 id="imp-up-details-h">Details</h2></div>
                <div class="imp-card-body">
                    <div class="imp-field">
                        <label class="imp-label" for="imp-album"><?= $impDonate ? 'Event' : 'Album' ?> <span class="imp-label-opt"><?= $impDonate ? '(or type a title below)' : '(optional)' ?></span></label>
                        <select class="imp-input" id="imp-album">
                            <option value=""><?= $impDonate ? 'Not from one of these events' : 'No album' ?></option>
                            <?php foreach (['Events' => 'Recent events', 'Albums' => 'Albums'] as $impKey => $impGroup): ?>
                                <?php if ($impChoices[$impKey] !== []): ?>
                                    <optgroup label="<?= $impH($impGroup) ?>">
                                        <?php foreach ($impChoices[$impKey] as $impC): ?>
                                            <?php $impV = $impKey === 'Events' ? 'e' . $impC['EventId'] . '-' . $impC['DetailId'] : 'a' . $impC['AlbumId']; ?>
                                            <option value="<?= $impH($impV) ?>"<?= $impV === $impPicked ? ' selected' : '' ?>><?= $impH($impC['Name'] . $impDay((string) $impC['Date'])) ?></option>
                                        <?php endforeach; ?>
                                    </optgroup>
                                <?php endif; ?>
                            <?php endforeach; ?>
                            <?php if (!$impDonate): ?><option value="new">New album&hellip;</option><?php endif; ?>
                        </select>
                        <p class="imp-hint"><?= $impDonate ? 'Names the photos for you, and keeps an event&rsquo;s photos together.' : 'Keeps an event&rsquo;s photos together, and names them for you.' ?></p>
                    </div>
                    <div class="imp-field" id="imp-album-new" hidden>
                        <label class="imp-label" for="imp-album-name">Album name</label>
                        <input class="imp-input" id="imp-album-name" maxlength="120" autocomplete="off">
                    </div>
                    <div class="imp-field">
                        <label class="imp-label" for="imp-title">Title <span class="imp-label-opt" id="imp-title-opt"></span></label>
                        <input class="imp-input" id="imp-title" maxlength="120" autocomplete="off"
                               placeholder="What is happening in the photo?">
                        <p class="imp-hint" id="imp-title-hint" hidden></p>
                    </div>
                    <div class="imp-field">
                        <label class="imp-label" for="imp-desc">Description <span class="imp-label-opt">(optional)</span></label>
                        <textarea class="imp-textarea" id="imp-desc" maxlength="2000"
                                  placeholder="Event, place, anything that helps someone pick this photo"></textarea>
                    </div>
                    <?php if (!$impDonate): ?>
                    <div class="imp-field">
                        <label class="imp-label" for="imp-tags">Tags <span class="imp-label-opt">(optional)</span></label>
                        <input type="text" id="imp-tags" placeholder="Type a tag, then Enter">
                        <p class="imp-hint">Pick from the list or press Enter to add a new tag. Tags help other groups find your photos.</p>
                    </div>
                    <?php endif; ?>
                </div>
            </section>
        </div>
        <div class="imp-upload-col">
            <section class="imp-card" aria-labelledby="imp-up-who-h">
                <div class="imp-card-head"><h2 id="imp-up-who-h">Photographer</h2></div>
                <div class="imp-card-body">
                    <fieldset class="imp-fieldset">
                        <legend class="rp-sr-only">Who took the photos?</legend>
                        <label class="imp-check"><input type="radio" name="imp-who" value="1"><span>I took this</span></label>
                        <label class="imp-check"><input type="radio" name="imp-who" value="0"><span>Someone else did</span></label>
                    </fieldset>
                    <div class="imp-field" id="imp-credit-field" hidden>
                        <label class="imp-label" for="imp-credit">
                            <span id="imp-credit-label">Credit</span>
                            <span class="imp-label-opt" id="imp-credit-opt"></span>
                        </label>
                        <input class="imp-input" id="imp-credit" maxlength="120" autocomplete="off">
                        <p class="imp-hint" id="imp-credit-hint"></p>
                    </div>
                </div>
            </section>

            <section class="imp-card" aria-labelledby="imp-up-release-h">
                <div class="imp-card-head">
                    <h2 id="imp-up-release-h">Amtgard Media Release</h2>
                    <a class="imp-link imp-up-release-link" href="<?= UIR ?>Imp/release" target="_blank" rel="noopener">Read the release <i class="fas fa-arrow-up-right-from-square" aria-hidden="true"></i></a>
                </div>
                <div class="imp-card-body">
                    <fieldset class="imp-radio-cards">
                        <legend class="rp-sr-only">Credit choice</legend>
                        <label class="imp-radio-card">
                            <input type="radio" name="imp-creq" value="1">
                            <span><strong>Credit required</strong><span>Every post shows the photographer's credit</span></span>
                        </label>
                        <label class="imp-radio-card">
                            <input type="radio" name="imp-creq" value="0">
                            <span><strong>Credit not required</strong><span>Posts may show the credit, but don't have to</span></span>
                        </label>
                    </fieldset>
                    <p class="imp-release-note">This release lets Amtgard and its kingdoms, parks and events use the photo. It gives no rights to anyone else.</p>
                    <p class="imp-hint">You can't change the credit choice after you upload. (Release version <?= $impH($ReleaseVersion ?? '') ?>)</p>
                </div>
            </section>

            <section class="imp-card" aria-labelledby="imp-up-attest-h">
                <div class="imp-card-head"><h2 id="imp-up-attest-h">Confirm</h2></div>
                <div class="imp-card-body imp-attest">
                    <p class="imp-attest-covers" id="imp-attest-covers"></p>
                    <?php foreach ($impAttest as $key => $text): ?>
                        <label class="imp-check">
                            <input type="checkbox" name="imp-attest" value="<?= $impH($key) ?>">
                            <span><?= $impH($text) ?></span>
                        </label>
                    <?php endforeach; ?>
                    <?php /* Press Use (presskit-design §8.6): optional, unchecked, not an attestation. */ ?>
                    <label class="imp-check imp-check-press">
                        <input type="checkbox" name="PressUse" id="imp-press-use" value="1">
                        <span>Also allow news media to use what you upload here for coverage of Amtgard (the Press Use terms<?= $impPressVersion !== '' ? ', version ' . $impH($impPressVersion) : '' ?>).
                            <strong>Optional.</strong> You can change this later.
                            <a class="imp-link" href="<?= UIR ?>ImpPress/pressuse" target="_blank" rel="noopener">Read the Press Use terms <i class="fas fa-arrow-up-right-from-square" aria-hidden="true"></i></a></span>
                    </label>
                </div>
            </section>

            <div class="imp-msg imp-msg-error" id="imp-submit-error" role="alert" hidden></div>
            <div class="imp-submit-bar">
                <button type="submit" class="imp-btn imp-btn-primary" id="imp-submit" aria-describedby="imp-missing">
                    <i class="fas fa-upload" aria-hidden="true"></i><?= $impDonate ? 'Send photo' : 'Upload photo' ?>
                </button>
                <p class="imp-missing" id="imp-missing"></p>
                <div class="imp-progress" id="imp-progress" role="progressbar" aria-label="Upload progress"
                     aria-valuemin="0" aria-valuemax="100" aria-valuenow="0" hidden><span></span></div>
            </div>
        </div>
    </form>
</div><?php /* .imp-root, opened in Imp_header.tpl */ ?>

<script>window.ImpConfig = <?= json_encode($impConfig, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE) ?>;</script>
<script src="<?= $impJs('revised.js') ?>"></script>
<script src="<?= $impJs('imp/imp-core.js') ?>"></script>
<script src="<?= $impJs('imp/imp-api.js') ?>"></script>
<script src="<?= $impJs('imp/imp-tags.js') ?>"></script>
<script src="<?= $impJs('imp/imp-people.js') ?>"></script>
<script src="<?= $impJs('imp/imp-upload-core.js') ?>"></script>
<script src="<?= $impJs('imp/imp-upload.js') ?>"></script>
