<?php

require_once __DIR__ . '/imp_db.php';

/**
 * Shared helpers for the Marketing Planner lib classes (ImpPlanItem,
 * ImpPlanAsset, ImpPlanChannel, ...). Named without a second dot on purpose:
 * startup.php instantiates `class.X.php` files by name, and a trait cannot be
 * instantiated.
 *
 * Using classes set `global $DB; $this->db = $DB;` in a no-arg constructor and
 * name the actor through setActor(). Every helper is private, as the planner
 * design §5.0 lays out; nothing here is a service entry point.
 *
 * No constants in this trait: production runs PHP 8.1.
 */
trait ImpPlanBase
{
    use ImpDb;

    /** Per-actor cache of exact-team answers. @var array<string, bool> */
    private array $exactTeam = [];

    public function setActor(int $uid): void
    {
        $this->actor = $uid;
        $this->exactTeam = [];
    }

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
        return Ork3::$Lib->impaccess->isOrkAdmin($uid);
    }

    /** A private item of [k,p] opens for the exact-scope team, its creator and its assignee (Ruling A11). */
    private function privateOpensFor(array $row, int $uid, int $k, int $p): bool
    {
        if ($uid <= 0) {
            return false;
        }
        if ((int) $row['created_by'] === $uid || (int) $row['assignee_id'] === $uid) {
            return true;
        }
        $key = $uid . ':' . $k . ':' . $p;
        if (!isset($this->exactTeam[$key])) {
            $this->exactTeam[$key] = $this->isExactTeam($uid, $k, $p);
        }
        return $this->exactTeam[$key];
    }

    /** The actor sees this item row of [k,p] in full (it is not private, or opens for them). */
    private function canSeeItem(array $row, int $k, int $p): bool
    {
        return (int) $row['is_private'] !== 1 || $this->privateOpensFor($row, $this->actor, $k, $p);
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

    /** The scope's default post time ('H:i'); the built-in default when the actor can't read its settings. */
    private function defaultTime(int $k, int $p): string
    {
        $ch = new ImpPlanChannel();
        $ch->setActor($this->actor);
        return (string) ($ch->settings($k, $p)['Settings']['DefaultPostTime'] ?? ImpPlanChannel::DEFAULT_POST_TIME);
    }

    /** Status 1 with Conflict, By, At (UTC) and the current Version; $what names the thing that changed. */
    private function conflict(array $row, string $what = 'this'): array
    {
        $by = $this->personaOf((int) $row['updated_by']);
        $by = $by !== '' ? $by : 'Someone';
        $at = (string) $row['updated_at'];
        $ts = strtotime($at . ' UTC');
        $secs = $ts === false ? 0 : max(0, time() - $ts);
        if ($secs < 60) {
            $ago = 'a moment';
        } elseif ($secs < 3600) {
            $n = intdiv($secs, 60);
            $ago = $n . ' minute' . ($n === 1 ? '' : 's');
        } elseif ($secs < 86400) {
            $n = intdiv($secs, 3600);
            $ago = $n . ' hour' . ($n === 1 ? '' : 's');
        } else {
            $n = intdiv($secs, 86400);
            $ago = $n . ' day' . ($n === 1 ? '' : 's');
        }
        return [
            'Status' => 1,
            'Error' => $by . ' changed ' . $what . ' ' . $ago . ' ago.',
            'Conflict' => true,
            'By' => $by,
            'At' => $at,
            'Version' => (int) $row['version'],
        ];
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
    private static function validDate(string $s): bool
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
    private static function httpUrl(string $s, int $max): string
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

    /** Whole days from $a to $b (both Y-m-d); negative when $b is earlier. */
    private static function daysBetween(string $a, string $b): int
    {
        $da = new DateTimeImmutable($a . ' 00:00:00', new DateTimeZone('UTC'));
        $db = new DateTimeImmutable($b . ' 00:00:00', new DateTimeZone('UTC'));
        return (int) $da->diff($db)->format('%r%a');
    }

    /** $date (Y-m-d) plus $days whole days; '' when $date is not a date. */
    private static function addDays(string $date, int $days): string
    {
        $d = DateTimeImmutable::createFromFormat('!Y-m-d', $date, new DateTimeZone('UTC'));
        return $d === false ? '' : $d->modify(($days >= 0 ? '+' : '') . $days . ' days')->format('Y-m-d');
    }
}
