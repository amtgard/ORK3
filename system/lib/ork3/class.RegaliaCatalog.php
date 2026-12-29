<?php

/**
 * RegaliaCatalog: the measurements a player can give, the pieces of regalia
 * they unlock, and the preferences and style saved beside them. The catalog
 * lives in code; ork_regalia_value stores one row per player per field key, so
 * adding or changing a field needs no migration. Piece and measurement keys are
 * permanent once released; add measurements at the end, so printed numbers
 * keep their meaning.
 *
 * startup.php instantiates every class in this directory. Everything here is
 * static and there is no constructor.
 */
class RegaliaCatalog
{
    /**
     * Every measurement, keyed by its permanent field key. The position in this
     * list is its number on screen and in print (numberOf()).
     * warn: [low, high] in inches. Outside it we ask "keep it?" and never refuse.
     */
    public const MEASURES = [
        'head'           => ['label' => 'Around your head', 'short' => 'Head', 'group' => 'head', 'view' => 'head_front', 'helper' => 'no', 'warn' => [19, 26],
            'how' => 'Wrap the tape level around your head where a headpiece would rest: across the forehead, just above the ears. Snug, not tight.'],
        'head_over'      => ['label' => 'Ear to ear, over the top', 'short' => 'Ear to ear over the head', 'group' => 'head', 'view' => 'head_front', 'helper' => 'no', 'warn' => [10, 17],
            'how' => 'Start where the top of one ear meets your head, go straight up over the crown, and stop at the same spot on the other ear.'],
        'hood_drape'     => ['label' => 'Shoulder to shoulder, over your head', 'short' => 'Shoulder to shoulder over the head', 'group' => 'head', 'view' => 'head_front', 'helper' => 'eases', 'warn' => [20, 40],
            'how' => 'Hold the end of the tape on the point of one shoulder, take it up over the top of your head, and down to the point of the other shoulder. Look straight ahead. Let it touch your head without pulling.'],
        'neck'           => ['label' => 'Around the base of your neck', 'short' => 'Base of neck', 'group' => 'upper', 'view' => 'body_front', 'helper' => 'no', 'warn' => [10, 25],
            'how' => 'Wrap the tape around the bottom of your neck, where a necklace would sit. Leave room for one finger.'],
        'shoulder_width' => ['label' => 'Across your shoulders', 'short' => 'Shoulder width', 'group' => 'upper', 'view' => 'body_back', 'helper' => 'yes', 'warn' => [11, 26],
            'how' => 'Across your back, from the bony point of one shoulder to the other. On your own, lay a shirt that fits you flat and measure between the shoulder seams.'],
        'shoulder_round' => ['label' => 'Around your shoulders and arms', 'short' => 'Around shoulders and arms', 'group' => 'upper', 'view' => 'body_front', 'helper' => 'yes', 'warn' => [32, 80],
            'how' => 'Stand with your arms at your sides. Wrap the tape level around your shoulders and arms together, at the widest place.'],
        'chest'          => ['label' => 'Around your chest', 'short' => 'Chest', 'group' => 'body', 'view' => 'body_front', 'helper' => 'eases', 'warn' => [26, 80],
            'how' => 'Wrap the tape level around the fullest part of your chest, under your arms. Wear a thin shirt and breathe normally.'],
        'waist'          => ['label' => 'Around your waist', 'short' => 'Waist', 'group' => 'body', 'view' => 'body_front', 'helper' => 'no', 'warn' => [22, 76],
            'how' => 'Wrap the tape level around your middle, where you bend when you lean to the side. Wear a thin shirt and do not pull in.'],
        'hip'            => ['label' => 'Around your hips', 'short' => 'Hips', 'group' => 'body', 'view' => 'body_front', 'helper' => 'no', 'warn' => [27, 80],
            'how' => 'Feet together. Wrap the tape level around the widest part of your hips and seat.'],
        'belt_line'      => ['label' => 'Where your belt sits, over garb', 'short' => 'Belt line', 'group' => 'body', 'view' => 'body_front', 'helper' => 'no', 'warn' => [24, 84],
            'how' => 'Put on the garb you usually wear and wrap the tape where you like your belt to sit. Or measure a belt that fits you, from the fold at the buckle to the hole you use.'],
        'sash_loop'      => ['label' => 'Sash loop', 'short' => 'Sash loop', 'group' => 'body', 'view' => 'body_front', 'helper' => 'eases', 'warn' => [45, 95],
            'how' => 'In your usual garb, start on top of one shoulder, go across your chest to the opposite hip, then up your back to where you started. Leave it as loose as you would wear it.'],
        'shoulder_waist' => ['label' => 'Shoulder to waist', 'short' => 'Shoulder to waist', 'group' => 'down', 'view' => 'body_front', 'helper' => 'eases', 'warn' => [12, 26],
            'how' => 'From the top of your shoulder, right beside your neck, straight down your front to your waist.'],
        'shoulder_knee'  => ['label' => 'Shoulder to knee', 'short' => 'Shoulder to knee', 'group' => 'down', 'view' => 'body_front', 'helper' => 'yes', 'warn' => [27, 54],
            'how' => 'Stand straight. From the top of your shoulder, right beside your neck, down your front to the middle of your kneecap. Looking down changes the number, so have someone read it.'],
        'shoulder_floor' => ['label' => 'Shoulder to floor', 'short' => 'Shoulder to floor', 'group' => 'down', 'view' => 'body_front', 'helper' => 'yes', 'warn' => [42, 78],
            'how' => 'Stand straight in the shoes you wear with garb. From the top of your shoulder, right beside your neck, down to the floor.'],
        'upper_arm'      => ['label' => 'Around your upper arm', 'short' => 'Upper arm', 'group' => 'arm', 'view' => 'arm_bent', 'helper' => 'eases', 'warn' => [8, 30],
            'how' => 'Wrap the tape around the thickest part of your upper arm, with the arm relaxed.'],
        'sleeve'         => ['label' => 'Shoulder to wrist, arm bent', 'short' => 'Sleeve', 'group' => 'arm', 'view' => 'arm_bent', 'helper' => 'yes', 'warn' => [15, 30],
            'how' => 'Put your hand on your hip. From the bony point of your shoulder, over your elbow, to your wrist bone.'],
        'forearm'        => ['label' => 'Around your forearm', 'short' => 'Forearm', 'group' => 'arm', 'view' => 'arm_bent', 'helper' => 'no', 'warn' => [7, 20],
            'how' => 'Wrap the tape around the thickest part of your forearm, a little below the elbow.'],
        'forearm_length' => ['label' => 'Wrist to elbow crease', 'short' => 'Wrist to elbow', 'group' => 'arm', 'view' => 'arm_bent', 'helper' => 'no', 'warn' => [6, 14],
            'how' => 'From the crease at your wrist to the crease inside your elbow, arm straight.'],
        'wrist'          => ['label' => 'Around your wrist', 'short' => 'Wrist', 'group' => 'arm', 'view' => 'hand', 'helper' => 'no', 'warn' => [4.5, 11],
            'how' => 'Wrap the tape around your wrist, just over the wrist bone.'],
        'hand_round'     => ['label' => 'Around your knuckles', 'short' => 'Knuckles', 'group' => 'arm', 'view' => 'hand', 'helper' => 'no', 'warn' => [5.5, 12],
            'how' => 'Hold your hand flat. Wrap the tape around your knuckles, leaving out the thumb. Use your bigger hand.'],
        'hand_length'    => ['label' => 'Wrist to middle fingertip', 'short' => 'Hand length', 'group' => 'arm', 'view' => 'hand', 'helper' => 'no', 'warn' => [5, 11],
            'how' => 'Palm up. From the crease at your wrist to the tip of your middle finger.'],
        'below_knee'     => ['label' => 'Around your leg, below the knee', 'short' => 'Below the knee', 'group' => 'leg', 'view' => 'leg', 'helper' => 'no', 'warn' => [9, 26],
            'how' => 'Wrap the tape around your leg just below the kneecap, where a garter would stay up.'],
    ];

