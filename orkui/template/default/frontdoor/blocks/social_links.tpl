<?php
/**
 * Partial: social_links.tpl — links to a group's Facebook, Discord and so on.
 * The icon and name come from the address. Receives: $blockFields {heading, links:[{href,label}]}
 */
$slKnown = [
    'facebook.com' => ['Facebook', 'fab fa-facebook-f'], 'fb.com' => ['Facebook', 'fab fa-facebook-f'],
    'discord.gg' => ['Discord', 'fab fa-discord'], 'discord.com' => ['Discord', 'fab fa-discord'],
    'instagram.com' => ['Instagram', 'fab fa-instagram'], 'youtube.com' => ['YouTube', 'fab fa-youtube'],
    'youtu.be' => ['YouTube', 'fab fa-youtube'], 'tiktok.com' => ['TikTok', 'fas fa-music'],
    'twitch.tv' => ['Twitch', 'fab fa-twitch'], 'reddit.com' => ['Reddit', 'fab fa-reddit-alien'],
    'x.com' => ['X', 'fab fa-twitter'], 'twitter.com' => ['X', 'fab fa-twitter'], 'flickr.com' => ['Flickr', 'fab fa-flickr'],
    'meetup.com' => ['Meetup', 'fab fa-meetup'], 'bsky.app' => ['Bluesky', 'fas fa-cloud'],
];
$slRows = [];
foreach ((array) ($blockFields['links'] ?? []) as $slLink) {
    $slHref = trim((string) (is_array($slLink) ? ($slLink['href'] ?? '') : ''));
    if ($slHref === '' || $slHref === '#') {
        continue;
    }
    if (!preg_match('~^(https?://|mailto:)~i', $slHref)) {
        $slHref = 'https://' . $slHref;
    }
    $slHost = preg_replace('/^(www|m)\./', '', strtolower((string) parse_url($slHref, PHP_URL_HOST)));
    $slSite = $slKnown[$slHost] ?? [strncasecmp($slHref, 'mailto:', 7) === 0 ? 'Email' : $slHost, 'fas fa-link'];
    $slName = trim((string) ($slLink['label'] ?? ''));
    $slRows[] = ['href' => CmsSanitizer::SafeHrefOrHash($slHref), 'name' => $slName !== '' ? $slName : $slSite[0], 'icon' => $slSite[1]];
}
if (!$slRows) {
    if ($fdIsPreview) {
        fdEmptyBlockNotice('Add the address of your Facebook page, Discord or other account.');
    }
    return;
}
$slHeading = trim((string) ($blockFields['heading'] ?? ''));
?>
<div class="fd-pad fdb-social">
    <?php if ($slHeading !== ''): ?>
        <h2 class="fd-sec-title"><?= htmlspecialchars($slHeading, ENT_QUOTES) ?></h2>
    <?php endif; ?>
    <ul>
        <?php foreach ($slRows as $slRow): ?>
            <li><a href="<?= htmlspecialchars($slRow['href'], ENT_QUOTES) ?>" target="_blank" rel="noopener"><i class="<?= htmlspecialchars($slRow['icon'], ENT_QUOTES) ?>" aria-hidden="true"></i> <?= htmlspecialchars($slRow['name'], ENT_QUOTES) ?></a></li>
        <?php endforeach; ?>
    </ul>
</div>
