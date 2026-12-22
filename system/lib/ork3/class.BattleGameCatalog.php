<?php

/**
 * BattleGameCatalog — the battle game library's single vocabulary (spec §6.3).
 *
 * Pure: no DB, no globals. The form, the filters, validation and the read view
 * all read these constants, so they cannot disagree. Keys follow the research
 * reference's revised taxonomy (§9); objective parameters are the spec's own.
 *
 * NOTE: startup.php instantiates every class in system/lib/ork3, so the
 * constructor must stay public/default even though every method is static.
 */
final class BattleGameCatalog
{
    /** "The write-up does not say." Never a catalogue key. */
    public const UNSET = 'unset';

    // ----- Modes (ork_battlegame_mode) -------------------------------------
    public const MODES = [
        'ditch'               => 'Ditch',
        'militia'             => 'Militia',
        'full_class_no_magic' => 'Full class, no magic',
        'full_class'          => 'Full class',
        'scenario'            => 'Scenario',
        'team_quest'          => 'Team quest',
        'adventure_quest'     => 'Adventure quest',
        'sandbox_roleplay'    => 'Sandbox roleplay',
        'tournament_duel'     => 'Duels and tournaments',
        'sport_league'        => 'Sport or league',
        'other'               => 'Other',
    ];
    /** What the form's "All" button ticks (the taxonomy's `all`, never stored). */
    public const MODE_ALL = ['ditch', 'militia', 'full_class_no_magic', 'full_class'];
    /** Filter groups derived from modes, never stored. */
    public const MODE_GROUPS = [
        'classless'          => ['label' => 'No classes (Ditch or Militia)', 'modes' => ['ditch', 'militia']],
        'classes_no_casters' => ['label' => 'Classes, no casters',           'modes' => ['full_class_no_magic']],
        'full_magic'         => ['label' => 'Full magic',                    'modes' => ['full_class', 'scenario', 'team_quest', 'adventure_quest']],
    ];
    public const MODE_FITS = ['designed' => 'Designed for', 'works' => 'Also works as'];
    /** Switches a mode implies (spec §12.1). See applyModeDefaults() for the merge rule. */
    public const MODE_DEFAULTS = [
        'ditch'               => ['magic' => 'none', 'projectiles' => 'none', 'spell_balls' => 'none', 'siege' => 'none',
                                  'armor' => 'none', 'shields' => 'unbreakable', 'classes_mode' => 'none'],
        'militia'             => ['magic' => 'none', 'spell_balls' => 'none', 'classes_mode' => 'none', 'projectiles' => 'allowed'],
        'full_class_no_magic' => ['magic' => 'none', 'spell_balls' => 'none', 'classes_mode' => 'all'],
        'full_class'          => ['magic' => 'allowed', 'spell_balls' => 'allowed', 'classes_mode' => 'all'],
    ];

    // ----- Identity ---------------------------------------------------------
    public const PURPOSES = [
        'practice' => 'Practice', 'teaching_drill' => 'Teaching drill', 'warm_up' => 'Warm-up',
        'casual' => 'Casual', 'competitive' => 'Competitive', 'league' => 'League',
        'tournament' => 'Tournament', 'quest' => 'Quest', 'war_event' => 'War or event',
        'campaign_meta' => 'Campaign', 'novelty' => 'Novelty', 'filler' => 'Filler',
    ];
    public const ORIGIN_KINDS = [
        'amtgard_standard' => 'Amtgard standard', 'person' => 'A person', 'park' => 'A park',
        'kingdom' => 'A kingdom', 'other_larp' => 'Another LARP', 'media' => 'A film, book or sport',
        'internet_unknown' => 'The internet', 'original' => 'My own design', 'unknown' => 'Unknown',
    ];
    public const RULES_VERSIONS = [
        'v6' => 'Rules of Play 6', 'v7' => 'Rules of Play 7', 'v8' => 'Rules of Play 8',
        'v8_6' => 'Rules of Play 8.6', 'v9_playtest' => 'V9 playtest', 'system_agnostic' => 'Any rules version',
    ];

    // ----- Players and teams -----------------------------------------------
    public const COUNT_BASIS = ['total' => 'In total', 'per_team' => 'Per team', 'per_role' => 'Per role'];
    public const TEAM_STRUCTURES = [
        'free_for_all' => 'Free for all', 'two_team' => 'Two teams', 'multi_team' => 'Three or more teams',
        'many_small_teams' => 'Many small teams', 'asymmetric_attack_defense' => 'Attack and defend',
        'vip' => 'Protect the VIP', 'predator_prey' => 'Predator and prey', 'pve_roles' => 'Players against NPCs',
        'dynamic_switching' => 'Switching sides', 'cooperative' => 'Cooperative',
    ];
    public const TEAM_FORMATIONS = [
        'reeve_balanced' => 'Reeve balances the teams', 'squads_balanced' => 'Balanced squads',
        'quick_assignment' => 'Quick assignment', 'captains_traditional' => 'Captains pick (traditional)',
        'captains_backwards' => 'Captains pick (backwards)', 'captains_to_and_fro' => 'Captains pick (to and fro)',
        'cup_of_unbalancing' => 'Cup of Unbalancing', 'zack_morris' => 'One splits, the other chooses',
        'fixed_by_scenario' => 'Set by the scenario', 'by_company' => 'By company or household', 'random' => 'Random',
    ];
    public const TEAM_SWITCHING = [
        'none' => 'No switching', 'on_death_to_killer' => "Join your killer's side",
        'on_code_word' => 'Switch on a code word', 'winner_first_dead' => "Winners' first dead switch sides",
        'converted_on_death' => 'Converted on death', 'winner_vip_swaps' => 'Winning VIP changes sides',
    ];
    public const ROLE_ROTATION = [
        'none' => 'No rotation', 'per_round' => 'Each round', 'per_timed_period' => 'Each timed period',
        'on_score' => 'When a side scores',
    ];
    public const TEAM_SIDES = ['team' => 'Team', 'attackers' => 'Attackers', 'defenders' => 'Defenders', 'npc' => 'NPCs', 'neutral' => 'Neutral'];
    /** 'unstated': the split was not asked (quick add). A row that leaves size_mode out still takes 'even' (CHILD_ENUM_DEFAULTS), as stored games did. */
    public const TEAM_SIZE_MODES = ['even' => 'Even split', 'fixed' => 'Fixed size', 'ratio' => 'Ratio', 'remainder' => 'Everyone else', 'unstated' => 'Not stated'];
    public const ROLE_FILLED_BY = ['player' => 'A player', 'reeve' => 'A reeve', 'npc_volunteer' => 'An NPC volunteer', 'non_combatant' => 'A non-combatant'];
    public const ROLE_COUNT_MODES = ['per_team' => 'Per team', 'total' => 'In total', 'per_n_players' => 'One per N players'];
    /** Eight colour-blind-separable team colours (Okabe-Ito based), each with a shape so colour is never the only signal. */
    public const TEAM_COLORS = [
        'red'    => ['label' => 'Red',    'light' => '#D55E00', 'dark' => '#FF8A4C', 'shape' => 'circle'],
        'blue'   => ['label' => 'Blue',   'light' => '#0072B2', 'dark' => '#56A8E0', 'shape' => 'square'],
        'green'  => ['label' => 'Green',  'light' => '#009E73', 'dark' => '#3CCB9E', 'shape' => 'triangle'],
        'yellow' => ['label' => 'Yellow', 'light' => '#B89B00', 'dark' => '#F0E442', 'shape' => 'diamond'],
        'orange' => ['label' => 'Orange', 'light' => '#E69F00', 'dark' => '#FFBF40', 'shape' => 'pentagon'],
        'sky'    => ['label' => 'Sky',    'light' => '#3A9AD9', 'dark' => '#8CCBF2', 'shape' => 'hexagon'],
        'purple' => ['label' => 'Purple', 'light' => '#CC79A7', 'dark' => '#E6A8CC', 'shape' => 'star'],
        'black'  => ['label' => 'Black',  'light' => '#222222', 'dark' => '#DDDDDD', 'shape' => 'cross'],
    ];

    // ----- Winning and time -------------------------------------------------
    public const WIN_METRICS = [
        'points' => 'First to a score', 'points_time_limit' => 'Most points at the time limit',
        'hold_time' => 'Longest hold', 'defense_time' => 'Longest defense', 'kills' => 'Most kills',
        'survivors' => 'Most survivors', 'last_standing' => 'Last one standing', 'distance' => 'Farthest distance',
        'tokens' => 'Most tokens', 'objectives_completed' => 'Most objectives completed', 'none' => 'No winner',
    ];
    /** Metrics that show the target and margin fields (spec §8.3). */
    public const WIN_TARGET_METRICS = ['points', 'points_time_limit', 'kills', 'tokens'];
    public const ROUND_STRUCTURES = [
        'single_continuous' => 'One continuous game', 'rounds_until_elimination' => 'Rounds until a side is out',
        'timed_rounds' => 'Timed rounds', 'halves' => 'Halves', 'role_rotation' => 'Rounds that rotate roles',
        'best_of_n' => 'Best of N', 'repeat_as_necessary' => 'Repeat as needed', 'campaign' => 'Campaign',
        'winner_stays' => 'Winner stays on', 'round_robin' => 'Round robin',
    ];
    public const ROUND_RESETS = [
        'none' => 'No reset', 'positions_reset_only' => 'Positions reset (not a Refresh)',
        'positions_and_refresh' => 'Positions reset with a Refresh', 'full_reset' => 'Full reset',
        'hold_called' => 'A reeve calls a Hold',
    ];
    public const SETUP_EFFORT = ['none' => 'None', 'minimal' => 'Minimal', 'moderate' => 'Moderate', 'heavy' => 'Heavy'];

    // ----- Lives, respawn, refresh -----------------------------------------
    public const LIVES_MODES = [
        'unlimited' => 'Unlimited', 'single' => 'One life', 'single_per_round' => 'One life a round',
        'fixed_per_player' => 'A fixed number each', 'team_pool' => 'Team life pool', 'role_specific' => 'Depends on role',
        'per_class_cycle' => 'Lives per class (EPIC)', 'as_desired' => 'As desired', 'custom' => 'Custom',
    ];
    public const RESPAWN_TRIGGERS = [
        'instant' => 'Instant', 'count' => 'After a count', 'count_by_hit_severity' => 'Count depends on the hit',
        'next_round' => 'Next round', 'on_reset' => 'On a reset', 'group_size' => 'When enough dead gather',
        'timed_wave' => 'In timed waves', 'killer_killed' => 'When your killer dies', 'leader_event' => "On a leader's call",
        'objective_event' => 'On an objective', 'prison_rescue' => 'When rescued from jail', 'none' => 'No respawn',
    ];
    public const RESPAWN_LOCATIONS = [
        'base' => 'At base', 'respawn_zone' => 'At a respawn zone', 'where_died' => 'Where you died',
        'behind_goal' => 'Behind your goal', 'on_vip' => 'At the VIP', 'nirvana_then_base' => 'Nirvana, then base',
        'jail' => 'From jail', 'start_line' => 'At the start line',
    ];
    public const RESPAWN_STARTS = ['at_death' => 'At death', 'on_arrival_at_nirvana' => 'On reaching Nirvana', 'after_last_party_death' => "After the party's last death"];
    public const DEAD_ZONES = ['nirvana' => 'Nirvana', 'dead_zone' => 'A dead zone', 'in_place' => 'Stay where you fell', 'jail' => 'Jail', 'separate_area_in_base' => 'An area in base'];
    public const REFRESH_TRIGGERS = [
        'none' => 'No Refresh', 'optional' => 'Optional', 'standard_rules' => 'Standard Refresh rules',
        'reeve_discretion' => "The reeve's call", 'interval_minutes' => 'Every N minutes', 'half_time' => 'At half time',
        'per_point_scored' => 'After each point', 'every_n_points' => 'Every N points',
        'catch_up_losing_team' => 'The losing team catches up', 'per_role_change' => 'On each role change',
        'count_interval' => 'After every N count', 'on_special_event' => 'On a special event', 'vouchers' => 'Vouchers',
    ];
    /** Triggers that show refresh_value, and what the number means. */
    public const REFRESH_VALUE_UNITS = ['interval_minutes' => 'minutes', 'every_n_points' => 'points', 'count_interval' => 'count'];
    public const REFRESH_SCOPES = ['all' => 'Everyone', 'scoring_team' => 'The scoring team', 'losing_team' => 'The losing team', 'per_team_threshold' => 'Each team at its threshold'];
    public const HEALING = [
        'rules_default' => 'Rules default', 'none' => 'No healing', 'ground_weapon_count' => 'Ground your weapon for a count',
        'healer_corridor' => 'Healer corridor', 'class_only' => 'Class abilities only', 'custom' => 'Custom',
    ];