    /** The three sizes that cover a circlet, a hood and a sash. */
    public const STARTER = ['head', 'hood_drape', 'sash_loop'];

    /** The order nextMeasure() asks in first; belt_line would else come after the waist. */
    public const ASK_FIRST = ['head', 'hood_drape', 'sash_loop', 'belt_line'];

    public const PIECE_GROUPS = [
        'head' => 'Headwear', 'hoods' => 'Hoods and mantles', 'sashes' => 'Sashes and belts',
        'tokens' => 'Favors and jewelry', 'garb' => 'Garb', 'cloaks' => 'Cloaks',
        'arms' => 'Hands and arms', 'other' => 'Anything else',
    ];

    /**
     * Every piece. sets: alternative sufficient sets of measurements; any one
     * complete set means ready. The first set is the preferred one. [[]] means no measurement is needed.
     * nice: improves the fit, never blocks. common: listed first.
     */
    public const PIECES = [
        'headband'   => ['label' => 'Headband',                'group' => 'head',   'sets' => [['head']], 'choices' => ['head_sits']],
        'circlet'    => ['label' => 'Circlet',                 'group' => 'head',   'common' => true, 'sets' => [['head']], 'choices' => ['head_sits', 'metal']],
        'coronet'    => ['label' => 'Coronet',                 'group' => 'head',   'sets' => [['head']], 'choices' => ['head_sits', 'metal']],
        'crown'      => ['label' => 'Crown',                   'group' => 'head',   'sets' => [['head']], 'choices' => ['head_sits', 'metal']],
        'hat'        => ['label' => 'Hat',                     'group' => 'head',   'sets' => [['head']], 'nice' => ['head_over']],
        'coif'       => ['label' => 'Coif or fitted cap', 'name' => 'Coif',      'group' => 'head',   'sets' => [['head', 'head_over']]],

        'hood'       => ['label' => 'Hood or cowl', 'name' => 'Hood',            'group' => 'hoods',  'common' => true, 'sets' => [['head', 'hood_drape']], 'nice' => ['neck', 'shoulder_round'], 'choices' => ['hood_front', 'hood_mantle']],
        'mantle'     => ['label' => 'Mantle or capelet', 'name' => 'Mantle',       'group' => 'hoods',  'sets' => [['neck', 'shoulder_round']], 'choices' => ['cloak_fasten']],

        'sash'       => ['label' => 'Sash (over the shoulder)', 'name' => 'Sash', 'group' => 'sashes', 'common' => true, 'sets' => [['sash_loop']], 'choices' => ['sash_side', 'sash_width']],
        'waist_sash' => ['label' => 'Waist sash',              'group' => 'sashes', 'sets' => [['belt_line'], ['waist']], 'caution' => ['waist' => 'Measured without garb. Allow extra.']],
        'belt'       => ['label' => 'Belt',                    'group' => 'sashes', 'common' => true, 'sets' => [['belt_line'], ['waist']], 'caution' => ['waist' => 'Measured without garb. Allow extra.'], 'choices' => ['belt_sits', 'belt_width', 'belt_closure']],
        'baldric'    => ['label' => 'Baldric',                 'group' => 'sashes', 'sets' => [['sash_loop']], 'choices' => ['sash_side']],
        'garter'     => ['label' => 'Garter',                  'group' => 'sashes', 'sets' => [['below_knee']]],

        'favor'      => ['label' => 'Favor',                   'group' => 'tokens', 'common' => true, 'sets' => [[]]],
        'medallion'  => ['label' => 'Medallion',               'group' => 'tokens', 'common' => true, 'sets' => [[]], 'choices' => ['metal', 'chain_hangs']],
        'chain'      => ['label' => 'Chain',                   'group' => 'tokens', 'sets' => [[]], 'nice' => ['neck', 'shoulder_round'], 'choices' => ['metal', 'chain_hangs']],
        'brooch'     => ['label' => 'Pin or brooch', 'name' => 'Pin',           'group' => 'tokens', 'sets' => [[]], 'choices' => ['metal']],
        'torc'       => ['label' => 'Torc',                    'group' => 'tokens', 'sets' => [['neck']], 'choices' => ['metal']],
        'arm_ring'   => ['label' => 'Arm ring',                'group' => 'tokens', 'sets' => [['upper_arm']], 'choices' => ['metal']],
        'bracelet'   => ['label' => 'Bracelet',                'group' => 'tokens', 'sets' => [['wrist']], 'choices' => ['metal']],
        'spurs'      => ['label' => 'Spurs',                   'group' => 'tokens', 'sets' => [[]], 'choices' => ['metal']],
        'pouch'      => ['label' => 'Pouch',                   'group' => 'tokens', 'sets' => [[]]],

        'tabard'     => ['label' => 'Tabard (open sides)', 'name' => 'Tabard',     'group' => 'garb',   'sets' => [['chest', 'shoulder_knee', 'head'], ['shoulder_width', 'shoulder_knee', 'head']], 'choices' => ['garb_hem']],
        'surcoat'    => ['label' => 'Surcoat (closed sides)', 'name' => 'Surcoat', 'group' => 'garb', 'sets' => [['chest', 'hip', 'shoulder_knee', 'head']], 'nice' => ['shoulder_width'], 'choices' => ['garb_hem'], 'tip' => 'Closed sides. Cut the body to the larger of chest and hips.'],
        'tunic'      => ['label' => 'Tunic or shirt',         'name' => 'Tunic',   'group' => 'garb', 'sets' => [['chest', 'hip', 'shoulder_knee', 'head', 'sleeve', 'upper_arm']], 'nice' => ['shoulder_width', 'waist', 'shoulder_waist', 'hand_round'], 'choices' => ['garb_hem', 'sleeve_style'], 'tip' => 'Closed sides. Cut the body to the larger of chest and hips.'],
        'robe'       => ['label' => 'Robe or gown',           'name' => 'Robe',    'group' => 'garb', 'sets' => [['chest', 'hip', 'shoulder_floor', 'head', 'sleeve', 'upper_arm']], 'nice' => ['shoulder_width', 'waist', 'shoulder_waist', 'hand_round'], 'choices' => ['sleeve_style'], 'tip' => 'Closed sides. Cut the body to the larger of chest and hips.'],
        'stole'      => ['label' => 'Stole',                   'group' => 'garb',   'sets' => [['shoulder_knee'], ['shoulder_floor']], 'nice' => ['neck']],

        'cloak'      => ['label' => 'Cloak (long)', 'name' => 'Cloak',            'group' => 'cloaks', 'common' => true, 'sets' => [['neck', 'shoulder_floor']], 'nice' => ['shoulder_round', 'hood_drape'], 'choices' => ['cloak_fasten', 'cloak_hood']],
        'cape'       => ['label' => 'Cape (knee or shorter)', 'name' => 'Cape',  'group' => 'cloaks', 'sets' => [['neck', 'shoulder_knee']], 'nice' => ['shoulder_round'], 'choices' => ['cloak_fasten']],

        'gloves'     => ['label' => 'Gloves',                  'group' => 'arms',   'sets' => [['hand_round', 'hand_length']], 'nice' => ['wrist']],
        'bracers'    => ['label' => 'Bracers',                 'group' => 'arms',   'sets' => [['wrist', 'forearm', 'forearm_length']]],

        'banner'     => ['label' => 'Banner or pennon', 'name' => 'Banner',        'group' => 'other',  'sets' => [[]]],
        'other'      => ['label' => 'Something else',          'group' => 'other',  'sets' => [[]]],
    ];

