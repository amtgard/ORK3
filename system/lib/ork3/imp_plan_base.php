<?php

require_once __DIR__ . '/imp_db.php';

/**
 * Shared helpers for the Marketing Planner lib classes (ImpPlanItem,
 * ImpPlanAsset, ImpPlanChannel, ...). Named without a second dot on purpose:
 * startup.php instantiates `class.X.php` files by name, and a trait cannot be
 * instantiated.
 *
 * Using classes set `global $DB; $this->db = $DB;` in a no-arg constructor and
 * name the actor through setActor() (from ImpDb). Every helper is private, as
 * the planner design §5.0 lays out; nothing here is a service entry point.
 *
 * No constants in this trait: production runs PHP 8.1.
 */
trait ImpPlanBase
{
    use ImpDb;

    /** ImpAccess::checkScopeAt for the actor. $need: ImpAccess::NEED_VIEW | NEED_MANAGE. */
    private function need(int $k, int $p, string $need = ImpAccess::NEED_VIEW): array
    {
        return Ork3::$Lib->impaccess->checkScopeAt($this->actor, $k, $p, $need);
    }

    /** The actor is a manager of [k,p] (officer by climbed authority, or ORK admin). */
    private function isManagerHere(int $k, int $p): bool
    {
        return Ork3::$Lib->impaccess->isManager($this->actor, $k, $p);
    }

    /** Who a new item starts with: the actor, or 0 when they hold no role at [k,p] and so can't be assigned. */
    private function ownerHere(int $k, int $p): int
    {
        return $this->actor > 0 && Ork3::$Lib->impaccess->roleFor($this->actor, $k, $p) !== null ? $this->actor : 0;
    }

    /** The brand hashtags a starter caption ends with (ImpPlanIdea::brandTags); [] without a brand. @return list<string> */
    private function brandTags(int $k, int $p): array
    {
        try {
            $r = (new ImpBrand())->resolve($k, $p, 'member');
        } catch (Throwable $e) {
            return [];
        }
        return ImpPlanIdea::brandTags((array) ($r['Brand']['words']['hashtags'] ?? []));
    }

    /**
     * The exact-scope team of [k,p]: an ork_imp_member row at exactly this
     * scope, an AUTH_CREATE/admin officer row at exactly this park (or this
     * kingdom, for a kingdom-level scope), or an ORK admin. Climbed authority
     * does not count (design Ruling A11).
     */
    private function isExactTeam(int $uid, int $k, int $p): bool
    {
        if ($uid <= 0 || $k < 0 || $p < 0) {
            return false;
        }
        $member = $this->row(
            'SELECT 1 AS hit FROM ' . DB_PREFIX . 'imp_member
              WHERE kingdom_id = :k AND park_id = :p AND mundane_id = :uid LIMIT 1',
            ['k' => $k, 'p' => $p, 'uid' => $uid]
        );
        if ($member !== null) {
            return true;
        }
        $where = null;
        $bind = ['uid' => $uid];
        if ($p > 0) {
            $where = 'park_id = :p';
            $bind['p'] = $p;
        } elseif ($k > 0) {
            $where = 'kingdom_id = :k AND park_id = 0';
            $bind['k'] = $k;
        }
        if ($where !== null) {
            $officer = $this->row(
                'SELECT 1 AS hit FROM ' . DB_PREFIX . "authorization
                  WHERE mundane_id = :uid AND role IN ('create', 'admin') AND unit_id = 0 AND event_id = 0
                    AND {$where} LIMIT 1",
                $bind
            );
            if ($officer !== null) {
                return true;
            }
        }
        return Ork3::$Lib->impaccess->isManager($uid, 0, 0);
    }

    /** One ork_imp_plan_log row; logged_at is UTC, detail a JSON object. */
    private function planLog(string $entity, int $id, string $action, array $detail, int $k, int $p): void
    {
        $json = json_encode((object) $detail, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
        $this->exec(
            'INSERT INTO ' . DB_PREFIX . 'imp_plan_log
                (kingdom_id, park_id, entity, entity_id, action, actor_id, logged_at, detail)
             VALUES (:k, :p, :entity, :id, :action, :actor, :at, :detail)',
            [
                'k' => $k,
                'p' => $p,
                'entity' => $entity,
                'id' => $id,
                'action' => mb_substr($action, 0, 40),
                'actor' => $this->actor,
                'at' => gmdate('Y-m-d H:i:s'),
                'detail' => $json === false ? '{}' : $json,
            ]
        );
    }

    /** A player's persona; '' when unknown. */
    private function personaOf(int $uid): string
    {
        if ($uid <= 0) {
            return '';
        }
        $r = $this->row('SELECT persona FROM ' . DB_PREFIX . 'mundane WHERE mundane_id = :uid', ['uid' => $uid]);
        return $r === null ? '' : trim((string) $r['persona']);
    }

    /** The display name of [k,p] ('Amtgard', the kingdom's or the park's name); '' when it does not resolve. */
    private function scopeName(int $k, int $p): string
    {
        $s = Ork3::$Lib->impaccess->resolveScope(ImpAccess::scopeToken($k, $p));
        return $s === null ? '' : (string) $s['name'];
    }

    /** 'Y-m-d H:i:s' in UTC; a valid override (tests) wins. */
    private function nowUtc(?string $override = null): string
    {
        if ($override !== null && preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $override) === 1) {
            return $override;
        }
        return gmdate('Y-m-d H:i:s');
    }

    /** Strict Y-m-d, a real calendar date, year 2000..2100. */
    private function validDate(string $s): bool
    {
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $s, $m) !== 1) {
            return false;
        }
        $y = (int) $m[1];
        return $y >= 2000 && $y <= 2100 && checkdate((int) $m[2], (int) $m[3], $y);
    }

    /** Strict H:i, 00:00..23:59. */
    private function validTime(string $s): bool
    {
        return preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/', $s) === 1;
    }

    /** Trimmed and cut to $max characters (multibyte safe). */
    private function clip(string $s, int $max): string
    {
        return mb_substr(trim($s), 0, max(0, $max));
    }

    /** The trimmed URL when it parses as http(s) with a host and fits $max; '' otherwise. */
    private function httpUrl(string $s, int $max): string
    {
        $s = trim($s);
        if ($s === '' || mb_strlen($s) > $max || preg_match('/[\s<>"]/', $s) === 1) {
            return '';
        }
        $parts = parse_url($s);
        if (!is_array($parts) || !in_array(strtolower((string) ($parts['scheme'] ?? '')), ['http', 'https'], true)
            || (string) ($parts['host'] ?? '') === '') {
            return '';
        }
        return $s;
    }
}
