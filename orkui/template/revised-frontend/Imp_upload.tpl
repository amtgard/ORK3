<?php
/**
 * IMP upload (Controller_Imp::upload).
 *
 * One page: the photo and its focal point on top, then the details, the
 * photographer, the Amtgard Media Release credit choice and the four
 * attestations ($Attestation, rendered from ImpPhoto::attestationText()),
 * then the optional, unchecked Press Use checkbox ($PressUseVersion).
 * imp-upload.js downsizes oversized photos in the browser, keeps the submit
 * button disabled until everything required is filled, and posts to
 * ImpAjax/upload.
 */
include __DIR__ . '/Imp_header.tpl';

$impH = static fn ($s): string => htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
$impJs = static fn (string $rel): string => HTTP_TEMPLATE . 'revised-frontend/script/' . $rel
    . '?v=' . filemtime(DIR_TEMPLATE . 'revised-frontend/script/' . $rel);
$impAttest = is_array($Attestation ?? null) ? $Attestation : [];
$impPersona = (string) ($UploaderPersona ?? '');
$impPressVersion = (string) ($PressUseVersion ?? '');
$impConfig = [
    'uir'        => UIR,
    'csrf'       => (string) ($ImpCsrf ?? ''),
    'scope'      => (string) $ImpScope['token'],
    'persona'    => $impPersona,
    'libraryUrl' => UIR . 'Imp/index/' . $ImpScope['token'],
    'attestKeys' => array_keys($impAttest),
];
?>
    <form class="imp-upload" id="imp-upload-form" novalidate>
        <div class="imp-upload-col">
            <section class="imp-card" aria-labelledby="imp-up-photo-h">
                <div class="imp-card-head"><h2 id="imp-up-photo-h">Photo</h2></div>
                <div class="imp-card-body">
                    <label class="imp-drop" id="imp-drop" for="imp-file">
                        <i class="fas fa-cloud-arrow-up" aria-hidden="true"></i>
                        <strong>Choose a photo or drop it here</strong>
                        <span>JPEG, PNG or WebP. Photos over 5 MB are made smaller for you before they upload.</span>
                        <input type="file" id="imp-file" class="rp-sr-only" accept="image/jpeg,image/png,image/webp">
                    </label>
                    <div class="imp-preview-wrap" id="imp-preview-wrap" hidden>
                        <div class="imp-preview" id="imp-preview" tabindex="0" role="group"
                             aria-label="Focal point. Click or tap the subject, or use the arrow keys."
                             aria-describedby="imp-focal-readout">
                            <img id="imp-preview-img" alt="">
                            <span class="imp-focal" id="imp-focal" aria-hidden="true"></span>
                        </div>
                        <div class="imp-preview-bar">
                            <span><i class="fas fa-crosshairs" aria-hidden="true"></i>
                                Tap the subject. Post crops start centered on it.
                                <span class="rp-sr-only" id="imp-focal-readout" aria-live="polite"></span></span>
                            <button type="button" class="imp-btn imp-btn-secondary" id="imp-change">Choose a different photo</button>
                        </div>
                    </div>
                    <div class="imp-msg imp-msg-info" id="imp-file-note" role="status" hidden></div>
                    <div class="imp-msg imp-msg-error" id="imp-file-error" role="alert" hidden></div>
                </div>
            </section>

            <section class="imp-card" aria-labelledby="imp-up-details-h">
                <div class="imp-card-head"><h2 id="imp-up-details-h">Details</h2></div>
                <div class="imp-card-body">
                    <div class="imp-field">
                        <label class="imp-label" for="imp-title">Title</label>
                        <input class="imp-input" id="imp-title" maxlength="120" required autocomplete="off"
                               placeholder="What is happening in the photo?">
                    </div>
                    <div class="imp-field">
                        <label class="imp-label" for="imp-desc">Description <span class="imp-label-opt">(optional)</span></label>
                        <textarea class="imp-textarea" id="imp-desc" maxlength="2000"
                                  placeholder="Event, place, anything that helps someone pick this photo"></textarea>
                    </div>
                    <div class="imp-field">
                        <label class="imp-label" for="imp-tags">Tags <span class="imp-label-opt">(optional)</span></label>
                        <input type="text" id="imp-tags" placeholder="Type a tag, then Enter">
                        <p class="imp-hint">Pick from the list or press Enter to add a new tag. Tags help other groups find the photo.</p>
                    </div>
                </div>
            </section>
        </div>
        <div class="imp-upload-col">
            <section class="imp-card" aria-labelledby="imp-up-who-h">
                <div class="imp-card-head"><h2 id="imp-up-who-h">Photographer</h2></div>
                <div class="imp-card-body">
                    <fieldset class="imp-fieldset">
                        <legend class="rp-sr-only">Who took this photo?</legend>
                        <label class="imp-check"><input type="radio" name="imp-who" value="1"><span>I took this photo</span></label>
                        <label class="imp-check"><input type="radio" name="imp-who" value="0"><span>Someone else took it</span></label>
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
                    <p class="imp-hint">Release <?= $impH($ReleaseVersion ?? '') ?>. The credit choice can't be changed after upload.</p>
                </div>
            </section>

            <section class="imp-card" aria-labelledby="imp-up-attest-h">
                <div class="imp-card-head"><h2 id="imp-up-attest-h">Confirm</h2></div>
                <div class="imp-card-body imp-attest">
                    <?php foreach ($impAttest as $key => $text): ?>
                        <label class="imp-check">
                            <input type="checkbox" name="imp-attest" value="<?= $impH($key) ?>">
                            <span><?= $impH($text) ?></span>
                        </label>
                    <?php endforeach; ?>
                    <?php /* Press Use (presskit-design §8.6): optional, unchecked, not an attestation. */ ?>
                    <label class="imp-check imp-check-press">
                        <input type="checkbox" name="PressUse" id="imp-press-use" value="1">
                        <span>Also allow news media to use this photo for coverage of Amtgard (Press Use<?= $impPressVersion !== '' ? ', ' . $impH($impPressVersion) : '' ?>).
                            <strong>Optional.</strong> You can change this later.
                            <a class="imp-link" href="<?= UIR ?>ImpPress/pressuse" target="_blank" rel="noopener">Read the Press Use terms <i class="fas fa-arrow-up-right-from-square" aria-hidden="true"></i></a></span>
                    </label>
                </div>
            </section>

            <div class="imp-msg imp-msg-error" id="imp-submit-error" role="alert" hidden></div>
            <div class="imp-submit-bar">
                <button type="submit" class="imp-btn imp-btn-primary" id="imp-submit" aria-describedby="imp-missing">
                    <i class="fas fa-upload" aria-hidden="true"></i>Upload photo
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
<script src="<?= $impJs('imp/imp-upload.js') ?>"></script>