    /** Pick-one preferences, shared across pieces like measurements are. */
    public const CHOICES = [
        'head_sits'    => ['label' => 'Where it sits',     'options' => ['forehead' => 'Low, across the forehead', 'high' => 'Higher, at the hairline']],
        'metal'        => ['label' => 'Metal color',       'options' => ['gold' => 'Gold', 'silver' => 'Silver', 'other' => 'Copper or dark']],
        'hood_front'   => ['label' => 'Hood front',        'options' => ['open' => 'Open', 'closed' => 'Closed, pulls on', 'cowl' => 'Loose cowl']],
        'hood_mantle'  => ['label' => 'Hood shoulder length', 'options' => ['neck' => 'Neck only', 'shoulder' => 'Covers the shoulders', 'elbow' => 'To the elbow']],
        'sash_side'    => ['label' => 'Shoulder it sits on', 'options' => ['left' => 'Your left', 'right' => 'Your right']],
        'sash_width'   => ['label' => 'Sash width',        'options' => ['narrow' => '2 to 3 inches', 'medium' => '4 to 5 inches', 'wide' => '6 inches or more']],
        'belt_sits'    => ['label' => 'Belt sits at',      'options' => ['waist' => 'Waist', 'hip' => 'Hips']],
        'belt_width'   => ['label' => 'Belt width',        'options' => ['narrow' => 'About 1.5 inches', 'medium' => 'About 2 inches', 'wide' => '3 inches or more']],
        'belt_closure' => ['label' => 'Belt closure',      'options' => ['buckle' => 'Buckle', 'ring' => 'Ring with a hanging tail']],
        'chain_hangs'  => ['label' => 'Chain hangs to',    'options' => ['collar' => 'Collarbone', 'chest' => 'Mid-chest', 'low' => 'Below the chest']],
        'garb_hem'     => ['label' => 'Hem falls at',      'options' => ['thigh' => 'Mid-thigh', 'knee' => 'Knee', 'calf' => 'Mid-calf']],
        'sleeve_style' => ['label' => 'Sleeves',           'options' => ['short' => 'Short', 'long' => 'Long']],
        'cloak_fasten' => ['label' => 'Fastening',         'options' => ['clasp' => 'Clasp', 'tie' => 'Tie', 'brooch' => 'Pin or brooch']],
        'cloak_hood'   => ['label' => 'Hood on the cloak', 'options' => ['yes' => 'Yes', 'no' => 'No']],
    ];

