<?php

require_once __DIR__ . '/imp_db.php';

/**
 * IMP photo albums: a named set of photos in one scope's library, usually one
 * event's. An album belongs to a scope and holds only photos that scope owns;
 * a photo is in at most one album.
 *
 * An album never widens who sees a photo. Every list and count here covers
 * only the active photos visible from the viewer's scope (ImpPhoto::
 * visibleSql()), and an album with none of those is not listed, so a group's
 * album names travel exactly as far as its shared photos do.
 */
class ImpAlbum
{
    use ImpDb;

    public const NAME_MAX = 120;

    /** Which occurrences the upload page offers: this far back, and this far ahead. */
    public const EVENT_DAYS_BACK = 120;
    public const EVENT_DAYS_AHEAD = 7;

    private const EVENT_LIMIT = 30;
    private const LIST_LIMIT = 200;

    /** ork_imp_album.album_date for "no date". */
    private const NO_DATE = '1000-01-01';

    private const E_UNKNOWN = 'That album could not be found.';
    private const E_SAVE = "The album couldn't be saved. Please try again.";

    public function __construct()
    {
        global $DB;
        $this->db = $DB;
    }

    // -----------------------------------------------------------------------
    // Read
    // -----------------------------------------------------------------------

    /**
     * Albums with a photo visible from [k,p], newest first: AlbumId, Name,
     * Date ('Y-m-d' or ''), EventId, Count, CoverId, OwnerToken, CanRename.
     * $eventId > 0 keeps that event's albums only.
     *
     * @return array{Status:int, Error:string, Albums: list<array<string, mixed>>}
     */
    public function visible(int $k, int $p, int $eventId = 0): array
    {
        $gate = Ork3::$Lib->impaccess->checkScopeAt($this->actor, $k, $p, ImpAccess::NEED_LIBRARY);
        if ((int) $gate['Status'] !== 0) {
            return ['Status' => (int) $gate['Status'], 'Error' => (string) $gate['Error'], 'Albums' => []];
        }
        $px = DB_PREFIX;
        [$visible, $bind] = Ork3::$Lib->impphoto->visibleSql($k, $p);
        $event = $eventId > 0 ? "AND a.event_id = {$eventId}" : '';
        $limit = self::LIST_LIMIT;
        $rows = $this->rows(
            "SELECT a.imp_album_id, a.kingdom_id, a.park_id, a.name, a.event_id, a.album_date, a.created_by,
                    COUNT(*) AS n, MIN(ph.imp_photo_id) AS cover_id, MAX(ph.created_at) AS last_at
               FROM {$px}imp_album a
               JOIN {$px}imp_album_photo ap ON ap.imp_album_id = a.imp_album_id
               JOIN {$px}imp_photo ph ON ph.imp_photo_id = ap.imp_photo_id
              WHERE ph.status = 'active' AND ({$visible}) {$event}
              GROUP BY a.imp_album_id
              ORDER BY last_at DESC, a.imp_album_id DESC
              LIMIT {$limit}",
            $bind
        );
        $managed = [];
        $out = [];
        foreach ($rows as $r) {
            $ok = (int) $r['kingdom_id'];
            $op = (int) $r['park_id'];
            $token = ImpAccess::scopeToken($ok, $op);
            $managed[$token] ??= Ork3::$Lib->impaccess->isManager($this->actor, $ok, $op);
            $out[] = [
                'AlbumId' => (int) $r['imp_album_id'],
                'Name' => (string) $r['name'],
                'Date' => self::day((string) $r['album_date']),
                'EventId' => (int) $r['event_id'],
                'Count' => (int) $r['n'],
                'CoverId' => (int) $r['cover_id'],
                'OwnerToken' => $token,
                'CanRename' => $managed[$token] || (int) $r['created_by'] === $this->actor,
            ];
        }
        return $this->ok(['Albums' => $out]);
    }

