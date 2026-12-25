<?php

/**
 * Press Kit pure text and state rules. All static; no SQL execution, no I/O.
 *
 * Text is plain text everywhere: no Markdown, no HTML. Paragraphs are split on
 * blank lines. Bodies are stored as JSON per item type (presskit-design §3.1);
 * there is no About item type (the About text is Brand's About stack).
 *
 * effectiveState() and sqlLive() are the one definition of "live"; sqlUnblocked()
 * is the one definition of "not withheld" (presskit-design §4.1, §4.2). Both SQL
 * fragments are shared by ImpPressKit, ImpPress and ImpPressPublic.
 */
class ImpPressText
{
    public const CAPTION_MAX_WORDS = 40;
    public const TITLE_MAX = 160;
    public const SUMMARY_MAX = 240;
    public const AMTGARD_SENTENCE = 'Amtgard is a live-action roleplaying and battle game, founded in 1983, in which players fight with safely padded weapons, play fantasy classes, and practice arts, crafts and service to their community.';

    /** Text item types normalizeBody() accepts; document and graphic carry no body. */
    public const TEXT_TYPES = ['factsheet', 'release', 'statement', 'photo'];

    private const CAPTION_MAX_CHARS = 600;
    private const STATEMENT_MAX = 4000;
    private const FACTSHEET_MAX = 6000;
    private const RELEASE_BODY_MAX = 8000;
    private const SUBHEAD_MAX = 240;
    private const CITY_MAX = 80;
    private const QUOTES_MAX = 3;
    private const QUOTE_TEXT_MAX = 600;
    private const QUOTE_WHO_MAX = 160;

    /** Latin letters folded to ASCII for slugs (deterministic; the app container has no intl). */
    private const FOLD = [
        'à' => 'a', 'á' => 'a', 'â' => 'a', 'ã' => 'a', 'ä' => 'a', 'å' => 'a', 'ā' => 'a', 'ă' => 'a', 'ą' => 'a',
        'æ' => 'ae', 'ç' => 'c', 'ć' => 'c', 'č' => 'c', 'ĉ' => 'c', 'ċ' => 'c', 'ď' => 'd', 'đ' => 'd', 'ð' => 'd',
        'è' => 'e', 'é' => 'e', 'ê' => 'e', 'ë' => 'e', 'ē' => 'e', 'ė' => 'e', 'ę' => 'e', 'ě' => 'e', 'ĕ' => 'e',
        'ĝ' => 'g', 'ğ' => 'g', 'ġ' => 'g', 'ģ' => 'g', 'ĥ' => 'h', 'ħ' => 'h',
        'ì' => 'i', 'í' => 'i', 'î' => 'i', 'ï' => 'i', 'ī' => 'i', 'į' => 'i', 'ı' => 'i', 'ĩ' => 'i',
        'ĵ' => 'j', 'ķ' => 'k', 'ĺ' => 'l', 'ļ' => 'l', 'ľ' => 'l', 'ł' => 'l',
        'ñ' => 'n', 'ń' => 'n', 'ņ' => 'n', 'ň' => 'n',
        'ò' => 'o', 'ó' => 'o', 'ô' => 'o', 'õ' => 'o', 'ö' => 'o', 'ø' => 'o', 'ō' => 'o', 'ő' => 'o', 'œ' => 'oe',
        'ŕ' => 'r', 'ř' => 'r', 'ś' => 's', 'š' => 's', 'ş' => 's', 'ș' => 's', 'ŝ' => 's', 'ß' => 'ss',
        'ţ' => 't', 'ț' => 't', 'ť' => 't', 'þ' => 'th',
        'ù' => 'u', 'ú' => 'u', 'û' => 'u', 'ü' => 'u', 'ū' => 'u', 'ů' => 'u', 'ű' => 'u', 'ų' => 'u', 'ũ' => 'u',
        'ŵ' => 'w', 'ý' => 'y', 'ÿ' => 'y', 'ŷ' => 'y', 'ź' => 'z', 'ż' => 'z', 'ž' => 'z',
    ];

    public static function wordCount(string $s): int
    {
        $parts = preg_split('/\s+/u', trim($s), -1, PREG_SPLIT_NO_EMPTY);
        return is_array($parts) ? count($parts) : 0;
    }