    /** Body shapes. The silhouette changes only the drawing, never a value. */
    public const SILHOUETTES = [
        'tapered'  => 'Tapered',
        'straight' => 'Straight',
        'curved'   => 'Curved',
        'full'     => 'Full',
    ];

    public const COLORS = [
        'black' => 'Black', 'grey' => 'Grey', 'white' => 'White', 'brown' => 'Brown', 'red' => 'Red', 'orange' => 'Orange',
        'yellow' => 'Yellow or gold', 'green' => 'Green', 'teal' => 'Teal', 'blue' => 'Blue', 'purple' => 'Purple', 'pink' => 'Pink',
    ];

    public const MATERIALS = [
        'wool' => 'Wool', 'leather' => 'Leather', 'fur' => 'Fur', 'silk' => 'Silk',
        'synthetics' => 'Synthetics', 'metal' => 'Bare metal on skin',
    ];

    /** Style for every piece: saved as chosen, optional, never part of readiness. */
    public const STYLE = [
        'fav_colors'      => ['label' => 'Colors I like', 'kind' => 'multi', 'options' => self::COLORS, 'max' => 5],
        'avoid_colors'    => ['label' => 'Colors to avoid', 'kind' => 'multi', 'options' => self::COLORS, 'max' => 5],
        'avoid_materials' => ['label' => 'Allergies and materials to avoid', 'kind' => 'multi', 'options' => self::MATERIALS, 'max' => 6],
        'general_notes'   => ['label' => 'Notes for makers', 'kind' => 'text', 'max' => 500],
    ];