    // ----- Suitability (spec §12.1) ----------------------------------------
    public const CLASSES_MODES = [
        'none' => 'No classes', 'all' => 'All classes', 'restricted' => 'Some classes',
        'forced_single' => 'Everyone plays one class', 'per_role' => 'Depends on role', 'monster_allowed' => 'Monster classes allowed',
    ];
    public const TRISTATE = ['required' => 'Required', 'allowed' => 'Optional', 'none' => 'Not used'];
    /** Merge order for mode defaults: the most permissive value wins. */
    public const TRISTATE_ORDER = ['none' => 0, 'allowed' => 1, 'required' => 2];
    public const TRISTATE_FIELDS = [
        'magic' => 'Spellcasting', 'projectiles' => 'Archery and thrown weapons', 'spell_balls' => 'Thrown magic balls',
        'siege' => 'Siege weapons', 'monsters' => 'Monsters', 'magic_items' => 'Magic items',
    ];
    public const ARMOR = ['rules_default' => 'Rules default', 'none' => 'No armor', 'capped' => 'Capped'];
    public const SHIELDS = ['rules_default' => 'Rules default', 'breakable' => 'Breakable', 'unbreakable' => 'Unbreakable', 'banned' => 'No shields'];
    public const WEAPON_RULES = [
        'any' => 'Any', 'any_melee' => 'Any melee', 'single_short' => 'Single short', 'short_only' => 'Short weapons only',
        'fixed_loadout' => 'A fixed loadout', 'positional_loadout' => 'Loadout by position', 'improvised' => 'Improvised items',
    ];

    // ----- Feel and field ---------------------------------------------------
    public const BATTLE_CATEGORIES = [
        'open_field' => 'Open field', 'woods' => 'Woods', 'bridge_pass' => 'Bridge or pass',
        'castle_structure' => 'Castle or structure', 'water_feature' => 'Water feature', 'sport_pitch' => 'Sport pitch',
        'indoor' => 'Indoor', 'mixed' => 'Mixed',
    ];
    public const ROLEPLAY = ['none' => 'None', 'light' => 'Light', 'expected' => 'Expected', 'heavy' => 'Heavy'];
    /**
     * Who a game suits is two yes/no questions (newcomer_ok, youth_ok), not one pick (review game-wright-09). The old single
     * "Best for" value still arrives in imported and older exported documents: value => [newcomer_ok, youth_ok], null = not
     * stated. validateCore maps it when the document states neither flag. The 2026-12-22 migration backfills the same way.
     */
    private const LEGACY_AUDIENCE_FLAGS = [
        'newcomer' => [1, null], 'youth' => [null, 1], 'all_ages' => [1, 1], 'teaching' => [1, null],
        'veteran' => [0, null], 'competitive' => [0, null],
    ];

    // ----- Objectives -------------------------------------------------------
    public const OBJECTIVE_ROLES = ['win' => 'Wins the game', 'secondary' => 'Secondary', 'bonus' => 'Bonus', 'end' => 'Ends the game'];
    /**
     * type => [label, map (default layout marker, spec §7.6), summary [param, text, min] or null,
     *          params: key => [type int|bool|text|enum, label, min/max or max length or options, default]].
     * Parameter rules: see validateObjective().
     */
    public const OBJECTIVE_TYPES = [
        'elimination' => ['label' => 'Eliminate the other side', 'map' => 'objective', 'summary' => null, 'params' => [
            'scope' => ['type' => 'enum', 'label' => 'Who must be eliminated', 'options' => ['team' => 'The other team', 'all_others' => 'Everyone else'], 'default' => 'team'],
        ]],
        'last_player_standing' => ['label' => 'Last player standing', 'map' => 'objective', 'summary' => null, 'params' => []],
        'kill_count' => ['label' => 'Kill count', 'map' => 'objective', 'summary' => ['target', '({n} kills)', 1], 'params' => [
            'target'         => ['type' => 'int', 'label' => 'Kills to win', 'min' => 1, 'max' => 9999, 'default' => null],
            'points_by_role' => ['type' => 'bool', 'label' => "Score by each role's point value", 'default' => false],
        ]],
        'vip_assassination' => ['label' => 'Kill the VIP', 'map' => 'objective', 'summary' => null, 'params' => [
            'vip_role'  => ['type' => 'text', 'label' => 'The VIP role', 'max' => 60, 'default' => 'Captain'],
            'ends_when' => ['type' => 'enum', 'label' => 'The game ends when', 'options' => ['vip_out_of_lives' => 'The VIP runs out of lives', 'vip_killed_once' => 'The VIP is killed once'], 'default' => 'vip_out_of_lives'],
        ]],
        'capture_flag' => ['label' => 'Capture the flag', 'map' => 'flag', 'summary' => ['captures_to_win', '({n} to win)', 1], 'params' => [
            'flags_per_team'  => ['type' => 'int', 'label' => 'Flags per team', 'min' => 1, 'max' => 10, 'default' => 1],
            'captures_to_win' => ['type' => 'int', 'label' => 'Captures to win', 'min' => 1, 'max' => 50, 'default' => null],
            'own_flag_home'   => ['type' => 'bool', 'label' => 'Your own flag must be home to score', 'default' => true],
            'carrier_rule'    => ['type' => 'text', 'label' => 'Carrier rule', 'max' => 120, 'default' => ''],
        ]],
        'plant_deliver' => ['label' => 'Plant or deliver an object', 'map' => 'objective', 'summary' => ['deliveries_to_win', '({n} to win)', 2], 'params' => [
            'object'            => ['type' => 'text', 'label' => 'Object', 'max' => 60, 'default' => ''],
            'deliveries_to_win' => ['type' => 'int', 'label' => 'Deliveries to win', 'min' => 1, 'max' => 50, 'default' => 1],
            'hold_seconds'      => ['type' => 'int', 'label' => 'Hold for (seconds)', 'min' => 0, 'max' => 600, 'default' => null],
        ]],
        'payload_distance' => ['label' => 'Move the payload', 'map' => 'objective', 'summary' => null, 'params' => [
            'object'  => ['type' => 'text', 'label' => 'Payload', 'max' => 60, 'default' => ''],
            'measure' => ['type' => 'enum', 'label' => 'Won by', 'options' => ['furthest' => 'Moving it farthest', 'reach_line' => 'Reaching the line'], 'default' => 'furthest'],
        ]],
        'strike_target' => ['label' => 'Strike a target', 'map' => 'objective', 'summary' => ['strikes_to_win', '({n} to win)', 1], 'params' => [
            'target'         => ['type' => 'text', 'label' => 'Target', 'max' => 60, 'default' => 'bell'],
            'strikes_to_win' => ['type' => 'int', 'label' => 'Strikes to win', 'min' => 1, 'max' => 50, 'default' => null],
            'striker_rule'   => ['type' => 'text', 'label' => 'Who or what may strike it', 'max' => 120, 'default' => ''],
        ]],
        'control_points' => ['label' => 'Control points', 'map' => 'capture_point', 'summary' => ['points', '({n} points)', 1], 'params' => [
            'points'                     => ['type' => 'int', 'label' => 'Number of points', 'min' => 1, 'max' => 12, 'default' => null],
            'capture_by'                 => ['type' => 'text', 'label' => 'How a point is captured (chant or count)', 'max' => 120, 'default' => ''],
            'all_held_countdown_seconds' => ['type' => 'int', 'label' => 'Countdown when all are held (seconds)', 'min' => 1, 'max' => 600, 'default' => null],
            'scoring'                    => ['type' => 'enum', 'label' => 'Scoring', 'options' => ['hold_all' => 'Hold them all', 'ticks' => 'Points over time', 'most_at_end' => 'Most held at the end'], 'default' => 'ticks'],
        ]],
        'timed_hold' => ['label' => 'Hold a zone for time', 'map' => 'capture_point', 'summary' => ['zones', '({n} zones)', 2], 'params' => [
            'zones'                => ['type' => 'int', 'label' => 'Zones', 'min' => 1, 'max' => 12, 'default' => 1],
            'credit_after_seconds' => ['type' => 'int', 'label' => 'Credit after (seconds)', 'min' => 0, 'max' => 600, 'default' => null],
            'scoring'              => ['type' => 'enum', 'label' => 'Scoring', 'options' => ['most_total_time' => 'Most total time', 'points_per_interval' => 'Points per interval', 'continuous_hold' => 'One continuous hold'], 'default' => 'most_total_time'],
            'interval_seconds'     => ['type' => 'int', 'label' => 'Interval (seconds)', 'min' => 1, 'max' => 600, 'default' => null],
        ]],
        'defend_structure' => ['label' => 'Defend a structure', 'map' => 'objective', 'summary' => null, 'params' => [
            'scoring' => ['type' => 'enum', 'label' => 'Scoring', 'options' => ['longest_defense' => 'Longest defense wins', 'survive_clock' => 'Survive the clock'], 'default' => 'longest_defense'],
            'minutes' => ['type' => 'int', 'label' => 'Minutes', 'min' => 1, 'max' => 600, 'default' => null],
        ]],
        'collect_tokens' => ['label' => 'Collect tokens', 'map' => 'objective', 'summary' => null, 'params' => [
            'token' => ['type' => 'text', 'label' => 'Token', 'max' => 60, 'default' => ''],
            'count' => ['type' => 'int', 'label' => 'How many', 'min' => 1, 'max' => 500, 'default' => null],
        ]],
        'capture_players_jail' => ['label' => 'Capture players (jail)', 'map' => 'objective', 'summary' => null, 'params' => [
            'rescue_rule' => ['type' => 'text', 'label' => 'How prisoners are rescued', 'max' => 120, 'default' => ''],
        ]],
        'ball_sport' => ['label' => 'Ball sport', 'map' => 'objective', 'summary' => ['points_to_win', '(first to {n})', 1], 'params' => [
            'score_by'      => ['type' => 'text', 'label' => 'How you score', 'max' => 120, 'default' => ''],
            'points_to_win' => ['type' => 'int', 'label' => 'Points to win', 'min' => 1, 'max' => 999, 'default' => null],
            'win_margin'    => ['type' => 'int', 'label' => 'Win by', 'min' => 1, 'max' => 10, 'default' => null],
        ]],
        'escape_extraction' => ['label' => 'Escape or extract', 'map' => 'objective', 'summary' => null, 'params' => [
            'who'   => ['type' => 'text', 'label' => 'Who or what gets out', 'max' => 60, 'default' => ''],
            'count' => ['type' => 'int', 'label' => 'How many', 'min' => 1, 'max' => 200, 'default' => null],
        ]],
        'crossing_survival' => ['label' => 'Cross and survive', 'map' => 'objective', 'summary' => null, 'params' => [
            'crossings' => ['type' => 'int', 'label' => 'Crossings', 'min' => 1, 'max' => 50, 'default' => null],
        ]],
        'pve_rescue' => ['label' => 'Rescue (players against NPCs)', 'map' => 'objective', 'summary' => null, 'params' => [
            'rescue' => ['type' => 'text', 'label' => 'Who is rescued', 'max' => 60, 'default' => ''],
            'count'  => ['type' => 'int', 'label' => 'How many', 'min' => 1, 'max' => 200, 'default' => null],
        ]],
        'infection_conversion' => ['label' => 'Infection', 'map' => 'objective', 'summary' => null, 'params' => [
            'starting_infected' => ['type' => 'int', 'label' => 'Infected at the start', 'min' => 1, 'max' => 50, 'default' => 1],
            'ends_when'         => ['type' => 'enum', 'label' => 'The game ends when', 'options' => ['one_left' => 'One survivor is left', 'all_converted' => 'Everyone is converted', 'clock' => 'The clock runs out'], 'default' => 'one_left'],
        ]],
        'skill_drill' => ['label' => 'Skill drill', 'map' => 'objective', 'summary' => null, 'params' => [
            'skill' => ['type' => 'text', 'label' => 'Skill practised', 'max' => 80, 'default' => ''],
        ]],
        'territory_campaign' => ['label' => 'Territory campaign', 'map' => 'objective', 'summary' => null, 'params' => [
            'description' => ['type' => 'text', 'label' => 'How territory is won', 'max' => 300, 'default' => ''],
        ]],
        'storyline_quest' => ['label' => 'Storyline quest', 'map' => 'objective', 'summary' => null, 'params' => [
            'steps' => ['type' => 'text', 'label' => 'Steps', 'max' => 500, 'default' => ''],
        ]],
        'brawl' => ['label' => 'Brawl', 'map' => 'objective', 'summary' => null, 'params' => [
            'description' => ['type' => 'text', 'label' => 'How it works', 'max' => 300, 'default' => ''],
        ]],
        'no_winner_practice' => ['label' => 'Practice, no winner', 'map' => 'objective', 'summary' => null, 'params' => []],
        'custom' => ['label' => 'Custom', 'map' => 'objective', 'summary' => null, 'params' => [
            'description' => ['type' => 'text', 'label' => 'Describe the objective', 'max' => 300, 'default' => ''],
        ]],
    ];

