<?php

/**
 * Model_BattleGame — thin snake_case facade over the BattleGame and BattleGameCatalog domain
 * classes. No logic; every method is a one-line delegate. This is the ONLY place under orkui/
 * that may instantiate those classes.
 *
 * Model::__construct auto-creates $this->BattleGame (an APIModel) because class.BattleGame.php
 * exists, and Model::__call would forward unknown methods to it. Never rely on that: call only
 * the explicit delegates below.
 */
class Model_BattleGame extends Model
{
    private ?BattleGame $domain = null;

    private function game(): BattleGame
    {
        return $this->domain ??= new BattleGame();
    }

    public function enabled(): bool
    {
        return BattleGame::enabled();
    }

    public function viewer(int $uid, ?string $slug = null): array
    {
        return $this->game()->viewer($uid, $slug);
    }

    public function get(int $id, int $uid, ?string $slug = null): array
    {
        return $this->game()->get($id, $uid, $slug);
    }

    public function get_row(int $id): ?array
    {
        return $this->game()->getRow($id);
    }

    public function create(int $uid, array $doc, string $ownerType = 'player', int $ownerId = 0): array
    {
        return $this->game()->create($uid, $doc, $ownerType, $ownerId);
    }

    /** The starter games anyone may start from: [{id, title, summary}]. */
    public function starters(): array
    {
        return $this->game()->starters();
    }

    /** Move a game to a player, park or kingdom (the caller must keep it and be allowed at the target). */
    public function transfer(int $id, int $uid, string $ownerType, int $ownerId): array
    {
        return $this->game()->transfer($id, $uid, $ownerType, $ownerId);
    }

    /** The owners this player may create or transfer games for: [{type, id, label}]. */
    public function owners_for(int $uid): array
    {
        return $this->game()->ownersFor($uid);
    }

    /** What the pages' navigation needs to know about the viewer: {uid, park_id (home park), ours (keeps games for a park or kingdom)}. */
    public function nav(int $uid): array
    {
        if ($uid <= 0) {
            return ['uid' => 0, 'park_id' => 0, 'ours' => false];
        }
        $org = array_filter($this->owners_for($uid), static fn ($o) => $o['type'] !== 'player');
        return ['uid' => $uid, 'park_id' => (int) $this->viewer($uid)['park_id'], 'ours' => $org !== []];
    }

    public function org_games_enabled(): bool
    {
        return BattleGame::orgGamesEnabled();
    }

    /** The share panel choices for a game the caller keeps ($owner is get()'s owner payload). */
    public function share_options(array $owner, int $uid): array
    {
        return $this->game()->shareOptions($owner, $uid);
    }

    /** Pure: the visibility choices for an owner (see BattleGame::visibilityOptions). */
    public function visibility_options(string $ownerType, string $ownerLabel, string $parkName, string $kingdomName, bool $hasPark, bool $hasKingdom): array
    {
        return BattleGame::visibilityOptions($ownerType, $ownerLabel, $parkName, $kingdomName, $hasPark, $hasKingdom);
    }

    public function update(int $id, int $uid, array $doc, int $rev): array
    {
        return $this->game()->update($id, $uid, $doc, $rev);
    }

    public function delete(int $id, int $uid): array
    {
        return $this->game()->delete($id, $uid);
    }

    public function list_mine(int $uid, int $offset, int $limit): array
    {
        return $this->game()->listMine($uid, $offset, $limit);
    }

    public function set_visibility(int $id, int $uid, string $visibility): array
    {
        return $this->game()->setVisibility($id, $uid, $visibility);
    }

    public function set_share_link(int $id, int $uid, string $mode): array
    {
        return $this->game()->setShareLink($id, $uid, $mode);
    }

    public function get_by_slug(string $slug): ?array
    {
        return $this->game()->getBySlug($slug);
    }

    public function search(array $viewer, array $filters, int $offset = 0, int $limit = 25): array
    {
        return $this->game()->search($viewer, $filters, $offset, $limit);
    }

    /** Attendance-aware suggestions for a park and day. Read-only; $req is the raw request array (normalised in the domain). */
    public function suggest(array $viewer, array $req): array
    {
        return $this->game()->suggest($viewer, BattleGame::normalizeSuggest($req));
    }

    public function play_log(int $uid, int $gameId, int $parkId, string $playedOn, ?int $playerCount, ?int $layoutId, ?string $slug = null): array
    {
        return (new BattleGamePlay())->log($uid, $gameId, $parkId, $playedOn, $playerCount, $layoutId, $slug);
    }

    public function play_undo(int $uid, int $playId): array
    {
        return (new BattleGamePlay())->undo($uid, $playId);
    }

    public function plays(int $uid, int $parkId, ?string $from, ?string $to): array
    {
        return (new BattleGamePlay())->listForPark($uid, $parkId, $from, $to);
    }

    public function play_parks(int $uid): array
    {
        return (new BattleGamePlay())->parksFor($uid);
    }

