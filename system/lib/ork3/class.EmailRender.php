<?php

/**
 * Turns a design (EmailDesign) and one player's details into a message. Nothing
 * an admin or a player typed reaches the HTML unescaped.
 *
 * Details are ParkEmail::Data, plus 'self' (they registered themselves) and what
 * the moment brings: 'tags' (name => value, links included) and 'lists'.
 *
 * Text takes a little markup: blank lines between paragraphs, "## " headings,
 * "- " and "1. " lists, **bold**, *italic*, [label](https://... or {{some_link}}),
 * and {{tags}}. {{tag|words}} says what to show when there is nothing for it.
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
        'today'          => ['Today\'s date, as "January 2, 2027"', ''],
    ];

    /** Tags that are addresses, for links and buttons. */
    public const LINKS = [
        'profile_link'     => 'Their ORK profile',
        'preferences_link' => 'Their email preferences',
        'password_link'    => 'Get a password',
        'park_link'        => 'Their park\'s page',
        'park_website'     => 'Their park\'s own website',
        'map_link'         => 'Map to their park',
        'kingdom_link'     => 'Their kingdom\'s page',
        'find_park_link'   => 'Find a park (Atlas)',
        'basics_link'      => 'Learn the Basics',
        'rules_link'       => 'Rules of Play',
        'amtwiki_link'     => 'AmtWiki',
    ];

    /** Tags that are pictures, for images. A block whose picture is missing is left out. */
    public const IMAGES = [
        'park_heraldry'    => 'Their park\'s heraldry',
        'kingdom_heraldry' => 'Their kingdom\'s heraldry',
        'amtgard_logo'     => 'The Amtgard phoenix',
    ];

    /** Yes-or-no questions a block or step can depend on. It can also depend on any tag. */
    public const WHEN = [
        'self_registered'    => 'They registered themselves',
        'officer_registered' => 'An officer registered them',
        'no_waiver'          => 'No waiver on file',
        'has_waiver'         => 'Waiver on file',
        'has_date'           => 'Their park has a park day coming up',
        'no_date'            => 'Their park has no park day coming up',
    ];

    /** How a tag is compared, when a block depends on one. */
    public const COMPARE = ['set' => 'has a value', 'empty' => 'is empty', 'is' => 'is', 'not' => 'is not'];

    /** A design's colors and font, as they come. */
    public const STYLE = [
        'banner' => '#2b1a12',
        'accent' => '#e2571e',
        'button' => '#b5380d',
        'shade'  => '#fbf5ee',
        'page'   => '#efe8df',
        'font'   => 'classic',
    ];

    private const TAG = '/\{\{([\w.]+)(?:\|([^{}|]*))?\}\}/';
    private const LINK = '/\[([^\]\n]+)\]\((https?:\/\/[^)\s]+|\{\{[\w.]+\}\})\)/';
    private const ITALIC = '/(?<![\w*])\*(?=[^\s*])([^*\n]+?)(?<=\S)\*(?![\w*])/u';

    /**
     * @param array<string, mixed> $design EmailDesign::Clean
     * @param array<string, mixed> $w      the player's details
     *
     * @return array{subject: string, html: string, text: string}
     */
    public static function Compose(array $design, array $w): array
    {
        $values = self::values($w);
        $lists = self::lists($w);
        $blocks = [];
        foreach ($design['blocks'] as $block) {
            $block = self::prepare($block, $w, $values, $lists);
            if ($block !== null) {
                $blocks[] = $block;
            }
        }

        return [
            'subject' => mb_substr(self::line($design['subject'], $values), 0, 250),
            'html'    => self::html($design, $blocks, $w, $values),
            'text'    => self::text($blocks, $w, $values),
        ];
    }

    /** Marked-up text on one line, as HTML. */
    public static function inline(string $text, array $values, string $linkStyle): string
    {
        $html = htmlspecialchars($text, ENT_QUOTES, 'UTF-8');
        $html = (string) preg_replace('/\*\*(.+?)\*\*/s', '<strong>$1</strong>', $html);
        $html = (string) preg_replace(self::ITALIC, '<em>$1</em>', $html);
        $html = (string) preg_replace_callback(
            self::LINK,
            // A link to nothing is just its words. The tag stays a tag until the end, so a value is never read twice.
            static fn (array $m): string => self::url(html_entity_decode($m[2], ENT_QUOTES, 'UTF-8'), $values) === ''
                ? $m[1] : '<a href="' . $m[2] . '" style="' . $linkStyle . '">' . $m[1] . '</a>',
            $html
        );

        // Last, so nothing in a player's details is read as markup.
        return nl2br(self::fill($html, $values, static fn (string $v): string => htmlspecialchars($v, ENT_QUOTES, 'UTF-8')));
    }

    /**
     * Text as paragraphs, headings and lists.
     *
     * @return list<array{0: string, 1: string|list<string>}> ['p'|'h', text] or ['ul'|'ol', items]
     */
    public static function parts(string $text): array
    {
        $out = [];
        foreach (preg_split('/\R/', trim($text)) ?: [] as $line) {
            $line = trim($line);
            [$kind, $words] = match (true) {
                preg_match('/^##\s+(.+)$/', $line, $m) === 1        => ['h', $m[1]],
                preg_match('/^[-*]\s+(.+)$/', $line, $m) === 1      => ['ul', $m[1]],
                preg_match('/^\d{1,2}[.)]\s+(.+)$/', $line, $m) === 1 => ['ol', $m[1]],
                $line === ''                                        => ['', ''],
                default                                             => ['p', $line],
            };
            $last = count($out) - 1;
            if ($last >= 0 && $out[$last][0] === $kind && $kind !== 'h') {
                if ($kind === 'p') {
                    $out[$last][1] .= "\n" . $words;
                } elseif ($kind !== '') {
                    $out[$last][1][] = $words;
                }
            } else {
                $out[] = [$kind, $kind === 'ul' || $kind === 'ol' ? [$words] : $words];
            }
        }

        return array_values(array_filter($out, static fn (array $p): bool => $p[0] !== ''));
    }

    /** A link's or picture's address: a tag's value, or the address itself. '' unless it is a web address. */
    public static function url(string $url, array $values): string
    {
        if (preg_match('/^\{\{([\w.]+)\}\}$/', $url, $m) === 1) {
            $url = $values[$m[1]] ?? '';
        }

        return self::isUrl($url) ? $url : '';
    }

    public static function isUrl(string $url): bool
    {
        return preg_match('#^https?://[^\s{}]+$#i', $url) === 1 && filter_var($url, FILTER_VALIDATE_URL) !== false;
    }

    /** One line of plain text: a subject, a heading, a label. */
    public static function line(string $text, array $values): string
    {
        return trim(self::fill(trim($text), $values, static fn (string $v): string => $v));
    }

    /**
     * What each tag becomes for one player: '' when the ORK has nothing for it.
     *
     * @return array<string, string>
     */
    public static function values(array $w): array
    {
        $first = $w['days'][0] ?? null;
        $officers = array_column($w['officers'], 'persona', 'role');
        $values = ($w['tags'] ?? []) + [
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
            'today'            => date('F j, Y'),
            'profile_link'     => $w['links']['profile'],
            'preferences_link' => $w['links']['prefs'],
            'password_link'    => $w['links']['password'],
            'park_link'        => $w['park']['url'],
            'park_website'     => $w['park']['website'],
            'map_link'         => self::map($w) ?: $w['park']['url'],
            'kingdom_link'     => $w['kingdom']['url'],
            'find_park_link'   => $w['links']['atlas'],
            'basics_link'      => $w['links']['basics'],
            'rules_link'       => $w['links']['rules'],
            'amtwiki_link'     => $w['links']['wiki'],
            'park_heraldry'    => $w['park']['heraldry'],
            'kingdom_heraldry' => $w['kingdom']['heraldry'],
            'amtgard_logo'     => $w['links']['logo'],
        ];

        return array_map(static fn ($v): string => trim((string) preg_replace('/\s+/u', ' ', (string) $v)), $values);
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

    /**
     * Whether a design uses the park's days, officers or events, which take several queries to read.
     * A tag or list that is filled in from them has to be named here, or it is blank in the real email.
     *
     * @param array<string, mixed> $design
     */
    public static function UsesPark(array $design): bool
    {
        return preg_match(
            '/"(schedule|officers|park_days|events|has_date|no_date)"|\b(park_schedule|next_date|monarch|regent|prime_minister|champion|gmr|map_link)\b/',
            (string) json_encode($design)
        ) === 1;
    }

    /** The more readable of white and near-black on a color. */
    public static function on(string $background, string $light = '#ffffff', string $dark = '#2b1a12'): string
    {
        return self::contrast($light, $background) >= self::contrast($dark, $background) ? $light : $dark;
    }

    /** WCAG contrast ratio of two #rrggbb colors. */
    public static function contrast(string $a, string $b): float
    {
        $light = static function (string $hex): float {
            $sum = 0.0;
            foreach ([[1, 0.2126], [3, 0.7152], [5, 0.0722]] as [$at, $weight]) {
                $c = hexdec(substr($hex, $at, 2)) / 255;
                $sum += $weight * ($c <= 0.03928 ? $c / 12.92 : (($c + 0.055) / 1.055) ** 2.4);
            }

            return $sum;
        };
        $x = $light($a);
        $y = $light($b);

        return (max($x, $y) + 0.05) / (min($x, $y) + 0.05);
    }

    /**
     * Every list, with its items' fields as text.
     *
     * @return array<string, list<array<string, string>>>
     */
    private static function lists(array $w): array
    {
        $days = [];
        foreach ($w['days'] as $day) {
            $days[] = [
                'when'   => $day['when'],
                'what'   => $day['what'],
                'note'   => $day['note'],
                'next'   => implode(' and ', array_map(ParkEmail::shortDate(...), $day['next'])),
                'where'  => $day['online'] ? 'Online' : $day['where'],
                'map'    => $day['map'],
                'google' => $day['calendar']['google'] ?? '',
                'ics'    => $day['calendar']['ics'] ?? '',
            ];
        }

        return ($w['lists'] ?? []) + ['park_days' => $days, 'officers' => $w['officers'], 'events' => $w['events'] ?? []];
    }

    /**
     * A block as it applies to this player, or null when it is not shown.
     *
     * @return array<string, mixed>|null
     */
    private static function prepare(array $block, array $w, array $values, array $lists): ?array
    {
        if (!self::shown($block, $w, $values)) {
            return null;
        }
        if (isset($block['items'])) {
            $block['items'] = array_values(array_filter($block['items'], static fn (array $i): bool => self::shown($i, $w, $values)));
            if ($block['items'] === []) {
                return null;
            }
        }
        switch ($block['type']) {
            case 'schedule':
                return $w['park']['name'] === '' ? null : $block;
            case 'officers':
                return $w['officers'] === [] ? null : $block;
            case 'image':
                $block['src'] = self::url($block['url'], $values);

                return $block['src'] === '' ? null : $block;
            case 'list':
                $block['rows'] = [];
                foreach (array_slice($lists[$block['source']] ?? [], 0, $block['max']) as $item) {
                    $row = $values;
                    foreach ($item as $field => $value) {
                        $row['item.' . $field] = trim((string) preg_replace('/\s+/u', ' ', (string) $value));
                    }
                    $block['rows'][] = [self::dropEmptyLines($block['text'], $row), $row];
                }

                return $block['rows'] === [] && $block['empty'] === '' ? null : $block;
            default:
                return $block;
        }
    }

    /** A list item's text, without the lines whose details this item does not have. */
    private static function dropEmptyLines(string $text, array $values): string
    {
        $keep = [];
        foreach (explode("\n", $text) as $line) {
            preg_match_all('/\{\{(item\.\w+)\}\}/', $line, $m);
            if ($m[1] === [] || implode('', array_map(static fn (string $t): string => $values[$t] ?? '', $m[1])) !== '') {
                $keep[] = $line;
            }
        }

        return trim(implode("\n", $keep));
    }

    /** Whether every condition on a block or step holds. */
    private static function shown(array $item, array $w, array $values): bool
    {
        $date = !empty($w['days'][0]['next']);
        foreach ($item['when'] ?? [] as $rule) {
            $value = $values[$rule['if']] ?? '';
            $same = mb_strtolower($value) === mb_strtolower($rule['value'] ?? '');
            $ok = match ($rule['if']) {
                'self_registered'    => $w['self'] ?? false,
                'officer_registered' => !($w['self'] ?? false),
                'no_waiver'          => !$w['waivered'],
                'has_waiver'         => $w['waivered'],
                'has_date'           => $date,
                'no_date'            => !$date,
                default              => match ($rule['op'] ?? 'set') {
                    'empty' => $value === '',
                    'is'    => $same,
                    'not'   => !$same,
                    default => $value !== '',
                },
            };
            if (!$ok) {
                return false;
            }
        }

        return true;
    }

    private static function fill(string $text, array $values, callable $escape): string
    {
        return (string) preg_replace_callback(self::TAG, static function (array $m) use ($values, $escape): string {
            $value = $values[$m[1]] ?? '';

            // The words after | are part of the text, so already escaped where it is.
            return $value !== '' ? $escape($value) : ($m[2] ?? self::TAGS[$m[1]][1] ?? '');
        }, $text);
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
        $plain = static function (string $text, ?array $row = null) use ($values): string {
            $row ??= $values;
            $text = (string) preg_replace_callback(
                self::LINK,
                static fn (array $m): string => self::url($m[2], $row) === '' ? $m[1] : $m[1] . ' (' . $m[2] . ')',
                $text
            );
            $text = (string) preg_replace(self::ITALIC, '$1', str_replace('**', '', $text));

            return self::line($text, $row);
        };
        $body = static function (string $text, ?array $row = null) use ($plain): string {
            $out = [];
            foreach (self::parts($text) as [$kind, $words]) {
                if ($kind === 'ul' || $kind === 'ol') {
                    foreach ($words as $i => $item) {
                        $words[$i] = ($kind === 'ul' ? '* ' : ($i + 1) . '. ') . $plain($item, $row);
                    }
                    $out[] = implode("\n", $words);
                } else {
                    $out[] = $kind === 'h' ? mb_strtoupper($plain($words, $row)) : $plain($words, $row);
                }
            }

            return implode("\n\n", $out);
        };
        $link = static fn (string $label, string $url): string => $label === '' || self::url($url, $values) === ''
            ? '' : $plain($label) . ': ' . self::url($url, $values);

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
                case 'columns':
                    foreach ($b['items'] as $i => $item) {
                        $part[] = ($i > 0 ? "\n" : '') . implode("\n", array_filter(
                            [$plain($item['title']), $body($item['text']), $link($item['label'], $item['url'])],
                            'strlen'
                        ));
                    }
                    break;
                case 'list':
                    foreach ($b['rows'] as $i => [$text, $row]) {
                        $part[] = ($b['look'] === 'numbers' ? ($i + 1) . '. ' : '* ') . str_replace("\n", "\n  ", $body($text, $row));
                    }
                    if ($b['rows'] === []) {
                        $part[] = $plain($b['empty']);
                    }
                    break;
                case 'officers':
                    $part[] = $plain($b['text']);
                    foreach ($w['officers'] as $o) {
                        $part[] = '* ' . $o['persona'] . ', ' . $o['role'] . ': ' . $o['does'];
                    }
                    break;
                case 'button':
                    $part[] = trim($link($b['label'], $b['url']) . "\n" . $link($b['label2'], $b['url2']));
                    break;
                case 'image':
                    $part[] = $link($b['alt'], $b['link']) ?: $plain($b['alt']);
                    break;
                case 'divider':
                    $part[] = $b['look'] === 'space' ? '' : '----------';
                    break;
                default:
                    $part[] = $body($b['text']);
            }
            $out[] = trim(implode("\n", $part));
        }

        return implode("\n\n", array_filter($out, 'strlen'));
    }
}