    /** Catalog award ids whose pre-selection differs from their group's. 226 is Master. */
    public const AWARD_EXCEPTIONS = [226 => 'Masterhoods'];

    /** Award::OptionGroupLabelFor() group => [pre-selected pieces, quick adds]. */
    public const AWARD_DEFAULTS = [
        'Paragons'         => [['sash'],    ['favor']],
        'Masterhoods'      => [['hood'],    ['favor']],
        'Noble Titles'     => [['circlet'], ['coronet', 'medallion']],
        'Knighthoods'      => [['belt'],    ['chain', 'spurs']],
        'Associate Titles' => [['belt'],    ['favor']],
    ];

    public static function numberOf(string $measure): int
    {
        return (int) array_search($measure, array_keys(self::MEASURES), true) + 1;
    }

    /**
     * Is there enough to make $piece? $have lists the measurement keys on file.
     *
     * State: 'fits_anyone', 'ready' or 'missing'. Missing is
     * the shortest way to ready: what the closest set still lacks, the earlier
     * set winning a tie. Set is that set. Nice lists useful extras not on file,
     * including the preferred set's when a later one is what made it ready.
     *
     * @param list<string> $have
     * @return array{State: 'fits_anyone'|'ready'|'missing', Set: list<string>, Missing: list<string>, Nice: list<string>}
     */
    public static function readiness(string $piece, array $have): array
    {
        $def = self::PIECES[$piece] ?? null;
        if ($def === null) {
            throw new InvalidArgumentException('Unknown regalia piece.');
        }
        $best = null;
        foreach ($def['sets'] as $set) {
            $missing = array_values(array_diff($set, $have));
            if ($best === null || count($missing) < count($best['Missing'])) {
                $best = ['Set' => $set, 'Missing' => $missing];
            }
        }
        $nice = array_merge($best['Missing'] ? [] : $def['sets'][0], $def['nice'] ?? []);
        $state = $best['Set'] === [] ? 'fits_anyone' : ($best['Missing'] ? 'missing' : 'ready');

        return ['State' => $state] + $best + ['Nice' => array_values(array_diff($nice, $have))];
    }