    public function tag_suggest(array $viewer, string $prefix): array
    {
        return $this->game()->tagSuggest($viewer, $prefix);
    }

    /** Pure: the clean, typed library filters for a request array ($_GET). */
    public function normalize_filters(array $raw): array
    {
        return BattleGame::normalizeFilters($raw);
    }

    public function copy(int $id, int $uid, ?string $slug = null, array $opts = []): array
    {
        return $this->game()->copy($id, $uid, $slug, $opts);
    }

    public function save(int $id, int $uid, ?string $slug = null): array
    {
        return $this->game()->save($id, $uid, $slug);
    }

    public function unsave(int $id, int $uid): array
    {
        return $this->game()->unsave($id, $uid);
    }

    public function can_moderate(int $uid, array $row): bool
    {
        return $this->game()->canModerate($uid, $row);
    }

    public function unshare(int $id, int $uid, string $reason, string $subject = 'game'): array
    {
        return $this->game()->unshare($id, $uid, $reason, $subject);
    }

    public function link_off(int $id, int $uid, string $reason, string $subject = 'game'): array
    {
        return $this->game()->linkOff($id, $uid, $reason, $subject);
    }

    public function credits_waiting(int $uid): array
    {
        return $this->game()->creditsWaiting($uid);
    }

    public function confirm_credit(int $creditId, int $uid): array
    {
        return $this->game()->confirmCredit($creditId, $uid);
    }

    public function remove_credit(int $creditId, int $uid): array
    {
        return $this->game()->removeCredit($creditId, $uid);
    }

    public function release(int $id, int $uid, string $subject = 'game'): array
    {
        return $this->game()->release($id, $uid, $subject);
    }

    public function remove(int $id, int $uid, string $reason, string $subject = 'game'): array
    {
        return $this->game()->remove($id, $uid, $reason, $subject);
    }

    public function restore(int $id, int $uid, string $subject = 'game'): array
    {
        return $this->game()->restore($id, $uid, $subject);
    }

    public function activity(int $id, int $uid, string $subject = 'game'): array
    {
        return $this->game()->activity($id, $uid, $subject);
    }

    public function park_name(int $parkId): ?string
    {
        return $this->game()->parkName($parkId);
    }

    public function kingdom_name(int $kingdomId): ?string
    {
        return $this->game()->kingdomName($kingdomId);
    }

    public function home_names(int $uid): array
    {
        return $this->game()->homeNames($uid);
    }

    public function scope_label(array $row): string
    {
        return $this->game()->scopeLabel($row);
    }

    /** The absolute-from-the-UI URL of a share link (the same base Survey uses). */
    public function share_url(string $slug): string
    {
        return (defined('UIR') ? UIR : 'index.php?Route=') . 'BattleGame/s/' . rawurlencode($slug);
    }

    public function persona(int $uid): string
    {
        return $this->game()->persona($uid);
    }

    public function render_markdown(?string $md): string
    {
        return $this->game()->renderMarkdown($md);
    }

    public function active_classes(): array
    {
        return $this->game()->activeClasses();
    }

    public function catalog(): array
    {
        return BattleGameCatalog::forClient();
    }

    /** BattleGameCatalog::LIMITS (page sizes, text caps, request caps). */
    public function limits(): array
    {
        return BattleGameCatalog::LIMITS;
    }

    public function can_view(array $row, array $viewer): bool
    {
        return BattleGame::canView($row, $viewer);
    }

    public function can_edit(array $row, array $viewer): bool
    {
        return BattleGame::canEdit($row, $viewer);
    }

    // -----------------------------------------------------------------------
    // Field bases (phase 5): one-line delegates to BattleGameField
    // -----------------------------------------------------------------------

    private ?BattleGameField $fieldDomain = null;
    private ?BattleGameLayout $layoutDomain = null;

    private function fields(): BattleGameField
    {
        return $this->fieldDomain ??= new BattleGameField();
    }

    private function layouts(): BattleGameLayout
    {
        return $this->layoutDomain ??= new BattleGameLayout();
    }

    public function layout_list(int $gameId, int $uid, ?string $slug = null): array
    {
        return $this->layouts()->listForGame($gameId, $this->viewer($uid, $slug));
    }

    /** What the fit page's checks read about a game (from the get() payload's 'Game'). */
    public function fit_context(array $gamePayload): array
    {
        return BattleGameLayout::fitContext($gamePayload);
    }

    public function layout_create(int $gameId, int $uid, string $name, string $kind, ?int $baseFieldId, ?array $grid, ?int $variantId): array
    {
        return $this->layouts()->create($gameId, $uid, $name, $kind, $baseFieldId, $grid, $variantId);
    }

    public function layout_adopt(int $gameId, int $layoutId, int $uid, int $fieldId, array $t, array $tray, ?string $slug, array $acks): array
    {
        return $this->layouts()->adopt($gameId, $layoutId, $uid, $fieldId, $t, $tray, $slug, $acks);
    }

