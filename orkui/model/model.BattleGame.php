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

    public function create(int $uid, array $doc): array
    {
        return $this->game()->create($uid, $doc);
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