    // ----- Restrictions, props, objects, zones, staff, credits -------------
    public const RESTRICTION_KINDS = [
        'class' => 'Class', 'ability' => 'Ability', 'granted_ability' => 'Ability the game grants',
        'equipment' => 'Equipment', 'enchantment' => 'Enchantment', 'monster' => 'Monster', 'magic_item' => 'Magic item',
    ];
    public const RESTRICTION_RULES = ['allowed' => 'Allowed', 'banned' => 'Banned', 'limited' => 'Limited', 'required' => 'Required'];
    public const PER = ['game' => 'a game', 'team' => 'a team', 'player' => 'a player'];
    public const PROP_KINDS = [
        'bell' => 'Bell', 'flag' => 'Flag', 'base_marker' => 'Base marker', 'boundary' => 'Boundary (cones, ribbon, rope)',
        'carried_object' => 'Carried object', 'ball' => 'Ball', 'goal' => 'Goal', 'structure' => 'Structure',
        'team_marker' => 'Team marker (sashes, tabards)', 'token' => 'Tokens', 'timer' => 'Timer', 'costume' => 'Costume',
        'map' => 'Map', 'improvised' => 'Improvised items', 'other' => 'Other',
    ];
    public const ZONE_KINDS = [
        'base' => 'Base', 'nirvana' => 'Nirvana', 'jail' => 'Jail', 'castle' => 'Castle', 'holy_ground' => 'Holy ground',
        'swamp' => 'Swamp', 'water' => 'Water', 'bridge' => 'Bridge', 'crease' => 'Crease', 'village' => 'Village',
        'scoring_zone' => 'Scoring zone', 'control_point' => 'Control point', 'other' => 'Other',
    ];
    public const STAFF_ROLES = [
        'head_reeve' => 'Head reeve', 'field_reeve' => 'Field reeve', 'base_reeve' => 'Base reeve',
        'scoring_reeve' => 'Scoring reeve', 'caller_reeve' => 'Caller reeve', 'control_point_reeve' => 'Control point reeve',
        'timekeeper_counter' => 'Timekeeper or counter', 'npc_reeve' => 'Reeve playing an NPC', 'quest_master' => 'Quest master',
        'non_combatant_helper' => 'Non-combatant helper', 'game_support' => 'Game support',
    ];
    public const CREDIT_ROLES = [
        'original_author' => 'Original author', 'adapter' => 'Adapted by', 'modifier' => 'Modified by',
        'variant_author' => 'Variant by', 'introduced_by' => 'Introduced by', 'inspired_by' => 'Inspired by', 'editor' => 'Edited by',
    ];

    // ----- Sharing ----------------------------------------------------------
    public const VISIBILITIES = ['private' => 'Only me', 'park' => 'My park', 'kingdom' => 'My kingdom', 'public' => 'Everyone'];
    public const VISIBILITY_RANK = ['private' => 0, 'park' => 1, 'kingdom' => 2, 'public' => 3];

    // ----- Ownership (phase 11) ---------------------------------------------
    public const OWNER_TYPES = ['player' => 'A player', 'park' => 'A park', 'kingdom' => 'A kingdom'];

    // ----- Limits and thresholds (one place; PHP and JS read the same numbers) --
    public const LIMITS = [
        'games_per_owner' => 300, 'creates_per_day' => 30, 'games_per_org' => 500,
        'md_chars' => 20000, 'variant_md_chars' => 5000, 'game_json_bytes' => 524288,
        'players_max' => 2000, 'minutes_max' => 1440, 'lives_max' => 999,
        'page_size' => 25, 'page_size_max' => 100, 'tag_suggest' => 10, 'tag_chars' => 30,
        'q_chars' => 100, 'reason_chars' => 300,
        // Phase 2 (BattleGameSuggest). Phase 8 adds its own keys below; phases 5 and 6 add the map keys.
        'suggest_stretch_pct' => 15, 'suggest_stretch_min' => 2,
        // Phase 8: a play at this park within `suggest_recent_days` ranks a game down hard, within `suggest_recent_mild_days` mildly;
        // `suggest_candidates` caps the rows the suggestions rank in PHP.
        'suggest_recent_days' => 14, 'suggest_recent_mild_days' => 42, 'suggest_candidates' => 500,
        // Phase 5 (field bases and the map editor). Phase 6 adds the layout keys.
        'map_doc_bytes' => 262144, 'map_depth' => 8, 'grid_min' => 4, 'grid_max' => 120,
        'map_elements' => 400, 'map_labels' => 100, 'map_nogo' => 30, 'map_annotations' => 20,
        'map_runs' => 4000, 'map_points' => 50, 'label_margin' => 10,
        'text_name' => 40, 'text_note' => 120, 'text_label' => 80,
        'fields_per_player' => 50, 'fields_per_org' => 100, 'field_rules' => 20,
        'field_notes' => 1000, 'field_name' => 120, 'field_address' => 200,
        'rule_value_text' => 120, 'rule_note' => 200, 'max_players_cap' => 2000,
        'field_change_note' => 200,
        // Review m2 (phase 5): a refusal lists at most this many problems, then one `too_many_errors`.
        'map_errors_max' => 50,
        // Phase 6 (layouts).
        'layouts_per_game' => 6, 'fit_ok_pct' => 70, 'fit_keep' => 64, 'warn_spawn_ft' => 50, 'warn_spawn_enemy_ft' => 20, 'warn_imbalance_pct' => 20,
        'warn_density_sqft' => 100, 'ring_ft_max' => 300, 'seq_max' => 99, 'field_rule_batch' => 500,
        'layout_name' => 80,
        // Review: a no-go zone this close to a base, spawn or the like is warned about; field create caps per day and kept versions per field.
        'warn_nogo_buffer_ft' => 15, 'fields_per_day' => 20, 'field_versions_max' => 200,
        // Objective stage (multi-stage quests): 1 to this.
        'stage_max' => 12,
    ];

    /**
     * Phase 8: class names (ork_class.name, matched case-insensitively) counted as "a class with spells" for the suggestion
     * panel's mode-mix hint. Only a hint: installs name their classes differently, and the hint says how many signed in as one.
     */
    public const CASTER_CLASS_NAMES = ['Bard', 'Druid', 'Healer', 'Wizard'];

    // ----- Field bases and the map editor (phase 5) --------------------------
    /** One grid cell is 5 ft. */
    public const CELL_FT = 5;

    /** Shape kinds an area uses (the other kinds are 'line' and 'point'). */
    public const MAP_SHAPES_AREA = ['cells', 'rect', 'polygon'];

    /** Field document layers => type => [label, allowed shape kinds]. Fixed; no user-made layers. */
    public const FIELD_ELEMENT_TYPES = [
        'terrain' => [
            'rough'    => ['Rough ground', ['cells', 'rect', 'polygon']],
            'water'    => ['Water',        ['cells', 'rect', 'polygon']],
            'woods'    => ['Woods',        ['cells', 'rect', 'polygon']],
            'hill'     => ['Hill',         ['cells', 'rect', 'polygon']],
            'mud'      => ['Mud',          ['cells', 'rect', 'polygon']],
            'sand'     => ['Sand',         ['cells', 'rect', 'polygon']],
            'pavement' => ['Pavement',     ['cells', 'rect', 'polygon']],
            'parking_lot' => ['Parking lot', ['cells', 'rect', 'polygon']],
        ],
        'features' => [
            'tree'         => ['Tree',          ['point']],
            'wall'         => ['Wall',          ['line']],
            'fence'        => ['Fence or wall', ['line']],
            'structure'    => ['Building',      ['cells', 'rect', 'polygon']],
            'path'         => ['Path',          ['line']],
            'road'         => ['Road',          ['line', 'cells', 'rect']],
            'hazard'       => ['Hazard',        ['point', 'cells', 'rect', 'polygon']],
            'bench'        => ['Bench',         ['point', 'line']],
            'cone'         => ['Cone',          ['point']],
            'gate'         => ['Gate',          ['point', 'line']],
            'context_area' => ['Other Space',   ['cells', 'rect', 'polygon']],
            'other'        => ['Other Object',  ['point', 'line', 'cells', 'rect', 'polygon']],
        ],
    ];

    /** The eleven colours a wall, cone, other space or other object can take: key => [label, hex]. Black, grey and white, the rainbow, brown and pink. The CSS --bgm-c rules mirror the hexes. */
    public const MAP_COLORS = [
        'black'  => ['Black',  '#1a1a1a'], 'gray'   => ['Gray',   '#8a8f98'], 'white'  => ['White',  '#ffffff'], 'red'    => ['Red',    '#d93025'], 'orange' => ['Orange', '#f57c00'],
        'yellow' => ['Yellow', '#f9c800'], 'green'  => ['Green',  '#2e9e44'], 'blue'   => ['Blue',   '#1f6fd0'], 'violet' => ['Violet', '#7b3fb5'],
        'brown'  => ['Brown',  '#7a4a24'], 'pink'   => ['Pink',   '#f48fb1'],
    ];

    /** Element types (on a field's features layer or a layout's structures layer) that take a colour, and where a cone sits inside its grid space (c = centre, else a corner). */
    public const MAP_COLORED_TYPES = ['wall', 'cone', 'context_area', 'other'];

    /** The icons an "Other Object" can show (Font Awesome Free solid; the path data is in bgm-icons.js, and a test keeps the keys in step). */
    public const MAP_ICONS = [
        'tree' => 'Tree (park)',
        'bicycle' => 'Bike rack',
        'dog' => 'Dog area',
        'faucet-drip' => 'Water fountain',
        'trash-can' => 'Trash can',
        'restroom' => 'Restrooms',
        'campground' => 'Tent or shelter',
        'fire-flame-curved' => 'Fire pit',
        'signs-post' => 'Sign post',
        'square-parking' => 'Parking',
        'graduation-cap' => 'Campus hall',
        'book' => 'Library',
        'building-columns' => 'Columned building',
        'school' => 'School building',
        'wheelchair' => 'Accessible entrance',
        'bus' => 'Bus stop',
        'utensils' => 'Dining',
        'mug-hot' => 'Coffee',
        'futbol' => 'Soccer ball',
        'basketball' => 'Basketball',
        'baseball' => 'Baseball',
        'person-running' => 'Track or running',
        'kit-medical' => 'First aid',
        'fire-extinguisher' => 'Fire extinguisher',
        'children' => 'Playground',
        'person-shelter' => 'Pavilion or shelter',
        'plug' => 'Power outlet',
        'car' => 'Drop-off or loading',
        'warehouse' => 'Storage shed',
    ];
    public const MAP_CONE_ANCHORS  = ['c', 'nw', 'ne', 'sw', 'se'];