    /**
     * What an uploader at [k,p] can file photos under: Events (occurrences
     * hosted by the group, or for a park also by its kingdom, that started
     * recently or start this week; latest first) and Albums (the group's own).
     * Next is the number the next photo in it takes ("Rift War 13").
     *
     * @return array{Status:int, Error:string, Events?: list<array<string, mixed>>, Albums?: list<array<string, mixed>>}
     */
    public function choices(int $k, int $p): array
    {
        $gate = Ork3::$Lib->impaccess->checkScopeAt($this->actor, $k, $p, ImpAccess::NEED_LIBRARY);
        if ((int) $gate['Status'] !== 0) {
            return ['Status' => (int) $gate['Status'], 'Error' => (string) $gate['Error']];
        }
        $px = DB_PREFIX;
        $limit = self::LIST_LIMIT;
        $albums = [];
        $byDetail = [];
        foreach ($this->rows(
            "SELECT a.imp_album_id, a.name, a.album_date, a.event_id, a.event_calendardetail_id, COUNT(ap.imp_photo_id) AS n
               FROM {$px}imp_album a
               LEFT JOIN {$px}imp_album_photo ap ON ap.imp_album_id = a.imp_album_id
              WHERE a.kingdom_id = :k AND a.park_id = :p
              GROUP BY a.imp_album_id
              ORDER BY a.imp_album_id DESC
              LIMIT {$limit}",
            ['k' => $k, 'p' => $p]
        ) as $r) {
            $row = ['AlbumId' => (int) $r['imp_album_id'], 'Name' => (string) $r['name'],
                'Date' => self::day((string) $r['album_date']), 'Next' => (int) $r['n'] + 1, 'EventId' => (int) $r['event_id']];
            $albums[] = $row;
            if ((int) $r['event_calendardetail_id'] > 0) {
                $byDetail[(int) $r['event_calendardetail_id']] = $row;
            }
        }
        $events = [];
        foreach ($this->eventRows($k, $p) as $e) {
            // An occurrence that already has an album is listed once, as that album.
            if (isset($byDetail[(int) $e['event_calendardetail_id']])) {
                continue;
            }
            $events[] = [
                'EventId' => (int) $e['event_id'],
                'DetailId' => (int) $e['event_calendardetail_id'],
                'Name' => (string) $e['name'],
                'Date' => substr((string) $e['event_start'], 0, 10),
                'Next' => 1,
            ];
        }
        return $this->ok(['Events' => $events, 'Albums' => $albums]);
    }

    /**
     * The occurrences a player may donate photos of to [k,p]: the uploader's
     * list without the ones still to come. Event names and dates are public, so
     * no role is asked. Next as in choices().
     *
     * @return list<array{EventId:int, DetailId:int, Name:string, Date:string, Next:int}>
     */
    public function donorEvents(int $k, int $p): array
    {
        $next = [];
        foreach ($this->rows(
            'SELECT a.event_calendardetail_id AS d, COUNT(ap.imp_photo_id) AS n FROM ' . DB_PREFIX . 'imp_album a
               LEFT JOIN ' . DB_PREFIX . 'imp_album_photo ap ON ap.imp_album_id = a.imp_album_id
              WHERE a.kingdom_id = :k AND a.park_id = :p AND a.event_calendardetail_id > 0 GROUP BY a.event_calendardetail_id',
            ['k' => $k, 'p' => $p]
        ) as $r) {
            $next[(int) $r['d']] = (int) $r['n'] + 1;
        }
        $today = date('Y-m-d');
        $out = [];
        foreach ($this->eventRows($k, $p) as $e) {
            $day = substr((string) $e['event_start'], 0, 10);
            if ($day <= $today) {
                $d = (int) $e['event_calendardetail_id'];
                $out[] = ['EventId' => (int) $e['event_id'], 'DetailId' => $d, 'Name' => (string) $e['name'], 'Date' => $day, 'Next' => $next[$d] ?? 1];
            }
        }
        return $out;
    }

    /**
     * The event page's photo link: how many photos of the event are visible
     * from [k,p], and whether an occurrence began recently enough that
     * someone may have photos to add.
     *
     * @return array{Count:int, Recent:bool}
     */
    public function eventState(int $eventId, int $k, int $p): array
    {
        $n = 0;
        foreach ($this->visible($k, $p, $eventId)['Albums'] as $a) {
            $n += $a['Count'];
        }
        $recent = $this->row(
            'SELECT event_calendardetail_id FROM ' . DB_PREFIX . 'event_calendardetail
              WHERE event_id = ' . $eventId . ' AND event_start <= NOW()
                AND event_start >= NOW() - INTERVAL ' . self::EVENT_DAYS_BACK . ' DAY LIMIT 1'
        );
        return ['Count' => $n, 'Recent' => $recent !== null];
    }

    /** ['AlbumId', 'Name'] of the album a photo is in, or null. */
    public function ofPhoto(int $photoId): ?array
    {
        $px = DB_PREFIX;
        $r = $this->row(
            "SELECT a.imp_album_id, a.name FROM {$px}imp_album_photo ap
               JOIN {$px}imp_album a ON a.imp_album_id = ap.imp_album_id
              WHERE ap.imp_photo_id = {$photoId}"
        );
        return $r === null ? null : ['AlbumId' => (int) $r['imp_album_id'], 'Name' => (string) $r['name']];
    }