    /** ASCII lower-case, [a-z0-9-], dashes collapsed and trimmed, capped at $max; '' becomes 'file'. */
    public static function slug(string $s, int $max = 60): string
    {
        $out = self::slugOrEmpty($s, $max);
        return $out === '' ? 'file' : $out;
    }

    /** `{slug(scope)}-{slug(title)}-v{n}.{ext}`. The uploader's own filename is never used. */
    public static function downloadName(string $scopeName, string $title, int $version, string $ext): string
    {
        return self::slug($scopeName) . '-' . self::slug($title) . '-v' . max(1, $version) . '.' . self::ext($ext);
    }

    /** `{scope}-{title}-photo-by-{credit}-{variant}.jpg`; the photo-by part only when the credit has letters to show. */
    public static function photoDownloadName(string $scopeName, string $title, string $credit, string $variant): string
    {
        $by = self::slugOrEmpty($credit, 60);
        return self::slug($scopeName) . '-' . self::slug($title)
            . ($by !== '' ? '-photo-by-' . $by : '')
            . '-' . self::slug($variant, 20) . '.jpg';
    }

    /** Split on blank lines (whitespace-only lines count as blank); each paragraph trimmed; empties dropped. */
    public static function paragraphs(string $text): array
    {
        $text = str_replace(["\r\n", "\r"], "\n", $text);
        $out = [];
        foreach (preg_split('/\n[ \t\x{00A0}]*\n/u', $text) ?: [] as $p) {
            $p = trim($p);
            if ($p !== '') {
                $out[] = $p;
            }
        }
        return $out;
    }

    /** 'YYYY-MM-DD' to 'December 7, 2026'; '' for anything that is not a real calendar date. */
    public static function dateHuman(string $ymd): string
    {
        $d = self::validDate($ymd);
        return $d === '' ? '' : date('F j, Y', (int) mktime(12, 0, 0, (int) substr($d, 5, 2), (int) substr($d, 8, 2), (int) substr($d, 0, 4)));
    }

    /** A stored body: '' or bad / non-object JSON gives []. */
    public static function decodeBody(string $json): array
    {
        if ($json === '') {
            return [];
        }
        $v = json_decode($json, true);
        return is_array($v) ? $v : [];
    }

    /**
     * Validate and normalize a posted body for $type. Values are trimmed plain
     * text with \n newlines. A factsheet's `facts` is always returned null:
     * only ImpPress::approveFacts writes facts, and the caller carries the
     * stored ones over.
     *
     * @return array{Status:int, Error:string, Body?:array, Warnings?:list<string>}
     */
    public static function normalizeBody(string $type, array $in): array
    {
        if ($type === 'document' || $type === 'graphic') {
            return ['Status' => 0, 'Error' => '', 'Body' => [], 'Warnings' => []];
        }
        if (!in_array($type, self::TEXT_TYPES, true)) {
            return self::bad('Unknown item type.');
        }

        if ($type === 'photo') {
            $caption = self::clean($in['caption'] ?? '');
            if ($caption === '') {
                return self::bad('Write a caption for the photo.');
            }
            if (self::wordCount($caption) > self::CAPTION_MAX_WORDS) {
                return self::bad('A press photo caption can be at most ' . self::CAPTION_MAX_WORDS . ' words.');
            }
            if (mb_strlen($caption) > self::CAPTION_MAX_CHARS) {
                return self::bad('A press photo caption can be at most ' . self::CAPTION_MAX_CHARS . ' characters.');
            }
            return self::good(['caption' => $caption]);
        }

        if ($type === 'statement') {
            $body = self::clean($in['body'] ?? '');
            if ($body === '') {
                return self::bad('Write the statement.');
            }
            if (mb_strlen($body) > self::STATEMENT_MAX) {
                return self::bad(self::tooLong('The statement', self::STATEMENT_MAX));
            }
            return self::good(['body' => $body]);
        }

        if ($type === 'factsheet') {
            $body = self::clean($in['body'] ?? '');
            if (mb_strlen($body) > self::FACTSHEET_MAX) {
                return self::bad(self::tooLong('The fact sheet', self::FACTSHEET_MAX));
            }
            return self::good(['body' => $body, 'facts' => null]);
        }

        // release
        $headline = self::clean($in['headline'] ?? '');
        $subhead = self::clean($in['subhead'] ?? '');
        $city = self::clean($in['city'] ?? '');
        $rawDate = self::clean($in['date'] ?? '');
        $body = self::clean($in['body'] ?? '');
        if ($headline === '') {
            return self::bad('Write a headline.');
        }
        if (mb_strlen($headline) > self::TITLE_MAX) {
            return self::bad(self::tooLong('The headline', self::TITLE_MAX));
        }
        if (mb_strlen($subhead) > self::SUBHEAD_MAX) {
            return self::bad(self::tooLong('The subheading', self::SUBHEAD_MAX));
        }
        if (mb_strlen($city) > self::CITY_MAX) {
            return self::bad(self::tooLong('The city', self::CITY_MAX));
        }
        if ($rawDate === '') {
            return self::bad('Choose the release date.');
        }
        $date = self::validDate($rawDate);
        if ($date === '') {
            return self::bad('The release date is not a real date.');
        }
        if ($body === '') {
            return self::bad('Write the body of the release.');
        }
        if (mb_strlen($body) > self::RELEASE_BODY_MAX) {
            return self::bad(self::tooLong('The release body', self::RELEASE_BODY_MAX));
        }
        $quotes = [];
        foreach (is_array($in['quotes'] ?? null) ? $in['quotes'] : [] as $q) {
            if (!is_array($q)) {
                continue;
            }
            $text = self::clean($q['text'] ?? '');
            $who = self::clean($q['who'] ?? '');
            if ($text === '' && $who === '') {
                continue;
            }
            if ($text === '') {
                return self::bad('A quote needs its words, not only who said it.');
            }
            if (mb_strlen($text) > self::QUOTE_TEXT_MAX) {
                return self::bad(self::tooLong('A quote', self::QUOTE_TEXT_MAX));
            }
            if (mb_strlen($who) > self::QUOTE_WHO_MAX) {
                return self::bad(self::tooLong("A quote's speaker", self::QUOTE_WHO_MAX));
            }
            $quotes[] = ['text' => $text, 'who' => $who];
        }
        if (count($quotes) > self::QUOTES_MAX) {
            return self::bad('A release can carry at most ' . self::QUOTES_MAX . ' quotes.');
        }
        return self::good([
            'headline' => $headline,
            'subhead'  => $subhead,
            'city'     => $city,
            'date'     => $date,
            'body'     => $body,
            'quotes'   => $quotes,
        ]);
    }