    /** Layout document layers => type => [label, allowed shape kinds, references: subset of team|objective|zone|seq]. */
    public const LAYOUT_ELEMENT_TYPES = [
        'zones' => [
            'out_of_bounds' => ['Out of bounds', ['cells', 'rect', 'polygon'], ['zone']],
            'safe_zone'     => ['Safe zone', ['cells', 'rect', 'polygon'], ['zone', 'team']],
            'dead_zone'     => ['Dead zone / Nirvana', ['cells', 'rect', 'polygon'], ['zone', 'team']],
            'game_zone'     => ['Game zone', ['cells', 'rect', 'polygon'], ['zone', 'team']],
            'rough'         => ['Rough ground', ['cells', 'rect', 'polygon'], ['zone']],
            'water'         => ['Water', ['cells', 'rect', 'polygon'], ['zone']],
            'woods'         => ['Woods', ['cells', 'rect', 'polygon'], ['zone']],
            'hill'          => ['Hill', ['cells', 'rect', 'polygon'], ['zone']],
        ],
        'structures' => [
            'wall'      => ['Wall', ['line'], []],
            'cone'      => ['Cone', ['point'], []],
            'boundary'  => ['Boundary', ['line', 'polygon'], []],
            'gate'      => ['Gate', ['point', 'line'], []],
            'barricade' => ['Barricade', ['line'], []],
        ],
        'markers' => [
            'team_start'    => ['Team start', ['point'], ['team', 'seq']],
            'spawn'         => ['Spawn', ['point'], ['team', 'seq']],
            'respawn'       => ['Respawn', ['point'], ['team', 'seq']],
            'base'          => ['Base', ['point', 'rect'], ['team', 'zone', 'seq']],
            'flag'          => ['Flag', ['point'], ['objective', 'team', 'seq']],
            'capture_point' => ['Capture point', ['point', 'rect'], ['objective', 'team', 'seq']],
            'objective'     => ['Objective', ['point', 'rect'], ['objective', 'team', 'seq']],
            'item'          => ['Item', ['point'], ['objective', 'seq']],
            'reeve'         => ['Reeve', ['point'], ['seq']],
            'monster_start' => ['Monster start', ['point'], ['team', 'seq']],
        ],
    ];
    /** Objective type => the marker the palette offers (spec 7.6). Types not listed use 'objective'. */
    public const OBJECTIVE_MARKER = ['capture_flag' => 'flag', 'control_points' => 'capture_point', 'timed_hold' => 'capture_point', 'strike_target' => 'objective'];
    /** Zone row kind => the zones-layer type the palette offers; every other kind is 'game_zone' (the 'base' kind also offers the base marker). */
    public const ZONE_LAYOUT_TYPE = ['base' => 'base', 'nirvana' => 'dead_zone', 'jail' => 'dead_zone', 'holy_ground' => 'safe_zone', 'swamp' => 'rough', 'water' => 'water'];
    /** Site rule => the game switches it is checked against (spec 12.3). `props.structure` is the structure props. */
    public const SITE_RULE_CHECKS = [
        'no_projectiles' => ['projectiles'], 'no_thrown' => ['spell_balls', 'projectiles'], 'no_siege' => ['siege'],
        'no_stakes' => ['anchored_props'], 'no_structures' => ['props.structure'], 'max_players' => ['total_min', 'total_max'],
        'hard_surface' => ['running_heavy', 'intensity'], 'shared_space' => ['running_heavy', 'intensity'],
    ];

    /** Site rules (spec 12.2): key => [label, level: hard|soft|info, value: none|int|text]. */
    public const SITE_RULES = [
        'no_projectiles'  => ['No projectiles',                'hard', 'none'],
        'no_thrown'       => ['Nothing thrown',                'hard', 'none'],
        'no_siege'        => ['No siege weapons',              'hard', 'none'],
        'no_stakes'       => ['Nothing staked in the ground',  'hard', 'none'],
        'no_structures'   => ['No structures',                 'hard', 'none'],
        'max_players'     => ['Capacity',                      'hard', 'int'],
        'hard_surface'    => ['Hard surface',                  'soft', 'none'],
        'shared_space'    => ['Shared public space',           'soft', 'none'],
        'no_fire'         => ['No fire or pyrotechnics',       'info', 'none'],
        'no_alcohol'      => ['No alcohol',                    'info', 'none'],
        'quiet_hours'     => ['Quiet hours',                   'info', 'text'],
        'time_window'     => ['Usable hours',                  'info', 'text'],
        'permit_required' => ['Permit or booking needed',      'info', 'none'],
        'no_night_play'   => ['Closes at dusk',                'info', 'none'],
        'other'           => ['Other',                         'info', 'text'],
    ];

    /** The ground a field is on (`ork_battlegame_field.surface`, VARCHAR(12)); 'unset' is also accepted. */
    public const FIELD_SURFACES = [
        'grass' => 'Grass', 'dirt' => 'Dirt', 'sand' => 'Sand', 'gravel' => 'Gravel', 'pavement' => 'Pavement',
        'indoor_floor' => 'Indoor floor', 'mixed' => 'Mixed',
    ];
    public const FIELD_ENVIRONMENTS = ['outdoor' => 'Outdoor', 'indoor' => 'Indoor'];

    /**
     * Writable ork_battlegame columns, in form order (spec §6.1, §8.2).
     * [type, ...]: text max | url max | md max | int min max | flag (0/1, NOT NULL) |
     * bool (NULL/0/1) | enum CONST allowsUnset. 'required' => true only on title.
     */
    public const CORE_FIELDS = [
        // 1 Basics, 13 Credits and origin
        'title'               => ['text', 120, 'required' => true],
        'summary'             => ['text', 300],
        'aliases'             => ['text', 200],
        'is_modifier'         => ['flag'],
        'origin_kind'         => ['enum', 'ORIGIN_KINDS', true],
        'origin_text'         => ['text', 120],
        'rules_version'       => ['enum', 'RULES_VERSIONS', true],
        'rules_url'           => ['url', 300],
        'rules_maintainer'    => ['text', 80],
        // 2 Players and staff
        'players_min'         => ['int', 1, 2000],
        'players_max'         => ['int', 1, 2000],
        'players_ideal_min'   => ['int', 1, 2000],
        'players_ideal_max'   => ['int', 1, 2000],
        'count_basis'         => ['enum', 'COUNT_BASIS', false],
        'alternates'          => ['int', 0, 50],
        'players_note'        => ['text', 120],
        'reeves_min'          => ['int', 0, 50],
        'reeves_ideal'        => ['int', 0, 50],
        // 3 Teams and roles
        'team_structure'      => ['enum', 'TEAM_STRUCTURES', true],
        'team_count_min'      => ['int', 0, 50],
        'team_count_max'      => ['int', 0, 50],
        'team_size_fixed'     => ['int', 1, 50],
        'team_formation'      => ['enum', 'TEAM_FORMATIONS', true],
        'team_switching'      => ['enum', 'TEAM_SWITCHING', false],
        'role_rotation'       => ['enum', 'ROLE_ROTATION', false],
        'uneven_ok'           => ['bool'],
        'teams_note'          => ['text', 120],
        // 4 Lives, respawn, refresh
        'lives_mode'          => ['enum', 'LIVES_MODES', true],
        'lives_count'         => ['int', 1, 999],
        'lives_formula'       => ['text', 60],
        'out_term'            => ['text', 30],
        'out_fallback'        => ['text', 120],
        'lives_note'          => ['text', 120],
        'respawn_trigger'     => ['enum', 'RESPAWN_TRIGGERS', true],
        'respawn_location'    => ['enum', 'RESPAWN_LOCATIONS', true],
        'respawn_seconds'     => ['int', 0, 3600],
        'respawn_seconds_max' => ['int', 0, 3600],
        'respawn_start'       => ['enum', 'RESPAWN_STARTS', true],
        'respawn_group'       => ['int', 1, 50],
        'respawn_delay_ok'    => ['bool'],
        'alive_call'          => ['text', 30],
        'dead_zone'           => ['enum', 'DEAD_ZONES', true],
        'respawn_note'        => ['text', 120],
        'refresh_trigger'     => ['enum', 'REFRESH_TRIGGERS', true],
        'refresh_value'       => ['int', 1, 999],
        'refresh_scope'       => ['enum', 'REFRESH_SCOPES', true],
        'refresh_note'        => ['text', 120],
        'healing'             => ['enum', 'HEALING', true],
        // 5 Objectives and winning
        'win_metric'          => ['enum', 'WIN_METRICS', true],
        'win_score_target'    => ['int', 1, 9999],
        'win_margin'          => ['int', 1, 50],
        'tie_breaker'         => ['text', 200],
        // 6 Rounds and time
        'round_structure'     => ['enum', 'ROUND_STRUCTURES', true],
        'rounds_count'        => ['int', 1, 99],
        'round_minutes_min'   => ['int', 1, 1440],
        'round_minutes_max'   => ['int', 1, 1440],
        'round_reset'         => ['enum', 'ROUND_RESETS', true],
        'time_limit'          => ['int', 1, 1440],
        'time_limit_max'      => ['int', 1, 1440],
        'duration_min'        => ['int', 1, 1440],
        'duration_max'        => ['int', 1, 1440],
        'setup_minutes'       => ['int', 0, 1440],
        'setup_effort'        => ['enum', 'SETUP_EFFORT', true],
        'briefing_minutes'    => ['int', 0, 60],
        'secret_timing'       => ['text', 120],
        'timing_note'         => ['text', 120],
        // 7 Classes and equipment
        'classes_mode'        => ['enum', 'CLASSES_MODES', true],
        'magic'               => ['enum', 'TRISTATE', true],
        'projectiles'         => ['enum', 'TRISTATE', true],
        'spell_balls'         => ['enum', 'TRISTATE', true],
        'siege'               => ['enum', 'TRISTATE', true],
        'monsters'            => ['enum', 'TRISTATE', true],
        'magic_items'         => ['enum', 'TRISTATE', true],
        'armor'               => ['enum', 'ARMOR', true],
        'armor_cap'           => ['int', 1, 12],
        'shields'             => ['enum', 'SHIELDS', true],
        'weapon_rule'         => ['enum', 'WEAPON_RULES', true],
        'weapon_note'         => ['text', 200],
        // 9 Field
        'battle_category'     => ['enum', 'BATTLE_CATEGORIES', true],
        'field_w_ft'          => ['int', 5, 3000],
        'field_h_ft'          => ['int', 5, 3000],
        'field_needs'         => ['text', 200],
        // 10 Rules text
        'flavor_md'           => ['md', 20000],
        'description_md'      => ['md', 20000],
        'setup_md'            => ['md', 20000],
        'rules_md'            => ['md', 20000],
        'win_md'              => ['md', 20000],
        // 11 Notes and feel
        'reeve_md'            => ['md', 20000],
        'safety_md'           => ['md', 20000],
        'balance_md'          => ['md', 20000],
        'complexity'          => ['int', 1, 5],
        'intensity'           => ['int', 1, 5],
        'running_heavy'       => ['bool'],
        'roleplay'            => ['enum', 'ROLEPLAY', true],
        'newcomer_ok'         => ['bool'],
        'youth_ok'            => ['bool'],
    ];
    /** Pairs where the second must be >= the first when both are set. */
    public const CORE_ORDERED_PAIRS = [
        ['players_min', 'players_max'], ['players_ideal_min', 'players_ideal_max'], ['team_count_min', 'team_count_max'],
        ['reeves_min', 'reeves_ideal'], ['round_minutes_min', 'round_minutes_max'], ['time_limit', 'time_limit_max'],
        ['duration_min', 'duration_max'], ['respawn_seconds', 'respawn_seconds_max'],
    ];

