<?php
/*
 * Blog_post.tpl — single blog entry (PLAIN PHP, extract()+include; never Smarty).
 *
 * Provided by Controller_Blog::post():
 *   $post        post row (title, excerpt, author_name, published_at, tags[]) or null
 *   $post_blocks ordered enabled body blocks (renderer shape) — rendered via the
 *                shared frontdoor/render_blocks.tpl ($fdBlocks)
 *   $hero        media ref for hero_media_id (src/thumb/alt/focal) or null
 *   $Message     set (e.g. "Post not found.") when there is no post
 *
 * The body reuses the SAME block renderer pages use, so post bodies inherit
 * front-door block styling. Dark-mode aware.
 */
$fdDir       = DIR_TEMPLATE . 'default/frontdoor/';
$fdAssetBase = HTTP_TEMPLATE . 'default/frontdoor/';

// Shared PLAIN-PHP helpers (fdFormatDate). The post header formats its date
// before render_blocks.tpl is included below, so load the helper up front.
require_once $fdDir . '_helpers.tpl';

$postFound = isset($post) && is_array($post) && !empty($post);
$fdBlocks  = (isset($post_blocks) && is_array($post_blocks)) ? $post_blocks : [];
$heroRef   = (isset($hero) && is_array($hero)) ? $hero : null;
?>
<?php // Post markup (.blogp-*) renders here, so opt into the blog CSS layer. ?>
<?php $fdWantBlog = true; ?>
<?php include $fdDir . '_assets_public.tpl'; ?>
<?php include $fdDir . '_assets_site.tpl'; ?>

<div class="fd-page fd-org">
<?php include $fdDir . 'site_header.tpl'; ?>
<main id="fd-main" class="fd-main" tabindex="-1">
<?php if (!$postFound): ?>
    <div class="blogp-wrap">
        <a class="blogp-back" href="<?= UIR ?>Blog/index"><i class="fas fa-arrow-left"></i> Back to all posts</a>
        <h1 class="blogp-title fd-serif">Post not found</h1>
        <p class="blogp-empty"><?= htmlspecialchars((string) ($Message ?? 'Post not found.'), ENT_QUOTES) ?></p>
    </div>
<?php else: ?>
    <?php
    $title   = htmlspecialchars((string) ($post['title'] ?? ''), ENT_QUOTES);
    $author  = htmlspecialchars((string) ($post['author_name'] ?? ''), ENT_QUOTES);
    $tags    = (isset($post['tags']) && is_array($post['tags'])) ? $post['tags'] : [];
    $dateLabel = fdFormatDate($post['published_at'] ?? '', 'F j, Y');
    $heroSrc   = $heroRef ? (string) ($heroRef['src'] ?? '') : '';
    $heroAlt   = $heroRef ? (string) ($heroRef['alt'] ?? '') : '';
    $heroFocal = $heroRef ? (string) ($heroRef['focal'] ?? '50% 50%') : '';
    ?>
    <div class="blogp-wrap">
        <a class="blogp-back" href="<?= UIR ?>Blog/index"><i class="fas fa-arrow-left"></i> Back to all posts</a>

        <?php $fdTitleTag = fdBlocksHaveH1($fdBlocks) ? 'h2' : 'h1'; ?>
        <<?= $fdTitleTag ?> class="blogp-title fd-serif"><?= $title ?></<?= $fdTitleTag ?>>

        <div class="blogp-meta">
            <?php if ($dateLabel !== ''): ?><?= htmlspecialchars($dateLabel, ENT_QUOTES) ?><?php endif; ?>
            <?php if ($author !== ''): ?><?= ($dateLabel !== '' ? ' &middot; by ' : 'By ') ?><?= $author ?><?php endif; ?>
        </div>

        <?php if (!empty($tags)): ?>
            <div class="blogp-tags">
                <?php foreach ($tags as $t): ?>
                    <a class="blogp-tag" href="<?= htmlspecialchars(UIR . 'Blog/index&tag=' . rawurlencode((string) ($t['slug'] ?? '')), ENT_QUOTES) ?>">
                        <?= htmlspecialchars((string) ($t['name'] ?? ''), ENT_QUOTES) ?>
                    </a>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>

        <?php if ($heroSrc !== ''): ?>
            <div class="blogp-hero">
                <img src="<?= htmlspecialchars($heroSrc, ENT_QUOTES) ?>"
                     alt="<?= htmlspecialchars($heroAlt, ENT_QUOTES) ?>"
                     style="object-position:<?= htmlspecialchars($heroFocal, ENT_QUOTES) ?>;">
            </div>
        <?php endif; ?>
    </div>

    <div class="blogp-body">
        <?php include $fdDir . 'render_blocks.tpl'; ?>
    </div>

    <div class="blogp-footer">
        <a class="blogp-back" href="<?= UIR ?>Blog/index"><i class="fas fa-arrow-left"></i> Back to all posts</a>
    </div>
<?php endif; ?>
</main>
<?php include $fdDir . 'site_footer.tpl'; ?>
</div>
<script src="<?= $fdAssetBase ?>js/frontdoor.js?v=<?= @filemtime($fdDir . 'js/frontdoor.js') ?>"></script>