    /**
     * A release as plain text, ready to paste: headline, subhead, blank line,
     * "CITY — Month D, YYYY — " + first paragraph, the other paragraphs, quotes,
     * About (when given), media contact (when given), and "###" last.
     */
    public static function releasePlain(array $release, string $aboutShort, array $contact): string
    {
        $str = static fn ($v): string => is_scalar($v) ? trim(str_replace(["\r\n", "\r"], "\n", (string) $v)) : '';

        $head = $str($release['headline'] ?? '');
        $sub = $str($release['subhead'] ?? '');
        $blocks = [$sub !== '' ? $head . "\n" . $sub : $head];

        $paras = self::paragraphs($str($release['body'] ?? ''));
        $dateline = array_values(array_filter([
            mb_strtoupper($str($release['city'] ?? '')),
            self::dateHuman($str($release['date'] ?? '')),
        ], static fn ($p) => $p !== ''));
        $first = array_shift($paras) ?? '';
        $lead = implode(' — ', $dateline);
        if ($lead !== '' || $first !== '') {
            $blocks[] = $lead !== '' ? $lead . ' — ' . $first : $first;
        }
        foreach ($paras as $p) {
            $blocks[] = $p;
        }

        foreach (is_array($release['quotes'] ?? null) ? $release['quotes'] : [] as $q) {
            if (!is_array($q)) {
                continue;
            }
            $text = $str($q['text'] ?? '');
            if ($text === '') {
                continue;
            }
            $who = $str($q['who'] ?? '');
            $blocks[] = '"' . $text . '"' . ($who !== '' ? ' — ' . $who : '');
        }

        $about = $str($aboutShort);
        if ($about !== '') {
            $blocks[] = "About\n" . $about;
        }

        $parts = array_values(array_filter([
            $str($contact['Name'] ?? ''),
            $str($contact['Email'] ?? ''),
            $str($contact['Phone'] ?? ''),
        ], static fn ($p) => $p !== ''));
        if ($parts) {
            $blocks[] = 'Media contact: ' . implode(', ', $parts);
        }

        $blocks[] = '###';
        return implode("\n\n", $blocks);
    }

