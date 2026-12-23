<?php

/**
 * The one clock the voting module uses.
 *
 * Every voting date is STORED in UTC and ENTERED/SHOWN in the voting time zone.
 * No voting query uses the database's NOW(), and nothing here depends on the
 * app-wide date_default_timezone_set(), so an election opens and closes at the
 * moment the page says it does whatever the servers are set to.
 *
 * To change the zone, define VOTING_TIMEZONE in config.php (any PHP zone name),
 * or change DEFAULT_ZONE. Because dates are stored in UTC, a change never moves
 * an election that already exists: the same moment is just written in the new
 * zone.
 */
class VotingClock
{
    public const DEFAULT_ZONE = 'America/New_York';

    /** Unix time to report instead of the real one (tests only). */
    private static ?int $frozen = null;

    public static function zoneName(): string
    {
        $name = defined('VOTING_TIMEZONE') ? (string) constant('VOTING_TIMEZONE') : self::DEFAULT_ZONE;
        return in_array($name, DateTimeZone::listIdentifiers(), true) ? $name : self::DEFAULT_ZONE;
    }

    private static function zone(): DateTimeZone
    {
        return new DateTimeZone(self::zoneName());
    }

    private static function utc(): DateTimeZone
    {
        return new DateTimeZone('UTC');
    }

    /** Pin the clock (Unix time), or pass null to go back to real time. Tests only. */
    public static function freeze(?int $timestamp): void
    {
        self::$frozen = $timestamp;
    }

    public static function timestamp(): int
    {
        return self::$frozen ?? time();
    }

    /** Now, in the stored format. */
    public static function now(): string
    {
        return gmdate('Y-m-d H:i:s', self::timestamp());
    }

    /**
     * What an officer typed ("2027-01-05T20:00", "2027-01-05 20:00") read as
     * voting-zone time and returned in the stored format, or null when it is
     * not a real date and time.
     */
    public static function fromInput($value): ?string
    {
        $value = trim(str_replace('T', ' ', (string) $value));
        if (!preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}(:\d{2})?$/', $value)) {
            return null;
        }
        $format = strlen($value) > 16 ? '!Y-m-d H:i:s' : '!Y-m-d H:i';
        $date   = DateTimeImmutable::createFromFormat($format, $value, self::zone());
        $errors = DateTimeImmutable::getLastErrors();
        if ($date === false || ($errors && ($errors['warning_count'] > 0 || $errors['error_count'] > 0))) {
            return null;
        }
        return $date->setTimezone(self::utc())->format('Y-m-d H:i:s');
    }

    private static function stored($value): ?DateTimeImmutable
    {
        $value = trim((string) $value);
        if ($value === '' || str_starts_with($value, '0000')) {
            return null;
        }
        $date = date_create_immutable($value, self::utc());
        return $date ?: null;
    }

    public static function toTimestamp($stored): ?int
    {
        $date = self::stored($stored);
        return $date ? $date->getTimestamp() : null;
    }

    /** For <input type="datetime-local">. */
    public static function toInput($stored): string
    {
        $date = self::stored($stored);
        return $date ? $date->setTimezone(self::zone())->format('Y-m-d\TH:i') : '';
    }

    /** ISO 8601 in UTC, for <time datetime> and the browser. */
    public static function iso($stored): string
    {
        $date = self::stored($stored);
        return $date ? $date->format('Y-m-d\TH:i:s\Z') : '';
    }

    /** "Jan 5, 2027, 8:00 PM EST" — always names its zone. */
    public static function label($stored): string
    {
        $date = self::stored($stored);
        return $date ? $date->setTimezone(self::zone())->format('M j, Y, g:i A T') : '';
    }

    /** The calendar date in the voting zone (Y-m-d), for eligibility "as of". */
    public static function dateOf($stored): string
    {
        $date = self::stored($stored);
        return $date ? $date->setTimezone(self::zone())->format('Y-m-d') : '';
    }

    /** "Eastern Time" for the zones Amtgard uses, else the zone's own name. */
    public static function zoneLabel(): string
    {
        $names = [
            'America/New_York' => 'Eastern Time', 'America/Chicago' => 'Central Time',
            'America/Denver' => 'Mountain Time', 'America/Phoenix' => 'Arizona Time',
            'America/Los_Angeles' => 'Pacific Time', 'America/Anchorage' => 'Alaska Time',
            'Pacific/Honolulu' => 'Hawaii Time', 'UTC' => 'UTC',
        ];
        $zone = self::zoneName();
        return $names[$zone] ?? str_replace('_', ' ', $zone);
    }

    /** <time> element: voting-zone text, which voting.js turns into the viewer's own time. */
    public static function html($stored): string
    {
        $label = self::label($stored);
        if ($label === '') {
            return '';
        }
        return '<time class="vt-time" datetime="' . self::iso($stored) . '">' . htmlspecialchars($label) . '</time>';
    }
}