    /**
     * Child lists of the game document (spec §6.2): list => [table, id column, max rows, fields].
     * Field types as CORE_FIELDS plus: ref (a team id or key), params (objective parameters, validated by type),
     * class (ork_class.class_id, checked by BattleGame against active rows), player/park/kingdom (an existing id).
     * Enum fields here are [enum, CONST, nullable]: nullable true means NULL (= the game's default) is allowed.
     */
    public const CHILD_LISTS = [
        'teams' => ['table' => 'battlegame_team', 'id' => 'team_id', 'max' => 12, 'fields' => [
            'name' => ['text', 40, 'required' => true], 'color' => ['enum', 'TEAM_COLORS', true],
            'side' => ['enum', 'TEAM_SIDES', false], 'size_mode' => ['enum', 'TEAM_SIZE_MODES', false],
            'size_min' => ['int', 1, 2000], 'size_max' => ['int', 1, 2000], 'size_ratio' => ['int', 1, 20],
            'lives_mode' => ['enum', 'LIVES_MODES', true], 'lives_count' => ['int', 1, 999], 'lives_formula' => ['text', 60],
            'respawn_trigger' => ['enum', 'RESPAWN_TRIGGERS', true], 'respawn_seconds' => ['int', 0, 3600],
            'respawn_group' => ['int', 1, 50], 'note' => ['text', 300],
        ]],
        'roles' => ['table' => 'battlegame_role', 'id' => 'role_id', 'max' => 12, 'fields' => [
            'name' => ['text', 40, 'required' => true], 'team_id' => ['ref'],
            'filled_by' => ['enum', 'ROLE_FILLED_BY', false], 'count_mode' => ['enum', 'ROLE_COUNT_MODES', false],
            'count_value' => ['int', 1, 2000], 'count_note' => ['text', 80], 'point_value' => ['int', -999, 9999],
            'class_rule' => ['text', 80], 'weapon_rule' => ['text', 80],
            'lives_mode' => ['enum', 'LIVES_MODES', true], 'lives_count' => ['int', 1, 999],
            'respawn_trigger' => ['enum', 'RESPAWN_TRIGGERS', true], 'respawn_seconds' => ['int', 0, 3600], 'note' => ['text', 300],
        ]],
        'objectives' => ['table' => 'battlegame_objective', 'id' => 'objective_id', 'max' => 12, 'fields' => [
            'type' => ['enum', 'OBJECTIVE_TYPES', false, 'required' => true], 'role' => ['enum', 'OBJECTIVE_ROLES', false],
            'team_id' => ['ref'], 'label' => ['text', 80], 'points' => ['int', 0, 9999], 'stage' => ['int', 1, 12], 'params' => ['params'], 'note' => ['text', 300],
        ]],
        'restrictions' => ['table' => 'battlegame_restriction', 'id' => 'restriction_id', 'max' => 40, 'fields' => [
            'team_id' => ['ref'], 'kind' => ['enum', 'RESTRICTION_KINDS', false, 'required' => true], 'class_id' => ['class'],
            'subject' => ['text', 60], 'rule' => ['enum', 'RESTRICTION_RULES', false, 'required' => true],
            'limit_count' => ['int', 1, 999], 'limit_per' => ['enum', 'PER', true], 'max_level' => ['int', 1, 6],
            'holder' => ['text', 60], 'uses' => ['int', 1, 99], 'note' => ['text', 200],
        ]],
        'props' => ['table' => 'battlegame_prop', 'id' => 'prop_id', 'max' => 30, 'fields' => [
            'kind' => ['enum', 'PROP_KINDS', false, 'required' => true], 'label' => ['text', 60, 'required' => true],
            'anchored' => ['flag'], 'quantity' => ['int', 1, 9999], 'quantity_per' => ['enum', 'PER', false],
            'quantity_note' => ['text', 60], 'substitute' => ['text', 120], 'required' => ['flag', 'default' => 1], 'note' => ['text', 200],
        ]],
        'variants' => ['table' => 'battlegame_variant', 'id' => 'variant_id', 'max' => 10, 'fields' => [
            'title' => ['text', 80, 'required' => true], 'credit' => ['text', 120],
            'players_min' => ['int', 1, 2000], 'players_max' => ['int', 1, 2000], 'description_md' => ['md', 5000],
        ]],
        'credits' => ['table' => 'battlegame_credit', 'id' => 'credit_id', 'max' => 10, 'fields' => [
            'role' => ['enum', 'CREDIT_ROLES', false, 'required' => true], 'person_name' => ['text', 80],
            'person_title' => ['text', 80], 'mundane_id' => ['player'], 'kingdom_id' => ['kingdom'], 'park_id' => ['park'],
            'group_text' => ['text', 80],
        ]],
        'objects' => ['table' => 'battlegame_object', 'id' => 'object_id', 'max' => 12, 'fields' => [
            'name' => ['text', 60, 'required' => true], 'quantity' => ['int', 1, 9999], 'indestructible' => ['bool'],
            'heavy' => ['bool'], 'who_can_touch' => ['text', 80], 'drop_rule' => ['text', 120], 'note' => ['text', 200],
        ]],
        'zones' => ['table' => 'battlegame_zone', 'id' => 'zone_id', 'max' => 12, 'fields' => [
            'kind' => ['enum', 'ZONE_KINDS', false, 'required' => true], 'name' => ['text', 60, 'required' => true],
            'team_id' => ['ref'], 'effect' => ['text', 200], 'size_note' => ['text', 80],
        ]],
        'staff' => ['table' => 'battlegame_staff', 'id' => 'staff_id', 'max' => 10, 'fields' => [
            'role' => ['enum', 'STAFF_ROLES', false, 'required' => true], 'quantity' => ['int', 1, 50, 'default' => 1],
            'note' => ['text', 120],
        ]],
    ];
    /** Set lists (no ids; replaced wholesale). */
    public const SET_LISTS = [
        'modes'    => ['table' => 'battlegame_mode',    'max' => 11, 'fields' => [
            'mode' => ['enum', 'MODES', false, 'required' => true], 'fit' => ['enum', 'MODE_FITS', false],
            'rule_note' => ['text', 200], 'respawn_seconds' => ['int', 0, 3600],
        ]],
        'purposes' => ['table' => 'battlegame_purpose', 'max' => 6],
        'tags'     => ['table' => 'battlegame_tag',     'max' => 8],
    ];

    // =========================================================================
    // Lookup helpers
    // =========================================================================

    /** Column defaults for non-nullable, non-required child enums left out of a row. */
    private const CHILD_ENUM_DEFAULTS = [
        'teams.side'        => 'team',
        'teams.size_mode'   => 'even',
        'roles.filled_by'   => 'player',
        'roles.count_mode'  => 'per_team',
        'objectives.role'   => 'win',
        'props.quantity_per' => 'game',
        'modes.fit'         => 'works',
    ];
    /** Column defaults for core enums whose spec does not allow 'unset'. */
    private const CORE_ENUM_DEFAULTS = ['count_basis' => 'total', 'team_switching' => 'none', 'role_rotation' => 'none'];

    private static function constMap(string $const): array
    {
        $name = self::class . '::' . $const;
        if ($const === '' || !defined($name)) {
            return [];
        }
        $v = constant($name);
        return is_array($v) ? $v : [];
    }

    /** Keys of a catalogue constant ('MODES', 'TRISTATE', ...). Unknown name gives []. */
    public static function keys(string $const): array
    {
        return array_keys(self::constMap($const));
    }

    /** True if $key is a key of $const, or $allowUnset and $key === 'unset'. */
    public static function isKey(string $const, ?string $key, bool $allowUnset = false): bool
    {
        if ($key === null) {
            return false;
        }
        if ($allowUnset && $key === self::UNSET) {
            return true;
        }
        return array_key_exists($key, self::constMap($const));
    }

    private static function lcfirstMb(string $s): string
    {
        if ($s === '') {
            return '';
        }
        return mb_strtolower(mb_substr($s, 0, 1)) . mb_substr($s, 1);
    }

    private static function label(string $const, ?string $key): string
    {
        $map = self::constMap($const);
        if ($key === null || !isset($map[$key])) {
            return '';
        }
        $v = $map[$key];
        return is_array($v) ? (string) ($v['label'] ?? '') : (string) $v;
    }

    // =========================================================================
    // Field cleaning
    // =========================================================================

    private static function cleanText($v, int $max, bool $required): array
    {
        if ($v === null) {
            $v = '';
        }
        if (!is_scalar($v) || is_bool($v)) {
            return ['', 'Use plain text.'];
        }
        $s = mb_scrub((string) $v);
        $s = (string) preg_replace('/[\x00-\x09\x0B-\x1F\x7F]/u', '', $s);
        $s = trim($s);
        if ($required && $s === '') {
            return ['', 'This is required.'];
        }
        if (mb_strlen($s) > $max) {
            return [$s, 'Keep this under ' . $max . ' characters.'];
        }
        return [$s, null];
    }

    private static function cleanInt($v, int $min, int $max, $default = null): array
    {
        if ($v === null || $v === '' || (is_string($v) && trim($v) === '')) {
            return [$default, null];
        }
        $msg = 'Use a whole number from ' . $min . ' to ' . $max . '.';
        if (is_bool($v) || is_float($v) || is_array($v) || is_object($v)) {
            return [null, $msg];
        }
        if (is_string($v)) {
            $v = trim($v);
            $re = $min < 0 ? '/^-?\d{1,9}$/' : '/^\d{1,9}$/';
            if (!preg_match($re, $v)) {
                return [null, $msg];
            }
        }
        $n = (int) $v;
        if ($n < $min || $n > $max) {
            return [null, $msg];
        }
        return [$n, null];
    }

    /** 0/1 from bool, 0/1 or "0"/"1"; false in the second slot when not a flag value. */
    private static function flagValue($v): array
    {
        if ($v === true || $v === 1 || $v === '1') {
            return [1, true];
        }
        if ($v === false || $v === 0 || $v === '0') {
            return [0, true];
        }
        return [null, false];
    }

    /**
     * Clean one field value. $ctx is 'core' or the list name; $present is false when the key was not posted.
     * Returns [value, error|null].
     */
    private static function cleanField(array $spec, $v, string $name, string $ctx, bool $present): array
    {
        $type = $spec[0];
        $required = !empty($spec['required']);
        switch ($type) {
            case 'text':
                return self::cleanText($v, (int) $spec[1], $required);
            case 'url':
                [$s, $e] = self::cleanText($v, (int) $spec[1], false);
                if ($e !== null) {
                    return [$s, $e];
                }
                if ($s === '') {
                    return ['', null];
                }
                if (!preg_match('#^https?://#i', $s) || filter_var($s, FILTER_VALIDATE_URL) === false) {
                    return [$s, 'Use a web address starting with https://.'];
                }
                return [$s, null];
            case 'md':
                if ($v === null) {
                    return [null, null];
                }
                if (!is_string($v)) {
                    return [null, 'Use plain text.'];
                }
                $s = str_replace(["\r\n", "\r"], "\n", mb_scrub($v));
                if (trim($s) === '') {
                    return [null, null];
                }
                if (mb_strlen($s) > (int) $spec[1]) {
                    return [$s, 'Keep this under ' . (int) $spec[1] . ' characters.'];
                }
                if (strlen($s) > 65535) {
                    // Wide characters (emoji) can exceed a TEXT column before the character cap.
                    return [$s, 'This text is too long to save. Shorten it.'];
                }
                return [$s, null];
            case 'int':
                return self::cleanInt($v, (int) $spec[1], (int) $spec[2], $spec['default'] ?? null);
            case 'flag':
                if ($v === null || $v === '') {
                    return [(int) ($spec['default'] ?? 0), null];
                }
                [$n, $ok] = self::flagValue($v);
                return $ok ? [$n, null] : [(int) ($spec['default'] ?? 0), 'Use yes or no.'];
            case 'bool':
                if ($v === null || $v === '') {
                    return [null, null];
                }
                [$n, $ok] = self::flagValue($v);
                return $ok ? [$n, null] : [null, 'Use yes, no or not stated.'];
            case 'enum':
                return self::cleanEnum($spec, $v, $name, $ctx, $present);
            case 'class':
            case 'player':
            case 'park':
            case 'kingdom':
                if ($v === null || $v === '' || $v === 0 || $v === '0') {
                    return [null, null];
                }
                if (is_bool($v) || is_array($v) || (!is_int($v) && !(is_string($v) && preg_match('/^\d{1,9}$/', $v)))) {
                    return [null, 'Pick from the list.'];
                }
                return (int) $v > 0 ? [(int) $v, null] : [null, 'Pick from the list.'];
            case 'ref':
                if ($v === null || $v === '' || $v === 0 || $v === '0') {
                    return [null, null];
                }
                if (is_int($v) || is_string($v)) {
                    return [$v, null];
                }
                return [null, 'Pick a team from this game.'];
        }
        return [null, null];
    }

