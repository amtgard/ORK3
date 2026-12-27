<?php

declare(strict_types=1);

/**
 * Rows for the R-07 weather tests: a kingdom and park with coordinates, a park day on a chosen date, a cached
 * `ork_park_weather` row (a hot week, so the day carries an Extreme heat warning), one published event and one
 * draft event starting tomorrow (P2-28). Nothing here calls an upstream weather service. Seed through
 * ApiFactsFixture; cleanup() removes the park_weather rows, which the generic fixture cannot track (its key is
 * not auto-increment), and the rest through ApiFactsFixture::cleanup().
 */
final class WeatherReadFixture
{
    public int $kingdom;
    public int $park;
    public int $quietPark;     // active, coordinates, a park day on the date, NO weather row
    public int $creator;       // owner (mundane_id) of the draft event
    public int $publishedEvent;
    public int $draftEvent;
    public int $publishedOccurrence;
    public int $draftOccurrence;
    public string $date;       // the park-day date: two days ahead
    public string $tag;
    /** @var list<int> */
    private array $weatherParks = [];

    public function __construct(private readonly PDO $pdo, private readonly ApiFactsFixture $fx)
    {
        $this->tag = bin2hex(random_bytes(3));
        $this->date = date('Y-m-d', time() + 2 * 86400);
    }

    public function seed(): void
    {
        $t = $this->tag;
        $this->kingdom = $this->fx->insert('kingdom', ['name' => "WXK$t", 'abbreviation' => 'WX', 'parent_kingdom_id' => 0, 'active' => 'Active']);
        $coords = ['latitude' => 44.97, 'longitude' => -93.26];
        $this->park = $this->fx->insert('park', ['kingdom_id' => $this->kingdom, 'name' => "WXpark$t", 'abbreviation' => 'WP', 'active' => 'Active'] + $coords);
        $this->quietPark = $this->fx->insert('park', ['kingdom_id' => $this->kingdom, 'name' => "WXquiet$t", 'abbreviation' => 'WQ', 'active' => 'Active'] + $coords);
        $dow = date('l', strtotime($this->date));
        foreach ([$this->park, $this->quietPark] as $p) {
            $this->fx->insert('parkday', ['park_id' => $p, 'recurrence' => 'weekly', 'week_day' => $dow, 'time' => '13:30:00', 'purpose' => 'park-day', 'description' => 'WX note', 'online' => 0]);
        }
        $this->weather($this->park, 105.0);

        $this->creator = $this->fx->player(['kingdom_id' => $this->kingdom, 'park_id' => $this->park]);
        $tomorrow = date('Y-m-d', time() + 86400);
        $this->publishedEvent = $this->fx->insert('event', ['kingdom_id' => $this->kingdom, 'park_id' => $this->park, 'mundane_id' => $this->creator, 'name' => "WXpub$t", 'status' => 'published']);
        $this->draftEvent = $this->fx->insert('event', ['kingdom_id' => $this->kingdom, 'park_id' => $this->park, 'mundane_id' => $this->creator, 'name' => "WXdraft$t", 'status' => 'draft']);
        $this->publishedOccurrence = $this->occurrence($this->publishedEvent, $tomorrow);
        $this->draftOccurrence = $this->occurrence($this->draftEvent, $tomorrow);
    }

    /** A park_weather row whose daily block covers today to today+6 with the given apparent high on $this->date. */
    private function weather(int $parkId, float $apparentHigh): void
    {
        $days = $codes = $hi = $lo = $ahi = $alo = $uv = $gust = $pp = [];
        for ($i = 0; $i < 7; $i++) {
            $d = date('Y-m-d', time() + $i * 86400);
            $days[] = $d;
            $codes[] = 3;
            $hi[] = 71.5;
            $lo[] = 48.2;
            $ahi[] = $d === $this->date ? $apparentHigh : 73.0;
            $alo[] = 46.9;
            $uv[] = 5.4;
            $gust[] = 21.3;
            $pp[] = 20;
        }
        $json = json_encode(['daily' => [
            'time' => $days, 'weather_code' => $codes, 'temperature_2m_max' => $hi, 'temperature_2m_min' => $lo,
            'apparent_temperature_max' => $ahi, 'apparent_temperature_min' => $alo, 'uv_index_max' => $uv,
            'wind_gusts_10m_max' => $gust, 'precipitation_probability_max' => $pp,
        ]]);
        $this->pdo->prepare('DELETE FROM ' . DB_PREFIX . 'park_weather WHERE park_id = ?')->execute([$parkId]);
        $this->pdo->prepare('INSERT INTO ' . DB_PREFIX . 'park_weather (park_id, fetched_at, forecast_json) VALUES (?, ?, ?)')
            ->execute([$parkId, date('Y-m-d H:i:s'), $json]);
        $this->weatherParks[] = $parkId;
    }

    private function occurrence(int $eventId, string $day): int
    {
        return $this->fx->insert('event_calendardetail', ['event_id' => $eventId, 'event_start' => "$day 10:00:00", 'event_end' => "$day 18:00:00", 'current' => 1]);
    }

    /** The cached row of a park as one comparable string (read purity). */
    public function weatherRow(int $parkId): string
    {
        $st = $this->pdo->prepare('SELECT CONCAT_WS("|", fetched_at, MD5(forecast_json)) FROM ' . DB_PREFIX . 'park_weather WHERE park_id = ?');
        $st->execute([$parkId]);
        return (string) $st->fetchColumn();
    }

    public function cleanup(): void
    {
        foreach ($this->weatherParks as $p) {
            $this->pdo->prepare('DELETE FROM ' . DB_PREFIX . 'park_weather WHERE park_id = ?')->execute([$p]);
        }
        $this->weatherParks = [];
    }
}

/**
 * In-memory stand-in for the Memcached client behind Ghettocache: remembers what is stored and every key asked
 * for, so a test can pin the archive cache key and pre-load an archive answer without any network.
 */
final class ArchiveTestMemcache
{
    /** @var array<string,mixed> */
    public array $store = [];
    /** @var list<string> */
    public array $gets = [];

    public function addServer($host, $port): bool
    {
        return true;
    }

    public function get(string $key): mixed
    {
        $this->gets[] = $key;
        return array_key_exists($key, $this->store) ? $this->store[$key] : false;
    }

    public function set(string $key, mixed $value, int $expiration = 0): bool
    {
        $this->store[$key] = $value;
        return true;
    }

    public function add(string $key, mixed $value, int $expiration = 0): bool
    {
        return !array_key_exists($key, $this->store) && $this->set($key, $value, $expiration);
    }

    public function increment(string $key, int $offset = 1): int|false
    {
        return array_key_exists($key, $this->store) ? $this->store[$key] = (int) $this->store[$key] + $offset : false;
    }

    public function delete(string $key): bool
    {
        unset($this->store[$key]);
        return true;
    }
}
