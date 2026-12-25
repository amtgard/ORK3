<?php

/**
 * ImpSuite's cross-module hooks: the takedown push, the park-transfer loop,
 * profile links and event actions (part of class ImpSuite; see
 * class.ImpSuite.php). Named without a second dot on purpose: startup.php
 * instantiates `class.X.php` files by name, and a trait cannot be
 * instantiated.
 *
 * Providers are shared Ork3::$Lib singletons, so every call here sets the
 * provider's actor to the suite's actor and restores the previous one
 * afterwards (the rule ask() follows).
 */
trait ImpSuiteHooks
{
    /**
     * Profile-link keys a provider may answer (Plan Ruling P17). A static
     * property, not a constant: production runs PHP 8.1, where traits
     * cannot declare constants.
     */
    private static array $profileLinkKeys = ['press', 'downloads', 'brand'];

    /**
     * A library photo changed status (hidden, removed, active); tell every
     * shipped provider through ask(). Never throws: a takedown is never
     * blocked by a module.
     */
    public function photoStatusChanged(int $photoId, string $status): void
    {
        foreach (self::shippedKeys() as $key) {
            try {
                $this->ask($key, 'suitePhotoStatus', [$photoId, $status], null);
            } catch (Throwable $e) {
                error_log('ImpSuite::photoStatusChanged: ' . $key . ': ' . $e->getMessage());
            }
        }
    }

    /**
     * A library photo's credit was corrected (ImpPhoto::correctCredit, after
     * the write); tell every shipped provider that has suitePhotoCredit
     * through ask(). Never throws: a correction is never blocked by a module.
     */
    public function photoCreditChanged(int $photoId): void
    {
        foreach (self::shippedKeys() as $key) {
            try {
                $this->ask($key, 'suitePhotoCredit', [$photoId], null);
            } catch (Throwable $e) {
                error_log('ImpSuite::photoCreditChanged: ' . $key . ': ' . $e->getMessage());
            }
        }
    }

    /**
     * How many module rows a park would carry into $newKingdomId: the sum of
     * every shipped provider's suiteParkRows(). Not through ask(): a throw
     * propagates, and the caller (ImpAccess::onParkTransferred) decides.
     */
    public function parkRows(int $parkId, int $newKingdomId): int
    {
        $n = 0;
        foreach ($this->parkProviders('suiteParkRows') as $obj) {
            $n += (int) $this->asSuiteActor($obj, static fn () => $obj->suiteParkRows($parkId, $newKingdomId));
        }
        return $n;
    }

    /**
     * A park moved kingdoms; every shipped provider re-homes its rows. false
     * on the first provider that answers false or throws (logged); the
     * caller's transaction then rolls every Marketing row of the park back.
     */
    public function parkTransferred(int $parkId, int $newKingdomId): bool
    {
        foreach ($this->parkProviders('suiteParkTransferred') as $key => $obj) {
            try {
                $ok = $this->asSuiteActor($obj, static fn () => $obj->suiteParkTransferred($parkId, $newKingdomId));
            } catch (Throwable $e) {
                error_log('ImpSuite::parkTransferred: ' . self::MODULES[$key]['provider'] . ' failed for park '
                    . $parkId . ': ' . $e->getMessage());
                return false;
            }
            if ($ok !== true) {
                error_log('ImpSuite::parkTransferred: ' . self::MODULES[$key]['provider'] . ' refused park ' . $parkId);
                return false;
            }
        }
        return true;
    }

    /**
     * Rows for the kingdom/park profile: ['Key', 'Label', 'Icon', 'Route'],
     * the Press Kit's first, then Brand's. A row without one of the four
     * keys, or with an unknown Key, is dropped. Works with no actor.
     */
    public function profileLinks(int $k, int $p, int $uid): array
    {
        $out = [];
        foreach (['press', 'brand'] as $key) {
            $rows = $this->ask($key, 'suiteProfileLinks', [$k, $p, $uid], []);
            if (!is_array($rows)) {
                continue;
            }
            foreach ($rows as $row) {
                if (!is_array($row)) {
                    continue;
                }
                $keep = true;
                foreach (['Key', 'Label', 'Icon', 'Route'] as $f) {
                    if (!isset($row[$f]) || !is_scalar($row[$f]) || (string) $row[$f] === '') {
                        $keep = false;
                        break;
                    }
                }
                if (!$keep || !in_array((string) $row['Key'], self::$profileLinkKeys, true)) {
                    continue;
                }
                $out[] = [
                    'Key' => (string) $row['Key'],
                    'Label' => (string) $row['Label'],
                    'Icon' => (string) $row['Icon'],
                    'Route' => (string) $row['Route'],
                ];
            }
        }
        return $out;
    }

