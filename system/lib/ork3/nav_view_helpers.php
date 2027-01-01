<?php

/**
 * Nav chrome helpers for default.theme — loaded via startup.php DIR_ORK3 sweep
 * so templates can resolve viewer context without $DB.
 */

if (!function_exists('_nav_player_domain')) {
    function _nav_player_domain()
    {
        static $player = null;
        if ($player === null) {
            $player = new Player();
        }

        return $player;
    }
}

if (!function_exists('nav_home_context')) {
    /**
     * @return array<string, mixed>|null
     */
    function nav_home_context(int $mundaneId): ?array
    {
        return _nav_player_domain()->GetHomeNavContext($mundaneId);
    }
}

if (!function_exists('ork_tz_label')) {
    /**
     * Goes straight after a time: a short timezone such as "MT", which
     * timezone-labels.js shows only to viewers whose clock differs.
     *
     * @param string $at     the place's wall time, "Y-m-d H:i[:s]"; the date decides daylight saving
     * @param string $before text to put before the label, in place of a space
     */
    function ork_tz_label(?string $timezone, string $at, string $before = ''): string
    {
        if (!$timezone || $at === '') {
            return '';
        }

        return '<span class="ork-tz" data-tz="' . htmlspecialchars($timezone) . '" data-at="' . htmlspecialchars($at) . '"'
            . ($before !== '' ? ' data-before="' . htmlspecialchars($before) . '"' : '') . '></span>';
    }
}

if (!function_exists('ork_tz_picker')) {
    /**
     * A <select> for the timezone of a kingdom, park, parkday or event date. It posts
     * the chosen timezone, or '' for automatic.
     *
     * @param string $kind       one of Timezone::EVERY_KIND
     * @param int    $id         0 for one being created
     * @param string $attributes its name and id, as HTML
     */
    function ork_tz_picker(string $kind, int $id, string $attributes): string
    {
        $state  = Ork3::$Lib->timezone->pickerState($kind, $id);
        $none   = $kind === 'kingdom' && $state['chosen'] === '' && $state['automatic'] === '';
        $option = fn (string $value, string $text) => '<option value="' . htmlspecialchars($value) . '"'
            . ($value === $state['chosen'] ? ' selected' : '') . '>' . htmlspecialchars($text) . '</option>';

        $common = $others = '';
        foreach (Timezone::COMMON as $zone => $name) {
            $common .= $option($zone, $name);
        }
        foreach (array_diff(DateTimeZone::listIdentifiers(), array_keys(Timezone::COMMON)) as $zone) {
            $others .= $option($zone, str_replace('_', ' ', $zone));
        }

        return '<select ' . $attributes . ' data-original="' . htmlspecialchars($state['chosen']) . '">'
            . $option('', $none ? 'Not set' : 'Automatic' . ($state['automatic'] !== '' ? ': ' . $state['automatic'] : ''))
            . $common . '<optgroup label="By city">' . $others . '</optgroup></select>';
    }
}

if (!function_exists('nav_persona')) {
    function nav_persona(int $mundaneId, string $fallback = ''): string
    {
        $persona = _nav_player_domain()->GetPersona($mundaneId);

        return $persona !== '' ? $persona : $fallback;
    }
}

if (!function_exists('nav_needs_email_prompt')) {
    function nav_needs_email_prompt(int $mundaneId): bool
    {
        return _nav_player_domain()->NeedsEmailPrompt($mundaneId);
    }
}