    /**
     * A release ready to paste into an email: the headline as the subject (one
     * line) and the plain text as the body, followed by "Press kit: {url}"
     * when a press page link is given.
     *
     * @return array{Subject:string, Body:string}
     */
    public static function releaseEmail(array $release, string $plain, string $pressUrl): array
    {
        $head = $release['headline'] ?? '';
        $subject = is_scalar($head) ? trim((string) preg_replace('/\s+/u', ' ', (string) $head)) : '';
        $url = trim($pressUrl);
        return ['Subject' => $subject, 'Body' => $plain . ($url !== '' ? "\n\nPress kit: " . $url : '')];
    }

    /**
     * A count as a number a person would say aloud, always rounded down so the
     * claim stays true: under 10 is "fewer than 10"; otherwise the count is
     * floored to a step (10 below 100, 50 below 1,000, 100 below 10,000, then
     * 1,000) and an exact step drops one more step so "more than" stays true.
     * A floor under 10 reads "about {n}".
     */
    public static function quotable(int $n): string
    {
        if ($n < 10) {
            return 'fewer than 10';
        }
        if ($n < 100) {
            $step = 10;
        } elseif ($n < 1000) {
            $step = 50;
        } elseif ($n < 10000) {
            $step = 100;
        } else {
            $step = 1000;
        }
        $f = intdiv($n, $step) * $step;
        if ($f === $n) {
            $f -= $step;
        }
        if ($f < 10) {
            return 'about ' . $n;
        }
        return 'more than ' . number_format($f);
    }

    /**
     * Fact-sheet lines from ORK counts. $kind is amtgard | kingdom | park (an
     * unknown kind reads as park). A key absent or below 1 makes no line; the
     * founding line is always last. Parks: kingdom and Amtgard; park days and
     * events: kingdom and park.
     *
     * @return list<array{key:string, text:string}>
     */
    public static function factLines(array $counts, string $kind): array
    {
        if (!in_array($kind, ['amtgard', 'kingdom', 'park'], true)) {
            $kind = 'park';
        }
        $n = static function (string $key) use ($counts): int {
            $v = $counts[$key] ?? 0;
            return is_numeric($v) ? (int) $v : 0;
        };
        $lines = [];
        if ($kind !== 'park' && $n('parks') >= 1) {
            $lines[] = ['key' => 'parks', 'text' => self::quotable($n('parks')) . ' parks'];
        }
        if ($n('players') >= 1) {
            $lines[] = ['key' => 'players', 'text' => self::quotable($n('players')) . ' players in the last 12 months'];
        }
        if ($kind !== 'amtgard' && $n('parkdays') >= 1) {
            $d = $n('parkdays');
            $lines[] = ['key' => 'parkdays', 'text' => $d . ($d === 1 ? ' park day' : ' park days') . ' every week'];
        }
        if ($kind !== 'amtgard' && $n('events') >= 1) {
            $lines[] = ['key' => 'events', 'text' => self::quotable($n('events')) . ' events in the last 12 months'];
        }
        $lines[] = ['key' => 'founded', 'text' => 'Amtgard was founded in 1983'];
        return $lines;
    }

    /**
     * deleted | archived | draft | expired | scheduled | live. $today is the
     * PHP-local Y-m-d (show_until is a calendar date in the site's zone);
     * $now is Y-m-d H:i:s in UTC, the clock publish_at is stored on.
     * NULL / '' dates mean "not set". show_until = today is still live;
     * publish_at = now is live.
     */
    public static function effectiveState(array $row, string $today, string $now): string
    {
        $status = (string) ($row['status'] ?? '');
        if (in_array($status, ['deleted', 'archived', 'draft'], true)) {
            return $status;
        }
        if ($status !== 'live') {
            return 'draft';
        }
        $until = self::dateSet($row['show_until'] ?? null);
        if ($until !== '' && substr($until, 0, 10) < $today) {
            return 'expired';
        }
        $at = self::dateSet($row['publish_at'] ?? null);
        if ($at !== '' && $at > $now) {
            return 'scheduled';
        }
        return 'live';
    }