    /**
     * The event page's Promote menu rows for the actor. [] unless the event's
     * host scope (its park, else its kingdom) has Marketing on and the actor
     * holds a role there; a draft event needs a manager. Only shipped
     * modules are listed, in the order plan, post, flyer; then the event's
     * photos: the library filtered to them, or the upload page while there are
     * none and an occurrence began recently.
     *
     * @return list<array{Key:string, Label:string, Icon:string, Route:string}>
     */
    public function eventActions(int $eventId): array
    {
        if ($eventId <= 0 || $this->actor <= 0) {
            return [];
        }
        $px = DB_PREFIX;
        $ev = $this->row(
            "SELECT e.kingdom_id, e.park_id, e.status, COALESCE(pk.kingdom_id, 0) AS park_kingdom_id
               FROM {$px}event e
               LEFT JOIN {$px}park pk ON pk.park_id = e.park_id AND e.park_id > 0
              WHERE e.event_id = :id",
            ['id' => $eventId]
        );
        if ($ev === null) {
            return [];
        }
        $p = (int) $ev['park_id'];
        // A park scope uses the park's own kingdom.
        $k = $p > 0 ? (int) $ev['park_kingdom_id'] : (int) $ev['kingdom_id'];
        if ($k <= 0) {
            return [];
        }
        $access = Ork3::$Lib->impaccess;
        if (!$access->isEnabled($k, $p)) {
            return [];
        }
        $role = $access->roleFor($this->actor, $k, $p);
        if ($role === null || ((string) $ev['status'] === 'draft' && $role !== 'manager')) {
            return [];
        }
        $token = ImpAccess::scopeToken($k, $p);
        $rows = [
            ['plan', 'Plan promotion', 'fa-calendar-plus', 'planner', ['event' => $eventId]],
            ['post', 'Make a post', 'fa-wand-magic-sparkles', 'image', ['event' => $eventId]],
            ['flyer', 'Make a flyer', 'fa-print', 'print', ['event' => $eventId, 'job' => 'event_poster']],
        ];
        $albums = Ork3::$Lib->impalbum;
        $photos = $this->asSuiteActor($albums, static fn (): array => $albums->eventState($eventId, $k, $p));
        if ($photos['Count'] > 0) {
            $rows[] = ['photos', 'Photos from this event (' . $photos['Count'] . ')', 'fa-images', 'library', ['event' => $eventId]];
        } elseif ($photos['Recent']) {
            $rows[] = ['photos', 'Add photos from this event', 'fa-images', 'library', ['event' => $eventId], 'upload'];
        }
        $out = [];
        foreach ($rows as $row) {
            [$key, $label, $icon, $module, $query] = $row;
            $route = self::route($module, $token, $query, $row[5] ?? '');
            if ($route !== '') {
                $out[] = ['Key' => $key, 'Label' => $label, 'Icon' => $icon, 'Route' => $route];
            }
        }
        return $out;
    }

    /** @return array<string, object> module key => shipped provider object that has $method */
    private function parkProviders(string $method): array
    {
        $out = [];
        foreach (self::shippedKeys() as $key) {
            $obj = $this->provider($key);
            if ($obj !== null && method_exists($obj, $method)) {
                $out[$key] = $obj;
            }
        }
        return $out;
    }

    /** Run $fn with the provider acting as the suite's actor; its previous actor comes back afterwards. */
    private function asSuiteActor(object $obj, callable $fn)
    {
        $restore = method_exists($obj, 'actor') && method_exists($obj, 'setActor');
        $prev = $restore ? (int) $obj->actor() : 0;
        try {
            if (method_exists($obj, 'setActor')) {
                $obj->setActor($this->actor);
            }
            return $fn();
        } finally {
            if ($restore) {
                $obj->setActor($prev);
            }
        }
    }
}