    /** Is $albumId an album of exactly [k,p]? */
    public function belongsTo(int $albumId, int $k, int $p): bool
    {
        $a = $this->albumRow($albumId);
        return $a !== null && (int) $a['kingdom_id'] === $k && (int) $a['park_id'] === $p;
    }

    // -----------------------------------------------------------------------
    // Write
    // -----------------------------------------------------------------------

    /**
     * The album at [k,p] for an event occurrence, or with a name, created when
     * there is none. Anyone who may upload at [k,p] may call it.
     *
     * $in: EventId + DetailId (the album takes the event's name and day), or Name.
     */
    public function ensure(int $k, int $p, array $in): array
    {
        $gate = Ork3::$Lib->impaccess->checkScopeAt($this->actor, $k, $p, ImpAccess::NEED_LIBRARY);
        if ((int) $gate['Status'] !== 0) {
            return ['Status' => (int) $gate['Status'], 'Error' => (string) $gate['Error']];
        }
        $eventId = (int) ($in['EventId'] ?? 0);
        $detailId = (int) ($in['DetailId'] ?? 0);
        $name = $this->clean((string) ($in['Name'] ?? ''));
        $date = self::NO_DATE;
        if ($eventId > 0 || $detailId > 0) {
            $hit = null;
            foreach ($this->eventRows($k, $p) as $e) {
                if ((int) $e['event_calendardetail_id'] === $detailId && (int) $e['event_id'] === $eventId) {
                    $hit = $e;
                }
            }
            if ($hit === null) {
                return $this->fail('That event could not be found.');
            }
            $name = $this->clean((string) $hit['name']);
            $date = substr((string) $hit['event_start'], 0, 10);
        }
        if ($name === '') {
            return $this->fail('Name the album.');
        }
        $row = $this->findOrStart($k, $p, $eventId, $detailId, $name, $date);
        return $row === null ? $this->fail(self::E_SAVE)
            : $this->ok(['AlbumId' => (int) $row['imp_album_id'], 'Name' => (string) $row['name']]);
    }

    /**
     * The album of an event occurrence at [k,p], started when there is none: its
     * id, or 0. For ImpDonation, which has checked the decision; unlike ensure()
     * the event may be any age, since a donation can wait.
     */
    public function forOccurrence(int $k, int $p, int $eventId, int $detailId): int
    {
        $px = DB_PREFIX;
        $e = $this->row(
            "SELECT e.name, cd.event_start FROM {$px}event e JOIN {$px}event_calendardetail cd ON cd.event_id = e.event_id
              WHERE e.event_id = :e AND cd.event_calendardetail_id = :d",
            ['e' => $eventId, 'd' => $detailId]
        );
        $name = $e === null ? '' : $this->clean((string) $e['name']);
        $row = $name === '' ? null : $this->findOrStart($k, $p, $eventId, $detailId, $name, substr((string) $e['event_start'], 0, 10));
        return $row === null ? 0 : (int) $row['imp_album_id'];
    }

    /** @return array<string, mixed>|null imp_album_id and name of the occurrence's album, else of the album with this name */
    private function findOrStart(int $k, int $p, int $eventId, int $detailId, string $name, string $date): ?array
    {
        $find = fn (): ?array => $detailId > 0
            ? $this->row(
                'SELECT imp_album_id, name FROM ' . DB_PREFIX . 'imp_album
                  WHERE kingdom_id = :k AND park_id = :p AND event_calendardetail_id = :d ORDER BY imp_album_id LIMIT 1',
                ['k' => $k, 'p' => $p, 'd' => $detailId]
            )
            : $this->row(
                'SELECT imp_album_id, name FROM ' . DB_PREFIX . 'imp_album
                  WHERE kingdom_id = :k AND park_id = :p AND event_calendardetail_id = 0 AND name = :name ORDER BY imp_album_id LIMIT 1',
                ['k' => $k, 'p' => $p, 'name' => $name]
            );
        $row = $find();
        if ($row === null) {
            $this->exec(
                'INSERT INTO ' . DB_PREFIX . 'imp_album
                 (kingdom_id, park_id, name, event_id, event_calendardetail_id, album_date, created_by, created_at, updated_at)
                 VALUES (:k, :p, :name, :e, :d, :day, :uid, NOW(), NOW())',
                ['k' => $k, 'p' => $p, 'name' => $name, 'e' => $eventId, 'd' => $detailId, 'day' => $date, 'uid' => $this->actor]
            );
            // The lowest id wins, so two people starting the same album at once share it.
            $row = $find();
        }
        return $row;
    }