    /**
     * effectiveState() === 'live' as SQL over the item alias. publish_at is
     * stored in UTC, so it is compared with UTC_TIMESTAMP() (the database's
     * NOW() is in whatever zone the server runs). show_until is a local
     * calendar date, so it is compared with $today: the PHP-local Y-m-d
     * (date('Y-m-d') when empty or not a real date), quoted after validation.
     */
    public static function sqlLive(string $alias = 'i', string $today = ''): string
    {
        $a = self::alias($alias);
        $day = self::validDate(trim($today));
        if ($day === '') {
            $day = date('Y-m-d');
        }
        return "{$a}.status = 'live' AND ({$a}.publish_at IS NULL OR {$a}.publish_at <= UTC_TIMESTAMP())"
            . " AND ({$a}.show_until IS NULL OR {$a}.show_until >= '{$day}')";
    }

    /**
     * "No block" as SQL over the item alias (presskit-design §4.2): a press
     * photo's library photo is active, a public press photo has Press Use
     * consent, and a file's current version holds no non-active library photo.
     * Inner aliases are prefixed so they never clash with the caller's.
     */
    public static function sqlUnblocked(string $alias = 'i'): string
    {
        $a = self::alias($alias);
        $p = DB_PREFIX;
        return "({$a}.type <> 'photo' OR EXISTS (SELECT 1 FROM {$p}imp_photo pu_ph"
            . " WHERE pu_ph.imp_photo_id = {$a}.imp_photo_id AND pu_ph.status = 'active'))"
            . " AND ({$a}.type <> 'photo' OR {$a}.audience <> 'public' OR EXISTS (SELECT 1 FROM {$p}imp_photo_press pu_pp"
            . " WHERE pu_pp.imp_photo_id = {$a}.imp_photo_id AND pu_pp.granted = 1))"
            . " AND NOT EXISTS (SELECT 1 FROM {$p}imp_press_version pu_v"
            . " JOIN {$p}imp_press_version_photo pu_vp ON pu_vp.imp_press_version_id = pu_v.imp_press_version_id"
            . " JOIN {$p}imp_photo pu_ph2 ON pu_ph2.imp_photo_id = pu_vp.imp_photo_id"
            . " WHERE pu_v.imp_press_item_id = {$a}.imp_press_item_id AND pu_v.version_no = {$a}.current_version"
            . " AND pu_ph2.status <> 'active')";
    }

    // ---- helpers ---------------------------------------------------------

    private static function slugOrEmpty(string $s, int $max): string
    {
        $s = strtr(mb_strtolower($s, 'UTF-8'), self::FOLD);
        $s = preg_replace('/[^a-z0-9]+/', '-', $s) ?? '';
        $s = trim($s, '-');
        if ($max > 0 && strlen($s) > $max) {
            $s = rtrim(substr($s, 0, $max), '-');
        }
        return $s;
    }

    private static function ext(string $ext): string
    {
        $e = preg_replace('/[^a-z0-9]/', '', strtolower($ext)) ?? '';
        return $e === '' ? 'bin' : substr($e, 0, 5);
    }

    /** Plain text from a posted value: non-scalars become '', \r\n -> \n, control characters except \n and \t dropped, trimmed. */
    private static function clean($v): string
    {
        if (!is_scalar($v)) {
            return '';
        }
        $s = str_replace(["\r\n", "\r"], "\n", (string) $v);
        if (!mb_check_encoding($s, 'UTF-8')) {
            $s = mb_convert_encoding($s, 'UTF-8', 'UTF-8');
        }
        $s = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $s) ?? '';
        return trim($s);
    }

    private static function validDate(string $ymd): string
    {
        if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $ymd, $m)) {
            return '';
        }
        return checkdate((int) $m[2], (int) $m[3], (int) $m[1]) ? $ymd : '';
    }

    /** A stored DATE / DATETIME, or '' when NULL, empty or a zero date. */
    private static function dateSet($v): string
    {
        $s = is_scalar($v) ? trim((string) $v) : '';
        return ($s === '' || strncmp($s, '0000-00-00', 10) === 0) ? '' : $s;
    }

    private static function alias(string $alias): string
    {
        $a = preg_replace('/[^A-Za-z0-9_]/', '', $alias) ?? '';
        return $a === '' ? 'i' : $a;
    }

    private static function tooLong(string $what, int $max): string
    {
        return $what . ' can be at most ' . number_format($max) . ' characters.';
    }

    private static function good(array $body): array
    {
        return ['Status' => 0, 'Error' => '', 'Body' => $body, 'Warnings' => []];
    }

    private static function bad(string $error): array
    {
        return ['Status' => 1, 'Error' => $error];
    }
}