    public function layout_save(int $id, int $uid, string $rawDoc, int $loadedRev): array
    {
        return $this->layouts()->saveDoc($id, $uid, $rawDoc, $loadedRev);
    }

    public function layout_rebase_preview(int $id, int $uid, int $version): array
    {
        return $this->layouts()->previewRebase($id, $uid, $version);
    }

    public function layout_rebase(int $id, int $uid, int $version, string $rawDoc, int $loadedRev): array
    {
        return $this->layouts()->rebase($id, $uid, $version, $rawDoc, $loadedRev);
    }

    public function layout_dismiss_rebase(int $id, int $uid): array
    {
        return $this->layouts()->dismissRebase($id, $uid);
    }

    public function layout_rename(int $id, int $uid, string $name): array
    {
        return $this->layouts()->rename($id, $uid, $name);
    }

    public function layout_reorder(int $gameId, int $uid, array $ids): array
    {
        return $this->layouts()->reorder($gameId, $uid, $ids);
    }

    public function layout_delete(int $id, int $uid): array
    {
        return $this->layouts()->delete($id, $uid);
    }

    public function layout_ack(int $id, int $uid, string $rule, bool $on): array
    {
        return $this->layouts()->ack($id, $uid, $rule, $on);
    }

    public function layout_context(int $id, int $uid): ?array
    {
        return $this->layouts()->editorContext($id, $uid);
    }

    public function layout_row(int $id): ?array
    {
        return $this->layouts()->getRow($id);
    }

    public function field_get_row(int $id): ?array
    {
        return $this->fields()->getRow($id);
    }

    public function field_get_by_slug(string $slug): ?array
    {
        return $this->fields()->getBySlug($slug);
    }

    public function field_can_manage(int $uid, array $row): bool
    {
        return $this->fields()->canManage($uid, $row);
    }

    public function field_owners(int $uid): array
    {
        return $this->fields()->ownersFor($uid);
    }

    public function field_get(int $id, int $uid, ?string $slug = null, ?int $version = null): array
    {
        return $this->fields()->get($id, $uid, $slug, $version);
    }

    public function field_list(array $viewer, array $filters, int $offset, int $limit): array
    {
        return $this->fields()->listFor($viewer, $filters, $offset, $limit);
    }

    public function field_create(int $uid, string $ownerType, int $ownerId, array $meta, string $rawDoc): array
    {
        return $this->fields()->create($uid, $ownerType, $ownerId, $meta, $rawDoc);
    }

    public function field_save(int $id, int $uid, string $rawDoc, int $loadedRev, string $note): array
    {
        return $this->fields()->saveDoc($id, $uid, $rawDoc, $loadedRev, $note);
    }

    public function field_meta(int $id, int $uid, array $meta): array
    {
        return $this->fields()->updateMeta($id, $uid, $meta);
    }

    public function field_rules(int $id, int $uid, array $rules): array
    {
        return $this->fields()->setRules($id, $uid, $rules);
    }

    public function field_visibility(int $id, int $uid, string $visibility): array
    {
        return $this->fields()->setVisibility($id, $uid, $visibility);
    }

    public function field_share_link(int $id, int $uid, string $mode): array
    {
        return $this->fields()->setShareLink($id, $uid, $mode);
    }

    public function field_clone(int $id, int $uid, string $ownerType, int $ownerId, ?string $slug = null): array
    {
        return $this->fields()->cloneField($id, $uid, $ownerType, $ownerId, $slug);
    }

    public function field_transfer(int $id, int $uid, string $ownerType, int $ownerId): array
    {
        return $this->fields()->transfer($id, $uid, $ownerType, $ownerId);
    }

    public function field_delete(int $id, int $uid): array
    {
        return $this->fields()->delete($id, $uid);
    }

    /** The URL of a field's share link. */
    public function field_share_url(string $slug): string
    {
        return (defined('UIR') ? UIR : 'index.php?Route=') . 'BattleGame/f/' . rawurlencode($slug);
    }

    // -----------------------------------------------------------------------
    // CSRF: per-session token for BattleGameAjax POST mutations (X-CSRF-Token)
    // -----------------------------------------------------------------------

    /** Mint the session's battle game CSRF token once, then keep returning it. */
    public function csrf_token(): string
    {
        $token = $this->session->battlegame_csrf;
        if (!is_string($token) || strlen($token) !== 64) {
            $token = bin2hex(random_bytes(32));
            $this->session->battlegame_csrf = $token;
        }
        return $token;
    }

    /** The current session token, or '' when none was minted. Never mints one. */
    public function csrf_current(): string
    {
        $token = $this->session->battlegame_csrf;
        return is_string($token) && strlen($token) === 64 ? $token : '';
    }

    /** True when $presented matches the session token. Never mints one. */
    public function csrf_valid($presented): bool
    {
        $token = $this->csrf_current();
        return $token !== '' && is_string($presented) && hash_equals($token, $presented);
    }
}
