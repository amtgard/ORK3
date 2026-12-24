<?php

/**
 * Turns a design (EmailDesign) and one player's details (ParkEmail::Data) into a
 * message. Nothing an admin or a player typed reaches the HTML unescaped.
 *
 * Text takes a little markup: a blank line starts a paragraph, **bold**,
 * [label](https://... or {{some_link}}), and {{tags}} for the player's details.
 */
class EmailRender
{
    /** tag => [label, what it shows when the ORK has nothing for it] */
    public const TAGS = [
        'persona'        => ['Persona name', 'friend'],
        'username'       => ['Username', ''],
        'park'           => ['Park name', 'your park'],
        'park_city'      => ['Park city', 'your area'],
        'park_schedule'  => ['Next park day, as "every Saturday at 1:00 PM"', 'soon'],
        'next_date'      => ['Next park day, as "Sat, Jan 2"', 'soon'],
        'kingdom'        => ['Kingdom, for use in a sentence', 'your kingdom'],
        'kingdom_name'   => ['Kingdom name', 'Your kingdom'],
        'monarch'        => ['Park Monarch\'s persona', 'your Monarch'],
        'regent'         => ['Park Regent\'s persona', 'your Regent'],
        'prime_minister' => ['Park Prime Minister\'s persona', 'your Prime Minister'],
        'champion'       => ['Park Champion\'s persona', 'your Champion'],
        'gmr'            => ['Park GMR\'s persona', 'your GMR'],
    ];

    /** Tags that are addresses, for links and buttons. */
    public const LINKS = [
        'profile_link'     => 'Their ORK profile',
        'preferences_link' => 'Their email preferences',
        'password_link'    => 'Get a password',
        'park_link'        => 'Their park\'s page',
        'map_link'         => 'Map to their park',
        'kingdom_link'     => 'Their kingdom\'s page',
        'find_park_link'   => 'Find a park (Atlas)',
        'basics_link'      => 'Learn the Basics',
        'rules_link'       => 'Rules of Play',
        'amtwiki_link'     => 'AmtWiki',
    ];

    /** When a block or step is shown. */
    public const WHEN = [
        ''                   => 'Always',
        'self_registered'    => 'They registered themselves',
        'officer_registered' => 'An officer registered them',
        'no_waiver'          => 'No waiver on file',
        'has_waiver'         => 'Waiver on file',
        'has_date'           => 'Their park has a park day coming up',
        'no_date'            => 'Their park has no park day coming up',
    ];

    private const LINK = '/\[([^\]\n]+)\]\(((?:https?:\/\/|\{\{)[^)\s]+)\)/';

    /**
     * @param array<string, mixed> $design
     * @param array<string, mixed> $w      ParkEmail::Data plus 'self', whether they registered themselves
     *
     * @return array{subject: string, html: string, text: string}
     */
    public static function Compose(array $design, array $w): array
    {
        $values = self::values($w);
        $blocks = [];
        foreach ($design['blocks'] as $block) {
            if (!self::shown($block, $w)) {
                continue;
            }
            if ($block['type'] === 'steps') {
                $block['items'] = array_values(array_filter($block['items'], static fn (array $i): bool => self::shown($i, $w)));
            }
            if (($block['type'] === 'steps' && $block['items'] === []) || ($block['type'] === 'officers' && $w['officers'] === [])) {
                continue;
            }
            $blocks[] = $block;
        }

        return [
            'subject' => mb_substr(self::line($design['subject'], $values), 0, 250),
            'html'    => self::html($design, $blocks, $w, $values),
            'text'    => self::text($blocks, $w, $values),
        ];
    }

    /** Marked-up text on one line, as HTML. */
    public static function inline(string $text, array $values, string $linkStyle = 'color:#a8320b;font-weight:bold;'): string
    {
        $html = htmlspecialchars($text, ENT_QUOTES, 'UTF-8');
        $html = (string) preg_replace('/\*\*(.+?)\*\*/s', '<strong>$1</strong>', $html);
        $html = (string) preg_replace(self::LINK, '<a href="$2" style="' . $linkStyle . '">$1</a>', $html);

        // Last, so nothing in a player's details is read as markup.
        return nl2br(self::fill($html, $values, static fn (string $v): string => htmlspecialchars($v, ENT_QUOTES, 'UTF-8')));
    }

    /** @return list<string> */
    public static function paragraphs(string $text): array
    {
        return array_values(array_filter(array_map('trim', preg_split('/\R\s*\R/', $text) ?: []), 'strlen'));
    }

    /** A link's address: a link tag's value, or the address itself. */
    public static function url(string $url, array $values): string
    {
        return self::isUrl($url) ? self::fill($url, $values, static fn (string $v): string => $v) : '';
    }

    public static function isUrl(string $url): bool
    {
        if (preg_match('/^\{\{(\w+)\}\}$/', $url, $m) === 1) {
            return isset(self::LINKS[$m[1]]);
        }

        return preg_match('#^https?://[^\s{}]+$#i', $url) === 1 && filter_var($url, FILTER_VALIDATE_URL) !== false;
    }