    /** Every measurement a maker of these pieces may use, any set or nice. */
    public static function measuresFor(array $pieces): array
    {
        $keys = [];
        foreach ($pieces as $piece) {
            $def = self::PIECES[$piece] ?? ['sets' => []];
            $keys = array_merge($keys, $def['nice'] ?? [], ...$def['sets']);
        }

        return array_values(array_intersect(array_keys(self::MEASURES), $keys));
    }

    /**
     * The missing measurement worth taking next: ASK_FIRST in order, then
     * the one that finishes the most pieces (common pieces count double), then the one that brings most pieces closer, then list order.
     * Null when every piece is ready.
     */
    public static function nextMeasure(array $have): ?string
    {
        foreach (self::ASK_FIRST as $key) {
            if (!in_array($key, $have, true)) {
                return $key;
            }
        }
        $score = [];
        foreach (self::PIECES as $piece => $def) {
            $missing = array_map(static fn (array $set): array => array_values(array_diff($set, $have)), $def['sets']);
            if (in_array([], $missing, true)) {
                continue;
            }
            foreach (array_unique(array_merge(...$missing)) as $key) {
                $finishes = in_array([$key], $missing, true);
                $score[$key] = ($score[$key] ?? 0) + ($finishes ? 100 : 1) * (isset($def['common']) ? 2 : 1);
            }
        }
        $best = null;
        foreach (array_keys(self::MEASURES) as $key) {
            if (isset($score[$key]) && ($best === null || $score[$key] > $score[$best])) {
                $best = $key;
            }
        }

        return $best;
    }