    /** Rename an album: its creator while they still hold a role there, or a manager of its scope. */
    public function rename(int $albumId, string $name): array
    {
        $a = $this->albumRow($albumId);
        if ($a === null) {
            return $this->fail(self::E_UNKNOWN);
        }
        $gate = Ork3::$Lib->impaccess->checkScopeAt($this->actor, (int) $a['kingdom_id'], (int) $a['park_id'], ImpAccess::NEED_LIBRARY);
        if ((int) $gate['Status'] !== 0 || ((string) ($gate['Role'] ?? '') !== 'manager' && (int) $a['created_by'] !== $this->actor)) {
            return $this->denied('Only the person who started this album or an officer can rename it.');
        }
        $name = $this->clean($name);
        if ($name === '') {
            return $this->fail('Name the album.');
        }
        if (!$this->exec(
            'UPDATE ' . DB_PREFIX . 'imp_album SET name = :name, updated_at = NOW() WHERE imp_album_id = ' . $albumId,
            ['name' => $name]
        )) {
            return $this->fail(self::E_SAVE);
        }
        $this->audit('renameAlbum', ['imp_album_id' => $albumId], 'imp_album', $albumId, ['name' => (string) $a['name']], ['name' => $name]);
        return $this->ok(['AlbumId' => $albumId, 'Name' => $name]);
    }

    /**
     * File a photo under an album (0 = no album). ImpPhoto calls it after its
     * own permission checks, with an album it has checked with belongsTo().
     */
    public function place(int $photoId, int $albumId): bool
    {
        $px = DB_PREFIX;
        if ($albumId <= 0) {
            return $this->exec("DELETE FROM {$px}imp_album_photo WHERE imp_photo_id = {$photoId}");
        }
        return $this->exec(
            "INSERT INTO {$px}imp_album_photo (imp_photo_id, imp_album_id, added_by, added_at)
             VALUES (:ph, :al, :uid, NOW())
             ON DUPLICATE KEY UPDATE imp_album_id = VALUES(imp_album_id), added_by = VALUES(added_by), added_at = VALUES(added_at)",
            ['ph' => $photoId, 'al' => $albumId, 'uid' => $this->actor]
        );
    }

    // -----------------------------------------------------------------------
    // Internals
    // -----------------------------------------------------------------------

    /** @return list<array<string, mixed>> published occurrences an uploader at [k,p] may name, latest first */
    private function eventRows(int $k, int $p): array
    {
        if ($k <= 0) {
            return [];
        }
        $px = DB_PREFIX;
        // Two indexed reads instead of an OR across kingdom and park hosts.
        $hosts = ['e.park_id = 0 AND e.kingdom_id = ' . $k];
        if ($p > 0) {
            $hosts[] = 'e.park_id = ' . $p;
        }
        $rows = [];
        foreach ($hosts as $host) {
            $rows = array_merge($rows, $this->rows(
                "SELECT e.event_id, e.name, cd.event_calendardetail_id, cd.event_start
                   FROM {$px}event e
                   JOIN {$px}event_calendardetail cd ON cd.event_id = e.event_id
                  WHERE {$host} AND (e.status IS NULL OR e.status = 'published')
                    AND cd.event_start >= CURDATE() - INTERVAL " . self::EVENT_DAYS_BACK . ' DAY
                    AND cd.event_start < CURDATE() + INTERVAL ' . (self::EVENT_DAYS_AHEAD + 1) . ' DAY
                  ORDER BY cd.event_start DESC LIMIT ' . self::EVENT_LIMIT
            ));
        }
        usort($rows, static fn (array $a, array $b): int => strcmp((string) $b['event_start'], (string) $a['event_start']));
        return array_slice($rows, 0, self::EVENT_LIMIT);
    }

    /** @return array<string, mixed>|null */
    private function albumRow(int $albumId): ?array
    {
        return $albumId <= 0 ? null : $this->row(
            'SELECT imp_album_id, kingdom_id, park_id, name, created_by FROM ' . DB_PREFIX . 'imp_album WHERE imp_album_id = ' . $albumId
        );
    }

    private function clean(string $s): string
    {
        return trim(mb_substr(trim((string) preg_replace('/\s+/u', ' ', $s)), 0, self::NAME_MAX));
    }

    private static function day(string $ymd): string
    {
        return $ymd === self::NO_DATE ? '' : $ymd;
    }
}