    /**
     * What is wrong with a piece of text, in words for the person writing it.
     *
     * @return list<string>
     */
    public static function problems(string $text): array
    {
        $out = [];
        preg_match_all('/\{\{(.*?)\}\}/s', $text, $m);
        foreach (array_unique($m[1]) as $tag) {
            if (!isset(self::TAGS[$tag]) && !isset(self::LINKS[$tag])) {
                $out[] = '{{' . $tag . '}} is not a tag.';
            }
        }
        $left = (string) preg_replace('/\{\{.*?\}\}/s', '', $text);
        if (str_contains($left, '{{') || str_contains($left, '}}')) {
            $out[] = 'A tag is missing a {{ or }}.';
        }
        preg_match_all('/\[[^\]\n]+\]\(([^)\n]*)\)/', $text, $m);
        foreach (array_unique($m[1]) as $url) {
            if (!self::isUrl($url)) {
                $out[] = '"' . $url . '" is not a link. Use an address starting with https://, or a link tag.';
            }
        }

        return $out;
    }

    /** @param array<string, mixed> $item */
    private static function shown(array $item, array $w): bool
    {
        $date = !empty($w['days'][0]['next']);

        return match ($item['when'] ?? '') {
            'self_registered'    => $w['self'],
            'officer_registered' => !$w['self'],
            'no_waiver'          => !$w['waivered'],
            'has_waiver'         => $w['waivered'],
            'has_date'           => $date,
            'no_date'            => !$date,
            default              => true,
        };
    }

    /**
     * What each tag becomes for one player.
     *
     * @return array<string, string>
     */
    public static function values(array $w): array
    {
        $first = $w['days'][0] ?? null;
        $officers = array_column($w['officers'], 'persona', 'role');
        $values = [
            'persona'          => $w['persona'],
            'username'         => $w['username'],
            'park'             => $w['park']['name'],
            'park_city'        => $w['park']['place'],
            'park_schedule'    => empty($first['next']) ? '' : lcfirst($first['when']),
            'next_date'        => empty($first['next']) ? '' : ParkEmail::shortDate($first['next'][0]),
            'kingdom'          => $w['kingdom']['in'],
            'kingdom_name'     => $w['kingdom']['name'],
            'monarch'          => $officers['Monarch'] ?? '',
            'regent'           => $officers['Regent'] ?? '',
            'prime_minister'   => $officers['Prime Minister'] ?? '',
            'champion'         => $officers['Champion'] ?? '',
            'gmr'              => $officers['GMR'] ?? '',
            'profile_link'     => $w['links']['profile'],
            'preferences_link' => $w['links']['prefs'],
            'password_link'    => $w['links']['password'],
            'park_link'        => $w['park']['url'],
            'map_link'         => self::map($w) ?: $w['park']['url'],
            'kingdom_link'     => $w['kingdom']['url'],
            'find_park_link'   => $w['links']['atlas'],
            'basics_link'      => $w['links']['basics'],
            'rules_link'       => $w['links']['rules'],
            'amtwiki_link'     => $w['links']['wiki'],
        ];
        foreach (self::TAGS as $tag => [, $blank]) {
            $values[$tag] = trim((string) preg_replace('/\s+/u', ' ', $values[$tag])) ?: $blank;
        }

        return $values;
    }

    private static function fill(string $text, array $values, callable $escape): string
    {
        return (string) preg_replace_callback('/\{\{(\w+)\}\}/', static fn (array $m): string => $escape($values[$m[1]] ?? ''), $text);
    }

    /** One line of plain text: a subject, a heading, a label. */
    public static function line(string $text, array $values): string
    {
        return self::fill(trim($text), $values, static fn (string $v): string => $v);
    }

    /** Where "Get directions" goes: the park, or the first park day that has a map. */
    public static function map(array $w): string
    {
        $map = $w['park']['map'];
        foreach ($w['days'] as $day) {
            $map = $map ?: $day['map'];
        }

        return $map;
    }

    private static function html(array $design, array $blocks, array $w, array $values): string
    {
        ob_start();
        try {
            include DIR_TEMPLATE . 'revised-frontend/email/design.tpl';
        } finally {
            $html = (string) ob_get_clean();
        }

        return $html;
    }

    private static function text(array $blocks, array $w, array $values): string
    {
        $plain = static function (string $text) use ($values): string {
            $text = (string) preg_replace(self::LINK, '$1 ($2)', $text);

            return self::line(str_replace('**', '', $text), $values);
        };
        $out = [];
        foreach ($blocks as $b) {
            $part = [];
            if (($b['heading'] ?? '') !== '') {
                $part[] = $b['type'] === 'banner' ? $plain($b['heading']) . "\n" : mb_strtoupper($plain($b['heading']));
            }
            switch ($b['type']) {
                case 'schedule':
                    array_push($part, ...ParkEmail::ScheduleText($w));
                    break;
                case 'steps':
                    foreach ($b['items'] as $i => $item) {
                        $part[] = ($i + 1) . '. ' . trim($plain($item['title']) . ' ' . $plain($item['text']));
                    }
                    break;
                case 'officers':
                    $part[] = $plain($b['text']);
                    foreach ($w['officers'] as $o) {
                        $part[] = '* ' . $o['persona'] . ', ' . $o['role'] . ': ' . $o['does'];
                    }
                    break;
                case 'button':
                    $part[] = $plain($b['label']) . ': ' . self::url($b['url'], $values);
                    break;
                case 'image':
                    $part[] = $plain($b['alt']);
                    break;
                default:
                    $part[] = implode("\n\n", array_map($plain, self::paragraphs($b['text'])));
            }
            $out[] = trim(implode("\n", $part));
        }

        return implode("\n\n", array_filter($out, 'strlen'));
    }
}