    /**
     * Why a length deserves a second look, or null. Never a reason to refuse.
     * 'unit' when it would be ordinary in the other unit (57 typed as inches).
     */
    public static function secondLook(string $measure, int $units, string $unit): ?string
    {
        [$low, $high] = self::MEASURES[$measure]['warn'];
        $fits = static fn (float $inches): bool => $inches >= $low && $inches <= $high;
        $inches = $units / 254000;
        if ($fits($inches)) {
            return null;
        }

        return $fits($unit === 'in' ? $inches / 2.54 : $inches * 2.54) ? 'unit' : 'range';
    }

    /**
     * What an award pre-selects, from the planner's AwardGroup
     * (Award::OptionGroupLabelFor()) and the catalog award id. Never its name.
     *
     * @return array{Pieces: list<string>, Also: list<string>}
     */
    public static function defaultsFor(string $awardGroup, int $catalogAwardId = 0): array
    {
        $awardGroup = self::AWARD_EXCEPTIONS[$catalogAwardId] ?? $awardGroup;
        [$pieces, $also] = self::AWARD_DEFAULTS[$awardGroup] ?? [[], []];

        return ['Pieces' => $pieces, 'Also' => $also];
    }

    /**
     * Every storable key: the measurements, the piece choices, then the style.
     *
     * @return array<string, array{kind: 'length'|'choice'|'multi'|'text', label: string, options?: array<string, string>, max?: int}>
     */
    public static function fields(): array
    {
        $fields = [];
        foreach (self::MEASURES as $key => $measure) {
            $fields[$key] = ['kind' => 'length', 'label' => $measure['label']];
        }
        foreach (self::CHOICES as $key => $choice) {
            $fields[$key] = ['kind' => 'choice', 'label' => $choice['label'], 'options' => $choice['options']];
        }

        return $fields + self::STYLE;
    }

    /**
     * The keys a maker of these pieces may read: their measurements, their
     * choices and every style field, in catalog order. Unknown pieces add
     * nothing.
     *
     * @param list<string> $pieces
     * @return list<string>
     */
    public static function fieldsFor(array $pieces): array
    {
        $keys = array_merge(self::measuresFor($pieces), array_keys(self::STYLE));
        foreach ($pieces as $piece) {
            $keys = array_merge($keys, self::PIECES[$piece]['choices'] ?? []);
        }

        return array_values(array_intersect(array_keys(self::fields()), $keys));
    }

    /** The short name on chips, cards and lists. 'other' reads as its label. */
    public static function pieceName(string $piece, string $label = ''): string
    {
        if ($piece === 'other') {
            return $label !== '' ? $label : 'Regalia';
        }

        return self::PIECES[$piece]['name'] ?? self::PIECES[$piece]['label'] ?? $piece;
    }

    /**
     * Every piece in catalog order, for a page that draws its own drop-downs.
     *
     * @return list<array{Piece: string, Name: string, Label: string, Group: string, Common: bool}>
     */
    public static function pieceList(): array
    {
        $list = [];
        foreach (self::PIECES as $key => $piece) {
            $list[] = [
                'Piece' => $key,
                'Name' => $piece['name'] ?? $piece['label'],
                'Label' => $piece['label'],
                'Group' => self::PIECE_GROUPS[$piece['group']],
                'Common' => isset($piece['common']),
            ];
        }

        return $list;
    }

    /** @return array<string, array<string, string>> group label => [key => label], for drop-downs */
    public static function pieceOptions(): array
    {
        $options = [];
        foreach (self::PIECE_GROUPS as $group => $label) {
            foreach (self::PIECES as $key => $piece) {
                if ($piece['group'] === $group) {
                    $options[$label][$key] = $piece['label'];
                }
            }
        }

        return $options;
    }
}