    private static function cleanEnum(array $spec, $v, string $name, string $ctx, bool $present): array
    {
        $const = (string) $spec[1];
        $flag = !empty($spec[2]);
        $required = !empty($spec['required']);
        $isCore = $ctx === 'core';
        $blank = $v === null || $v === '' || !$present;
        if ($blank) {
            if ($required) {
                return [null, 'This is required.'];
            }
            if ($isCore) {
                return [$flag ? self::UNSET : (self::CORE_ENUM_DEFAULTS[$name] ?? self::UNSET), null];
            }
            if ($flag) {
                return [null, null];
            }
            return [self::CHILD_ENUM_DEFAULTS[$ctx . '.' . $name] ?? null, null];
        }
        if (!is_string($v)) {
            return [null, 'Pick one of the listed options.'];
        }
        if ($isCore && $flag && $v === self::UNSET) {
            return [self::UNSET, null];
        }
        if (array_key_exists($v, self::constMap($const))) {
            return [$v, null];
        }
        return [$isCore && $flag ? self::UNSET : null, 'Pick one of the listed options.'];
    }

    // =========================================================================
    // Validation
    // =========================================================================

    /**
     * Validate the core fields. Returns [clean, errors]; clean has every CORE_FIELDS key,
     * errors are keyed 'core.<field>'.
     */
    public static function validateCore(array $core): array
    {
        $clean = [];
        $errors = [];
        $core = self::withLegacyAudience($core);
        foreach (self::CORE_FIELDS as $name => $spec) {
            $present = array_key_exists($name, $core);
            [$val, $err] = self::cleanField($spec, $core[$name] ?? null, $name, 'core', $present);
            $clean[$name] = $val;
            if ($err !== null) {
                $errors['core.' . $name] = $err;
            }
        }
        foreach (self::CORE_ORDERED_PAIRS as [$a, $b]) {
            if ($clean[$a] !== null && $clean[$b] !== null && $clean[$b] < $clean[$a] && !isset($errors['core.' . $b])) {
                $errors['core.' . $b] = 'Must be at least the minimum.';
            }
        }
        return [$clean, $errors];
    }

    /**
     * A document from before game-wright-09 says "Best for" in one `audience` value. When it states neither flag, the value
     * becomes the two flags (LEGACY_AUDIENCE_FLAGS); a document that states either flag is taken as it is.
     */
    public static function withLegacyAudience(array $core): array
    {
        $old = $core['audience'] ?? null;
        unset($core['audience']);
        if (!is_string($old) || !isset(self::LEGACY_AUDIENCE_FLAGS[$old])
            || array_key_exists('newcomer_ok', $core) || array_key_exists('youth_ok', $core)) {
            return $core;
        }
        [$core['newcomer_ok'], $core['youth_ok']] = self::LEGACY_AUDIENCE_FLAGS[$old];
        return $core;
    }

    /**
     * One objective row's params. Returns [clean, errors] with errors keyed by param name.
     * Clean is an array, or an empty object when there are no params (so it stores as '{}').
     */
    public static function validateObjective(string $type, $params): array
    {
        if (!isset(self::OBJECTIVE_TYPES[$type])) {
            return [[], ['type' => 'Pick an objective type.']];
        }
        if (is_object($params)) {
            $params = (array) $params;
        }
        if (!is_array($params)) {
            $params = [];
        }
        $clean = [];
        $errors = [];
        foreach (self::OBJECTIVE_TYPES[$type]['params'] as $key => $p) {
            $v = $params[$key] ?? null;
            $default = $p['default'] ?? null;
            // A posted null says "not answered" (quick add): it is not filled with the default a missing key takes.
            if ($v === null && array_key_exists($key, $params)) {
                $clean[$key] = null;
                continue;
            }
            if ($v === null || $v === '') {
                $clean[$key] = $default;
                continue;
            }
            switch ($p['type']) {
                case 'int':
                    [$n, $e] = self::cleanInt($v, (int) $p['min'], (int) $p['max'], $default);
                    $clean[$key] = $n;
                    if ($e !== null) {
                        $errors[$key] = $e;
                    }
                    break;
                case 'bool':
                    [$n, $ok] = self::flagValue($v);
                    $clean[$key] = $ok ? (bool) $n : $default;
                    if (!$ok) {
                        $errors[$key] = 'Use yes or no.';
                    }
                    break;
                case 'text':
                    [$s, $e] = self::cleanText($v, (int) $p['max'], false);
                    $clean[$key] = $s;
                    if ($e !== null) {
                        $errors[$key] = $e;
                    }
                    break;
                case 'enum':
                    if (is_string($v) && array_key_exists($v, $p['options'])) {
                        $clean[$key] = $v;
                    } else {
                        $clean[$key] = $default;
                        $errors[$key] = 'Pick one of the listed options.';
                    }
                    break;
            }
        }
        return [$clean === [] ? (object) [] : $clean, $errors];
    }

    /** Lower-case, letters, digits, spaces and hyphens only. Null when empty or too long. */
    public static function normalizeTag(string $t): ?string
    {
        $t = mb_strtolower(mb_scrub($t));
        $t = (string) preg_replace('/\s+/u', ' ', $t);
        $t = (string) preg_replace('/[^\p{L}\p{N} \-]/u', '', $t);
        $t = trim((string) preg_replace('/ +/', ' ', $t));
        if ($t === '' || mb_strlen($t) > self::LIMITS['tag_chars']) {
            return null;
        }
        return $t;
    }

    /**
     * One child list. $existingIds = int[] of rows of this game.
     * Returns [cleanRows, errors]; errors are keyed '<index>.<field>', '<index>' for a row, '' for the row cap.
     */
    public static function validateList(string $list, $rows, array $existingIds): array
    {
        $def = self::CHILD_LISTS[$list] ?? self::SET_LISTS[$list] ?? null;
        if ($def === null || !isset($def['fields'])) {
            return [[], []];
        }
        return self::validateRows($list, $def, is_array($rows) ? array_values($rows) : [], $existingIds, empty(self::SET_LISTS[$list]));
    }

    private static function validateRows(string $list, array $def, array $rows, array $existingIds, bool $hasIdentity): array
    {
        $errors = [];
        $max = (int) $def['max'];
        if (count($rows) > $max) {
            $errors[''] = 'At most ' . $max . ' rows.';
            $rows = array_slice($rows, 0, $max);
        }
        $existing = array_flip(array_map('intval', $existingIds));
        $clean = [];
        $seenKeys = [];
        $seenIds = [];
        foreach ($rows as $i => $row) {
            if (!is_array($row)) {
                $errors[(string) $i] = 'Row is not valid.';
                continue;
            }
            $out = [];
            if ($hasIdentity) {
                $hasId = isset($row['id']) && $row['id'] !== '' && $row['id'] !== null;
                if ($hasId) {
                    $id = (is_int($row['id']) || (is_string($row['id']) && ctype_digit($row['id']))) ? (int) $row['id'] : 0;
                    if ($id <= 0 || !isset($existing[$id])) {
                        $errors[(string) $i] = 'This row is not part of this game.';
                    } elseif (isset($seenIds[$id])) {
                        $errors[(string) $i] = 'Duplicate row.';
                    } else {
                        $seenIds[$id] = true;
                        $out['id'] = $id;
                    }
                } elseif (isset($row['key']) && $row['key'] !== '') {
                    $key = $row['key'];
                    if (!is_string($key) || !preg_match('/^[a-z0-9_-]{1,12}$/', $key)) {
                        $errors[(string) $i] = 'Row key is not valid.';
                    } elseif (isset($seenKeys[$key])) {
                        $errors[(string) $i] = 'Duplicate row key.';
                    } else {
                        $seenKeys[$key] = true;
                        $out['key'] = $key;
                    }
                } else {
                    $errors[(string) $i] = 'Row has no id or key.';
                }
            }
            foreach ($def['fields'] as $name => $spec) {
                $present = array_key_exists($name, $row);
                if ($spec[0] === 'params') {
                    $type = is_string($row['type'] ?? null) ? $row['type'] : '';
                    [$val, $perr] = self::validateObjective($type, $row['params'] ?? []);
                    foreach ($perr as $pk => $pm) {
                        if ($pk !== 'type') {
                            $errors[$i . '.params.' . $pk] = $pm;
                        }
                    }
                    $out[$name] = $val;
                    continue;
                }
                [$val, $err] = self::cleanField($spec, $row[$name] ?? null, $name, $list, $present);
                $out[$name] = $val;
                if ($err !== null) {
                    $errors[$i . '.' . $name] = $err;
                }
            }
            self::rowRules($list, $out, $i, $errors);
            $clean[] = $out;
        }
        self::listRules($list, $clean, $errors);
        return [$clean, $errors];
    }

    /** Cross-field rules for one row. */
    private static function rowRules(string $list, array $row, int $i, array &$errors): void
    {
        $pairs = ['teams' => ['size_min', 'size_max'], 'variants' => ['players_min', 'players_max']];
        if (isset($pairs[$list])) {
            [$a, $b] = $pairs[$list];
            if (($row[$a] ?? null) !== null && ($row[$b] ?? null) !== null && $row[$b] < $row[$a] && !isset($errors[$i . '.' . $b])) {
                $errors[$i . '.' . $b] = 'Must be at least the minimum.';
            }
        }
        if ($list === 'restrictions') {
            if (($row['kind'] ?? null) === 'class') {
                if (($row['class_id'] ?? null) === null) {
                    $errors[$i . '.class_id'] = 'Pick a class.';
                }
            } elseif (($row['subject'] ?? '') === '' && !isset($errors[$i . '.subject'])) {
                $errors[$i . '.subject'] = 'Say what is restricted.';
            }
            if (($row['rule'] ?? null) === 'limited' && ($row['limit_count'] ?? null) === null) {
                $errors[$i . '.limit_count'] = 'How many?';
            }
        }
        if ($list === 'credits' && ($row['person_name'] ?? '') === '' && ($row['mundane_id'] ?? null) === null && ($row['group_text'] ?? '') === '') {
            $errors[$i . '.person_name'] = 'Name someone or a group.';
        }
    }

    /** Cross-row rules for one list. */
    private static function listRules(string $list, array $rows, array &$errors): void
    {
        if ($list === 'teams') {
            $seen = false;
            foreach ($rows as $i => $row) {
                if (($row['size_mode'] ?? '') === 'remainder') {
                    if ($seen && !isset($errors[$i . '.size_mode'])) {
                        $errors[$i . '.size_mode'] = 'Only one team can be everyone else.';
                    }
                    $seen = true;
                }
            }
        }
    }

    private static function validateModes($rows): array
    {
        $def = self::SET_LISTS['modes'];
        [$clean, $errors] = self::validateRows('modes', $def, is_array($rows) ? array_values($rows) : [], [], false);
        $seen = [];
        $out = [];
        foreach ($clean as $i => $row) {
            if (isset($seen[$row['mode']])) {
                $errors[$i . '.mode'] = 'Each mode can be listed once.';
                continue;
            }
            $seen[$row['mode']] = true;
            $out[] = $row;
        }
        return [$out, $errors];
    }

    private static function validatePurposes($rows): array
    {
        $errors = [];
        $out = [];
        $max = (int) self::SET_LISTS['purposes']['max'];
        foreach (is_array($rows) ? array_values($rows) : [] as $i => $p) {
            if (!is_string($p) || !array_key_exists($p, self::PURPOSES)) {
                $errors[(string) $i] = 'Pick one of the listed options.';
                continue;
            }
            $out[$p] = $p;
        }
        $out = array_values($out);
        if (count($out) > $max) {
            $errors[''] = 'At most ' . $max . ' purposes.';
            $out = array_slice($out, 0, $max);
        }
        return [$out, $errors];
    }

    private static function validateTags($rows): array
    {
        $errors = [];
        $out = [];
        $max = (int) self::SET_LISTS['tags']['max'];
        foreach (is_array($rows) ? array_values($rows) : [] as $i => $t) {
            if (!is_string($t)) {
                $errors[(string) $i] = 'Use letters, numbers, spaces and hyphens, up to ' . self::LIMITS['tag_chars'] . ' characters.';
                continue;
            }
            if (trim($t) === '') {
                continue;
            }
            $n = self::normalizeTag($t);
            if ($n === null) {
                $errors[(string) $i] = 'Use letters, numbers, spaces and hyphens, up to ' . self::LIMITS['tag_chars'] . ' characters.';
                continue;
            }
            $out[$n] = $n;
        }
        $out = array_values($out);
        if (count($out) > $max) {
            $errors[''] = 'At most ' . $max . ' tags.';
            $out = array_slice($out, 0, $max);
        }
        return [$out, $errors];
    }

    /** Prefix list-level error keys with the list name. */
    private static function prefixErrors(string $list, array $errs, array &$into): void
    {
        foreach ($errs as $k => $msg) {
            $into[$k === '' ? $list : $list . '.' . $k] = $msg;
        }
    }

    /**
     * The whole document (README 5.5). $existingIds = ['teams' => int[], ...] for this game ([] on create).
     * Returns ['doc' => clean doc, 'errors' => [key => message]] with README 5.4 error keys.
     * Team refs must be null, an id in $existingIds['teams'] still present in the posted teams, or the key
     * of a posted team. class/player/park/kingdom ids are only type-checked here.
     */
    public static function validateDocument(array $doc, array $existingIds): array
    {
        $errors = [];
        $core = is_array($doc['core'] ?? null) ? $doc['core'] : [];
        [$cleanCore, $e] = self::validateCore($core);
        $errors += $e;
        $out = ['core' => $cleanCore];

        // A list posted as a non-array is a client bug, not "delete every row" (a missing key is by design).
        foreach (array_merge(array_keys(self::CHILD_LISTS), array_keys(self::SET_LISTS)) as $list) {
            if (array_key_exists($list, $doc) && !is_array($doc[$list])) {
                $errors[$list] = 'Bad list.';
                $doc[$list] = [];
            }
        }

        [$out['modes'], $e] = self::validateModes($doc['modes'] ?? []);
        self::prefixErrors('modes', $e, $errors);
        [$out['purposes'], $e] = self::validatePurposes($doc['purposes'] ?? []);
        self::prefixErrors('purposes', $e, $errors);
        [$out['tags'], $e] = self::validateTags($doc['tags'] ?? []);
        self::prefixErrors('tags', $e, $errors);

        foreach (array_keys(self::CHILD_LISTS) as $list) {
            [$out[$list], $e] = self::validateList($list, $doc[$list] ?? [], $existingIds[$list] ?? []);
            self::prefixErrors($list, $e, $errors);
        }

        // Team references.
        $teamIds = [];
        $teamKeys = [];
        foreach ($out['teams'] as $t) {
            if (isset($t['id'])) {
                $teamIds[$t['id']] = true;
            }
            if (isset($t['key'])) {
                $teamKeys[$t['key']] = true;
            }
        }
        $existingTeams = array_flip(array_map('intval', $existingIds['teams'] ?? []));
        foreach (['roles', 'objectives', 'restrictions', 'zones'] as $list) {
            foreach ($out[$list] as $i => $row) {
                $ref = $row['team_id'] ?? null;
                if ($ref === null) {
                    continue;
                }
                if (is_string($ref) && isset($teamKeys[$ref])) {
                    continue;
                }
                if ((is_int($ref) || (is_string($ref) && ctype_digit($ref))) && isset($teamIds[(int) $ref], $existingTeams[(int) $ref])) {
                    $out[$list][$i]['team_id'] = (int) $ref;
                    continue;
                }
                $out[$list][$i]['team_id'] = null;
                $errors[$list . '.' . $i . '.team_id'] = 'Pick a team from this game.';
            }
        }

        $modeKeys = array_column($out['modes'], 'mode');
        foreach (self::consistencyErrors($cleanCore, $modeKeys) as $k => $m) {
            $errors[$k] ??= $m;
        }
        return ['doc' => $out, 'errors' => $errors];
    }

    // =========================================================================
    // Derived values
    // =========================================================================

    private static function intOrNull($v): ?int
    {
        if ($v === null || $v === '') {
            return null;
        }
        $n = (int) $v;
        return $n > 0 ? $n : null;
    }

    /** [total_min, total_max]; each int or null. */
    public static function deriveTotals(array $core, array $teams, array $roles): array
    {
        $pm = self::intOrNull($core['players_min'] ?? null);
        $px = self::intOrNull($core['players_max'] ?? null);
        $tcMin = self::intOrNull($core['team_count_min'] ?? null);
        $tcMax = self::intOrNull($core['team_count_max'] ?? null);
        $struct = (string) ($core['team_structure'] ?? self::UNSET);
        $tmin = $tcMin ?? (count($teams) ?: ($struct === 'two_team' ? 2 : null));
        $tmax = $tcMax ?? ($tcMin === null ? $tmin : null);
        $basis = (string) ($core['count_basis'] ?? 'total');

        $min = $pm;
        $max = $px;
        if ($basis === 'per_team') {
            $min = $pm !== null && $tmin !== null ? $pm * $tmin : null;
            $max = $px !== null && $tmax !== null ? $px * $tmax : null;
        } elseif ($basis === 'per_role' && count($roles) > 0) {
            $sumMin = 0;
            $sumMax = 0;
            $maxOpen = false;
            foreach ($roles as $r) {
                if (($r['filled_by'] ?? 'player') !== 'player') {
                    continue;
                }
                $c = self::intOrNull($r['count_value'] ?? null);
                $mode = (string) ($r['count_mode'] ?? 'per_team');
                if ($c === null) {
                    $maxOpen = true;
                } elseif ($mode === 'total') {
                    $sumMin += $c;
                    $sumMax += $c;
                } elseif ($mode === 'per_team') {
                    $sumMin += $tmin !== null ? $c * $tmin : 0;
                    if ($tmax !== null) {
                        $sumMax += $c * $tmax;
                    } else {
                        $maxOpen = true;
                    }
                } else {
                    $maxOpen = true;
                }
            }
            $min = $sumMin > 0 ? $sumMin : null;
            $max = $maxOpen || $sumMax <= 0 ? null : $sumMax;
        }
        $cap = self::LIMITS['players_max'];
        $min = $min === null ? null : max(1, min($cap, $min));
        $max = $max === null ? null : max(1, min($cap, $max));
        if ($min !== null && $max !== null && $max < $min) {
            $max = $min;
        }
        return [$min, $max];
    }

    /** 1 if any prop is anchored, 0 if props exist and none is, null with no props. */
    public static function deriveAnchored(array $props): ?int
    {
        if (count($props) === 0) {
            return null;
        }
        foreach ($props as $p) {
            if (!empty($p['anchored'])) {
                return 1;
            }
        }
        return 0;
    }

    private static function modeKeysOf(array $modes): array
    {
        $out = [];
        foreach ($modes as $m) {
            $k = is_array($m) ? ($m['mode'] ?? null) : $m;
            if (is_string($k) && $k !== '') {
                $out[$k] = $k;
            }
        }
        return array_values($out);
    }

    /**
     * Values the ticked modes imply for fields still 'unset'.
     * Returns ['set' => [field => value], 'mixed' => [field, ...]].
     */
    public static function applyModeDefaults(array $core, array $modes): array
    {
        $keys = self::modeKeysOf($modes);
        $result = ['set' => [], 'mixed' => []];
        if (count($keys) === 0) {
            return $result;
        }
        foreach ($keys as $k) {
            if (!isset(self::MODE_DEFAULTS[$k])) {
                return $result;
            }
        }
        $fields = [];
        foreach ($keys as $k) {
            foreach (array_keys(self::MODE_DEFAULTS[$k]) as $f) {
                $fields[$f] = true;
            }
        }
        foreach (array_keys($fields) as $f) {
            $values = [];
            foreach ($keys as $k) {
                if (!array_key_exists($f, self::MODE_DEFAULTS[$k])) {
                    continue 2;
                }
                $values[] = self::MODE_DEFAULTS[$k][$f];
            }
            $distinct = array_values(array_unique($values));
            if (array_key_exists($f, self::TRISTATE_FIELDS)) {
                usort($distinct, static fn ($a, $b) => self::TRISTATE_ORDER[$b] <=> self::TRISTATE_ORDER[$a]);
                $value = $distinct[0];
                $disagree = count($distinct) > 1;
            } else {
                if (count($distinct) > 1) {
                    continue;
                }
                $value = $distinct[0];
                $disagree = false;
            }
            if (($core[$f] ?? self::UNSET) !== self::UNSET) {
                continue;
            }
            $result['set'][$f] = $value;
            if ($disagree) {
                $result['mixed'][] = $f;
            }
        }
        return $result;
    }

    /** Save-blocking contradictions (spec 12.1). Returns [key => message], key 'core.<field>'. */
    public static function consistencyErrors(array $core, array $modes): array
    {
        $keys = self::modeKeysOf($modes);
        $errors = [];
        if (count($keys) === 0) {
            return $errors;
        }
        $classless = count(array_diff($keys, ['ditch', 'militia'])) === 0;
        if (($core['magic'] ?? '') === 'required' && $classless) {
            $errors['core.magic'] = "Spellcasting can't be required in Ditch or Militia only.";
        }
        if (($core['projectiles'] ?? '') === 'required' && $keys === ['ditch']) {
            $errors['core.projectiles'] = 'Ditch has no archery or thrown weapons.';
        }
        if (!in_array($core['classes_mode'] ?? 'unset', ['none', 'unset'], true) && $classless) {
            $errors['core.classes_mode'] = 'Ditch and Militia have no classes.';
        }
        // Full class, no magic joins them: none of these three modes allows a caster to be required.
        if (!$classless && ($core['magic'] ?? '') === 'required' && count(array_diff($keys, ['ditch', 'militia', 'full_class_no_magic'])) === 0) {
            $errors['core.magic'] = "Spellcasting can't be required when every mode is Ditch, Militia or Full class, no magic.";
        }
        return $errors;
    }

    /**
     * Non-blocking cross-checks: the same fact entered twice that now disagrees (game-wright-10, -11).
     * $doc is a game document (core + lists, as the form posts it). Returns [key => message], keys like the error keys.
     */
    public static function consistencyWarnings(array $doc): array
    {
        $core = is_array($doc['core'] ?? null) ? $doc['core'] : [];
        $list = static fn (string $k): array => is_array($doc[$k] ?? null) ? array_values($doc[$k]) : [];
        $out = [];
        $keys = self::modeKeysOf($list('modes'));

        if ($keys === ['full_class'] && ($core['magic'] ?? '') === 'none') {
            $out['core.magic'] = 'Full class allows spellcasting, but this says none. Choose Full class, no magic if that is the intent.';
        }

        // win_score_target against the win objective's own number.
        $target = self::intOrNull($core['win_score_target'] ?? null);
        if ($target !== null) {
            foreach ($list('objectives') as $o) {
                if (!is_array($o) || (($o['role'] ?? 'win') !== 'win')) {
                    continue;
                }
                $type = (string) ($o['type'] ?? '');
                $sum = self::OBJECTIVE_TYPES[$type]['summary'] ?? null;
                if (!$sum) {
                    continue;
                }
                $params = $o['params'] ?? [];
                if (is_object($params)) {
                    $params = (array) $params;
                }
                $n = is_array($params) ? self::intOrNull($params[$sum[0]] ?? null) : null;
                if ($n !== null) {
                    if ($n !== $target) {
                        $out['core.win_score_target'] = 'The win target is ' . $target . ' but the objective says ' . $n . '. Make them match.';
                    }
                    break;
                }
            }
        }

        // The VIP role should be one of the roles.
        $roleNames = [];
        foreach ($list('roles') as $r) {
            $n = mb_strtolower(trim((string) (is_array($r) ? ($r['name'] ?? '') : '')));
            if ($n !== '') {
                $roleNames[$n] = true;
            }
        }
        foreach ($list('objectives') as $i => $o) {
            if (!is_array($o) || ($o['type'] ?? '') !== 'vip_assassination' || count($roleNames) === 0) {
                continue;
            }
            $params = $o['params'] ?? [];
            if (is_object($params)) {
                $params = (array) $params;
            }
            $vip = mb_strtolower(trim((string) (is_array($params) ? ($params['vip_role'] ?? '') : '')));
            if ($vip !== '' && !isset($roleNames[$vip])) {
                $out['objectives.' . $i . '.params.vip_role'] = 'No role is named "' . trim((string) $params['vip_role']) . '". Pick one of the roles.';
            }
        }

        // Nirvana or jail said in the rules and in the zones.
        $dead = (string) ($core['dead_zone'] ?? self::UNSET);
        $zoneKinds = [];
        foreach ($list('zones') as $z) {
            $k = is_array($z) ? (string) ($z['kind'] ?? '') : '';
            if ($k === 'nirvana' || $k === 'jail') {
                $zoneKinds[$k] = true;
            }
        }
        if (($dead === 'nirvana' || $dead === 'jail') && !isset($zoneKinds[$dead])) {
            $out['core.dead_zone'] = 'The dead go to ' . self::lcfirstMb(self::DEAD_ZONES[$dead]) . ' but no zone of that kind is listed. Add one under Field and zones.';
        } elseif ($dead === 'in_place' && count($zoneKinds) > 0) {
            $out['core.dead_zone'] = 'A Nirvana or jail zone is listed, but the dead stay where they fell. Make them agree.';
        }

        // Round structure and role rotation say the same thing.
        if (($core['round_structure'] ?? '') === 'role_rotation' && ($core['role_rotation'] ?? 'none') === 'none') {
            $out['core.role_rotation'] = 'Rounds rotate roles, but role rotation is set to none. Choose when roles rotate.';
        }
        return $out;
    }

    /** Strip control characters and newlines, then trim: one line of free text (a moderation reason). */
    public static function cleanLine(string $s): string
    {
        $s = (string) preg_replace('/[\x00-\x1F\x7F]/', '', $s);
        return (string) preg_replace('/^\p{Z}+|\p{Z}+$/u', '', $s);
    }

    // =========================================================================
    // Summary line
    // =========================================================================

    /** The one-line read-out (research-style "8 to 20 players · 2 even teams · ..."). */
    public static function summaryLine(array $core, array $modes, array $teams, array $objectives): string
    {
        if (array_key_exists('total_min', $core) || array_key_exists('total_max', $core)) {
            $min = self::intOrNull($core['total_min'] ?? null);
            $max = self::intOrNull($core['total_max'] ?? null);
        } else {
            [$min, $max] = self::deriveTotals($core, $teams, []);
        }
        $parts = [];
        $parts[] = self::playersPart($min, $max);
        $parts[] = self::teamsPart($core, $teams);
        $parts[] = self::modesPart($modes);
        $parts[] = self::livesRespawnPart($core);
        $parts[] = self::objectivePart($objectives);
        return implode(' · ', array_values(array_filter($parts, static fn ($p) => $p !== '')));
    }

    private static function playersPart(?int $min, ?int $max): string
    {
        if ($min !== null && $max !== null) {
            if ($min === $max) {
                return $min . ($min === 1 ? ' player' : ' players');
            }
            return $min . ' to ' . $max . ' players';
        }
        if ($min !== null) {
            return $min . ' or more players';
        }
        if ($max !== null) {
            return 'up to ' . $max . ' players';
        }
        return '';
    }

    private static function teamsPart(array $core, array $teams): string
    {
        $struct = (string) ($core['team_structure'] ?? self::UNSET);
        if ($struct === self::UNSET || !isset(self::TEAM_STRUCTURES[$struct])) {
            return '';
        }
        if ($struct === 'two_team') {
            $even = true;
            foreach ($teams as $t) {
                if (($t['size_mode'] ?? 'even') !== 'even') {
                    $even = false;
                }
            }
            return $even ? '2 even teams' : '2 teams';
        }
        if ($struct === 'multi_team') {
            $a = self::intOrNull($core['team_count_min'] ?? null);
            $b = self::intOrNull($core['team_count_max'] ?? null);
            if ($a !== null) {
                return ($b !== null && $b !== $a) ? $a . ' to ' . $b . ' teams' : $a . ' teams';
            }
            return count($teams) > 0 ? count($teams) . ' teams' : 'three or more teams';
        }
        if ($struct === 'many_small_teams') {
            $k = self::intOrNull($core['team_size_fixed'] ?? null);
            if ($k !== null) {
                return 'teams of ' . $k;
            }
        }
        if ($struct === 'free_for_all') {
            return 'free for all';
        }
        return self::lcfirstMb(self::label('TEAM_STRUCTURES', $struct));
    }

    private static function modesPart(array $modes): string
    {
        $designed = [];
        $works = [];
        foreach ($modes as $m) {
            $key = is_array($m) ? ($m['mode'] ?? null) : $m;
            if (!is_string($key) || !isset(self::MODES[$key])) {
                continue;
            }
            if (is_array($m) && ($m['fit'] ?? 'works') === 'designed') {
                $designed[$key] = true;
            } else {
                $works[$key] = true;
            }
        }
        $all = array_keys($designed + $works);
        if (count($all) === 0) {
            return '';
        }
        if (count($all) === count(self::MODE_ALL) && count(array_diff($all, self::MODE_ALL)) === 0) {
            return 'any mode';
        }
        $labels = [];
        foreach ([$designed, $works] as $set) {
            foreach (array_keys(self::MODES) as $k) {
                if (isset($set[$k]) && !isset($labels[$k])) {
                    $labels[$k] = self::lcfirstMb(self::MODES[$k]);
                }
            }
        }
        return implode(' / ', array_values($labels));
    }

    private static function livesRespawnPart(array $core): string
    {
        $parts = [];
        $mode = (string) ($core['lives_mode'] ?? self::UNSET);
        $n = self::intOrNull($core['lives_count'] ?? null);
        $lives = '';
        switch ($mode) {
            case 'fixed_per_player':
                $lives = $n !== null ? $n . ($n === 1 ? ' life' : ' lives') : self::lcfirstMb(self::label('LIVES_MODES', $mode));
                break;
            case 'single':
                $lives = 'one life';
                break;
            case 'single_per_round':
                $lives = 'one life a round';
                break;
            case 'unlimited':
                $lives = 'unlimited lives';
                break;
            case 'team_pool':
                $lives = $n !== null ? 'team pool of ' . $n . ' lives' : 'team life pool';
                break;
            case self::UNSET:
                break;
            default:
                $lives = self::lcfirstMb(self::label('LIVES_MODES', $mode));
        }
        if ($lives !== '') {
            $parts[] = $lives;
        }
        $trigger = (string) ($core['respawn_trigger'] ?? self::UNSET);
        $secs = self::intOrNull($core['respawn_seconds'] ?? null);
        $loc = (string) ($core['respawn_location'] ?? self::UNSET);
        $locLabel = ($loc !== self::UNSET && isset(self::RESPAWN_LOCATIONS[$loc])) ? self::lcfirstMb(self::RESPAWN_LOCATIONS[$loc]) : '';
        if ($trigger === 'count' && $secs !== null) {
            $parts[] = 'respawn ' . ($locLabel !== '' ? $locLabel . ' ' : '') . 'on a ' . $secs . ' count';
        } elseif ($trigger === 'instant') {
            $parts[] = 'instant respawn';
        } elseif ($trigger !== 'none' && $trigger !== self::UNSET && isset(self::RESPAWN_TRIGGERS[$trigger])) {
            $parts[] = 'respawn: ' . self::lcfirstMb(self::RESPAWN_TRIGGERS[$trigger]);
        }
        return implode(', ', $parts);
    }

    private static function objectivePart(array $objectives): string
    {
        if (count($objectives) === 0) {
            return '';
        }
        $pick = null;
        foreach ($objectives as $o) {
            if (($o['role'] ?? 'win') === 'win') {
                $pick = $o;
                break;
            }
        }
        $pick ??= $objectives[array_key_first($objectives)];
        $type = (string) ($pick['type'] ?? '');
        if (!isset(self::OBJECTIVE_TYPES[$type])) {
            return '';
        }
        $label = trim((string) ($pick['label'] ?? ''));
        $text = $label !== '' ? $label : self::lcfirstMb(self::OBJECTIVE_TYPES[$type]['label']);
        $summary = self::OBJECTIVE_TYPES[$type]['summary'];
        if ($summary !== null) {
            $params = $pick['params'] ?? [];
            if (is_string($params)) {
                $params = json_decode($params, true) ?: [];
            }
            $params = (array) $params;
            [$param, $fmt, $min] = $summary;
            $val = $params[$param] ?? null;
            if ($val !== null && $val !== '' && (int) $val >= $min) {
                $text .= ' ' . str_replace('{n}', (string) (int) $val, $fmt);
            }
        }
        return $text;
    }

    // =========================================================================
    // Client export
    // =========================================================================

    /**
     * What the map editor's JS and tests read (phase 5): cell size, field element types, site rules and the
     * map limits. tests/fixtures/battlegame-maps/catalog-map.json is a committed copy (a unit test pins it).
     */
    public static function mapCatalog(): array
    {
        $types = [];
        foreach (self::FIELD_ELEMENT_TYPES as $layer => $list) {
            foreach ($list as $key => [$label, $shapes]) {
                $types[$layer][$key] = ['label' => $label, 'shapes' => $shapes];
            }
        }
        $rules = [];
        foreach (self::SITE_RULES as $key => [$label, $level, $value]) {
            $rules[$key] = ['label' => $label, 'level' => $level, 'value' => $value];
        }
        $limitKeys = ['map_doc_bytes', 'map_depth', 'grid_min', 'grid_max', 'map_elements', 'map_labels', 'map_nogo',
            'map_annotations', 'map_runs', 'map_points', 'label_margin', 'text_name', 'text_note', 'text_label', 'map_errors_max',
            'layouts_per_game', 'fit_ok_pct', 'fit_keep', 'warn_spawn_ft', 'warn_spawn_enemy_ft', 'warn_imbalance_pct', 'warn_density_sqft', 'ring_ft_max', 'seq_max', 'layout_name', 'warn_nogo_buffer_ft'];
        $limits = [];
        foreach ($limitKeys as $k) {
            $limits[$k] = self::LIMITS[$k];
        }
        $layoutTypes = [];
        foreach (self::LAYOUT_ELEMENT_TYPES as $layer => $list) {
            foreach ($list as $key => [$label, $shapes, $refs]) {
                $layoutTypes[$layer][$key] = ['label' => $label, 'shapes' => $shapes, 'refs' => $refs];
            }
        }
        $colors = [];
        foreach (self::TEAM_COLORS as $key => $c) {
            $colors[$key] = ['label' => $c['label'], 'light' => $c['light'], 'dark' => $c['dark'], 'shape' => $c['shape']];
        }
        return [
            'cell_ft' => self::CELL_FT, 'field_types' => $types, 'site_rules' => $rules, 'limits' => $limits,
            'layout_types' => $layoutTypes, 'objective_marker' => self::OBJECTIVE_MARKER, 'zone_layout_type' => self::ZONE_LAYOUT_TYPE,
            'team_colors' => $colors, 'site_rule_checks' => self::SITE_RULE_CHECKS,
            'map_colors' => array_map(static fn ($c) => ['label' => $c[0], 'hex' => $c[1]], self::MAP_COLORS),
            'cone_anchors' => self::MAP_CONE_ANCHORS,
            'map_icons' => self::MAP_ICONS,
            'colored_types' => self::MAP_COLORED_TYPES,
        ];
    }

    /** What BglConfig.catalog gets: every constant as plain arrays, plus 'unset' => 'Not stated' and the 'map' catalogue. */
    public static function forClient(): array
    {
        $out = ['unset' => 'Not stated'];
        foreach ((new ReflectionClass(self::class))->getReflectionConstants() as $c) {
            if ($c->isPrivate()) {
                continue;
            }
            $out[$c->getName()] = $c->getValue();
        }
        $out['map'] = self::mapCatalog();
        return $out;
    }
}
