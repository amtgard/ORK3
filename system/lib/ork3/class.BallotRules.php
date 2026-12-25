<?php

/**
 * How each kingdom runs its elections and Althings, and how votes are counted.
 * Pure: no database, no session. Who may vote is NOT here — that is
 * class.VotingRules.php and Report::GetVotingEligible.
 *
 * A kingdom with its own entry gets its corpora's timing, offices and candidate
 * requirements, each with the citation an officer would look up. Every other
 * kingdom gets the neutral defaults, which require nothing the ORK cannot know.
 */
class BallotRules
{
    public const CHAIRS = ['Prime Minister', 'Regent', 'Monarch', 'GMR', 'Champion'];

    private const DEFAULTS = [
        'Corpora' => '', 'AlthingNoticeDays' => 0, 'AgendaByFirst' => false, 'ElectionMinDays' => 0, 'AgendaMonarchyOnly' => false,
        'TwoTermLimit' => false, 'CandidateMinAge' => 0, 'CandidateTests' => [], 'CandidateVoter' => false, 'VoterMinAge' => 0,
        'PetitionPercent' => 0, 'EmergencyBases' => ['called' => 'Called by the officers'], 'Cites' => [],
    ];

    private const KINGDOMS = [
        // Kingdom of Crystal Groves corpora v5.3 (revised 2026-10-01).
        17 => [
            'Corpora'            => 'KCG Corpora',
            'AlthingNoticeDays'  => 15,
            'AgendaByFirst'      => true,
            'AgendaMonarchyOnly' => true,
            'ElectionMinDays'    => 14,
            'TwoTermLimit'       => true,
            'CandidateMinAge'    => 18,
            'CandidateTests'     => ['reeve', 'corpora'],
            'CandidateVoter'     => true,
            'VoterMinAge'        => 14,
            'PetitionPercent'    => 20,
            'EmergencyBases'     => [
                'crown_pm'  => 'Kingdom Monarch and Kingdom Prime Minister agree',
                'provinces' => 'A majority of Provincial Monarchs agree',
                'petition'  => 'Petition of 20% of the Kingdom voting members',
            ],
            'Cites' => [
                'notice' => 'II.2.6', 'agenda' => 'II.2.6', 'discussion' => 'II.2.7', 'emergency' => 'II.2.8', 'sponsor' => 'II.2.5',
                'length' => 'VI.2.3.a', 'conduct' => 'II.3.1', 'majority' => 'II.3.5', 'tie' => 'II.3.6', 'one_vote' => 'II.3.7',
                'proxy' => 'II.3.9', 'candidate' => 'VI.1.1', 'limits' => 'VI.1.2', 'confidence' => 'VI.2.4', 'removal' => 'II.4.2',
                'voter' => 'I.1.2', 'lists' => 'II.3.2',
            ],
        ],
    ];

    private const CROWN    = ['monarch', 'regent', 'champion'];
    private const MIDREIGN = ['prime_minister', 'gmr'];

    private const GUILDS = [
        // office key => [label, class name as ork_class prints it]
        'guild_antipaladin' => 'Anti-Paladin', 'guild_archer' => 'Archer', 'guild_assassin' => 'Assassin', 'guild_barbarian' => 'Barbarian',
        'guild_bard' => 'Bard', 'guild_druid' => 'Druid', 'guild_healer' => 'Healer', 'guild_monk' => 'Monk', 'guild_paladin' => 'Paladin',
        'guild_scout' => 'Scout', 'guild_warrior' => 'Warrior', 'guild_wizard' => 'Wizard',
    ];

    /** @return array<string, mixed> */
    public static function forKingdom(int $kingdomId): array
    {
        return array_merge(self::DEFAULTS, self::KINGDOMS[$kingdomId] ?? []);
    }

    /**
     * Offices that can be put on a ballot: key => label, seat (the ork_officer
     * role a winner can be seated in, or null), class (guild contests: only
     * guild members vote).
     *
     * @return array<string, array{label: string, seat: ?string, class: ?string}>
     */
    public static function offices(int $kingdomId, string $scopeType): array
    {
        $out = [
            'monarch'        => ['label' => 'Monarch', 'seat' => 'Monarch', 'class' => null],
            'regent'         => ['label' => 'Regent', 'seat' => 'Regent', 'class' => null],
            'champion'       => ['label' => 'Champion', 'seat' => 'Champion', 'class' => null],
            'prime_minister' => ['label' => 'Prime Minister', 'seat' => 'Prime Minister', 'class' => null],
            'gmr'            => ['label' => 'Guildmaster of Reeves', 'seat' => 'GMR', 'class' => null],
        ];
        if ($kingdomId === 17 && $scopeType === 'kingdom') {
            $out['gmk']     = ['label' => 'Guildmaster of Knights', 'seat' => null, 'class' => null];
            $out['senator'] = ['label' => 'Senator', 'seat' => null, 'class' => null];
            foreach (self::GUILDS as $key => $class) {
                $out[$key] = ['label' => $class . ' Guildmaster', 'seat' => null, 'class' => $class];
            }
        }
        return $out;
    }

    /** @return array<string, array{label: string, offices: list<string>}> */
    public static function officeSets(int $kingdomId, string $scopeType): array
    {
        $sets = [
            'crown'    => ['label' => 'Crown election', 'offices' => self::CROWN],
            'midreign' => ['label' => 'Mid-reign election', 'offices' => self::MIDREIGN],
            'custom'   => ['label' => 'Choose offices', 'offices' => []],
        ];
        if ($kingdomId === 17 && $scopeType === 'kingdom') {
            $sets['midreign']['label'] = 'Winter Mid-reign election';
            $summer = ['label' => 'Summer Mid-reign election', 'offices' => array_merge(self::MIDREIGN, ['senator'], array_keys(self::GUILDS))];
            $sets   = ['crown' => $sets['crown'], 'midreign' => $sets['midreign'], 'summer' => $summer, 'custom' => $sets['custom']];
        }
        return $sets;
    }

    // -- what voters choose between ------------------------------------------

    /** candidates | yesno | options | none, given how many candidates are standing. */
    public static function voteFormat(string $itemType, int $standing = 0): string
    {
        switch ($itemType) {
            case 'office':
                return $standing === 0 ? 'none' : ($standing === 1 ? 'yesno' : 'candidates');
            case 'poll':
                return 'options';
            case 'discussion':
                return 'none';
            default:
                return 'yesno';
        }
    }

    // -- counting ------------------------------------------------------------

    /**
     * The result of one item. Abstentions are reported but never counted toward
     * the threshold.
     *
     * @param  array<string|int, int> $counts choice => votes, 'abstain' included
     * @return array{outcome: string, winner: ?string, leaders: list<string>, decided: int, needed: int}
     */
    public static function decide(string $format, string $threshold, array $counts): array
    {
        unset($counts['abstain']);
        $counts  = array_map('intval', $counts);
        $decided = array_sum($counts);
        $out     = ['outcome' => 'no_votes', 'winner' => null, 'leaders' => [], 'decided' => $decided, 'needed' => 0];
        if ($decided === 0) {
            return $out;
        }
        $out['needed'] = $threshold === 'two_thirds' ? (int) ceil($decided * 2 / 3) : ($threshold === 'majority' ? intdiv($decided, 2) + 1 : 0);

        if ($format === 'yesno') {
            $yes = $counts['yes'] ?? 0;
            $no  = $counts['no'] ?? 0;
            if ($threshold !== 'two_thirds' && $yes === $no) {
                return ['outcome' => 'tied', 'leaders' => ['yes', 'no']] + $out;
            }
            $passed = $threshold === 'two_thirds' ? $yes >= $out['needed'] : $yes > $no;
            return ['outcome' => $passed ? 'passed' : 'failed', 'winner' => $passed ? 'yes' : 'no'] + $out;
        }

        arsort($counts);
        $top     = max($counts);
        $leaders = array_map('strval', array_keys(array_filter($counts, fn ($n) => $n === $top)));
        if (count($leaders) === 1 && $top >= $out['needed']) {
            return ['outcome' => 'elected', 'winner' => $leaders[0], 'leaders' => $leaders] + $out;
        }
        // A tie an officer can break is one where every vote went to the tied
        // choices, or where the most votes wins. Anything else short of the
        // threshold goes to a run-off between the leaders.
        $voted = count(array_filter($counts));
        if (count($leaders) > 1 && ($threshold === 'plurality' || (count($leaders) === 2 && $voted === 2))) {
            return ['outcome' => 'tied', 'leaders' => $leaders] + $out;
        }
        if (count($leaders) === 1) {
            $rest    = array_filter($counts, fn ($n) => $n < $top && $n > 0);
            $second  = $rest ? max($rest) : 0;
            $leaders = array_merge($leaders, array_map('strval', array_keys(array_filter($rest, fn ($n) => $n === $second))));
        }
        return ['outcome' => 'runoff', 'leaders' => $leaders] + $out;
    }

    // -- who conducts and who breaks ties --------------------------------------

    /**
     * The officer who conducts a vote: the Prime Minister unless they are on the
     * ballot, then down the line (KCG II.3.1).
     *
     * @param  array<string, int> $officers role => player
     * @param  list<int>          $onBallot
     * @return array{role: string, mundane_id: int}|null
     */
    public static function conductor(array $officers, array $onBallot): ?array
    {
        foreach (self::CHAIRS as $role) {
            $id = (int) ($officers[$role] ?? 0);
            if ($id > 0 && !in_array($id, $onBallot, true)) {
                return ['role' => $role, 'mundane_id' => $id];
            }
        }
        return null;
    }

    /** Who breaks a tie: the Monarch unless the vote is about them, then the Prime Minister (KCG II.3.6). */
    public static function tieBreaker(array $officers, array $subjects): ?array
    {
        foreach (['Monarch', 'Prime Minister', 'Regent', 'GMR', 'Champion'] as $role) {
            $id = (int) ($officers[$role] ?? 0);
            if ($id > 0 && !in_array($id, $subjects, true)) {
                return ['role' => $role, 'mundane_id' => $id];
            }
        }
        return null;
    }

    /**
     * Dates for a new ballot that satisfy the rules if it is posted within three
     * days, so an officer who changes nothing gets a sound schedule.
     *
     * @return array<string, string>
     */
    public static function suggestDates(string $kind, bool $park, array $rules, int $now, bool $runoff = false): array
    {
        $day = fn (int $n, string $time, ?int $from = null) => date('Y-m-d ', strtotime('+' . $n . ' days', $from ?? $now)) . $time;
        if ($kind === 'election') {
            // A clear day between declarations closing and voting, to settle who qualifies.
            $open = $runoff ? $day(2, '08:00:00') : $day(9, '08:00:00');
            $out  = ['vote_open_at' => $open, 'vote_close_at' => $day($park ? 7 : max(7, $rules['ElectionMinDays']), '20:00:00', strtotime($open))];
            return $runoff ? $out : ['declare_close_at' => $day(7, '23:59:00')] + $out;
        }
        $posted = strtotime('+3 days', $now);
        $open   = $day($park ? 4 : max(4, $rules['AlthingNoticeDays'] + 1), '08:00:00', $posted);
        if (!$park && $rules['AgendaByFirst'] && date('Y-m', strtotime($open)) === date('Y-m', $posted)) {
            $open = date('Y-m-01 ', strtotime('first day of next month', $posted)) . '08:00:00';
        }
        return ['vote_open_at' => $open, 'vote_close_at' => $day(7, '20:00:00', strtotime($open))];
    }

    // -- before it is posted -----------------------------------------------------

    /**
     * What stands between this ballot and being posted. 'block' must be fixed;
     * 'warn' departs from the corpora and needs a written reason; 'info' is a note.
     *
     * @param  array<string, mixed>       $ballot row, dates as strings or null
     * @param  list<array<string, mixed>> $items
     * @return list<array{level: string, text: string, cite: string}>
     */
    public static function checkSchedule(array $ballot, array $items, array $rules, int $now): array
    {
        $out  = [];
        $say  = function (string $level, string $text, string $cite = '') use (&$out, $rules) {
            $out[] = ['level' => $level, 'text' => $text, 'cite' => $cite !== '' ? (string) ($rules['Cites'][$cite] ?? '') : ''];
        };
        $at   = fn (string $k) => !empty($ballot[$k]) ? (int) strtotime((string) $ballot[$k]) : 0;
        $open = $at('vote_open_at');
        $end  = $at('vote_close_at');
        $park = ($ballot['scope_type'] ?? '') === 'park';

        if (trim((string) ($ballot['title'] ?? '')) === '') {
            $say('block', 'Give it a title.');
        }
        $votable = array_filter($items, fn ($i) => $i['item_type'] !== 'discussion');
        if (!$items) {
            $say('block', $ballot['kind'] === 'election' ? 'Add at least one office.' : 'Add at least one agenda item.');
        }
        if ($votable) {
            if (!$open || !$end) {
                $say('block', 'Set when voting opens and closes.');
            } elseif ($end <= $open) {
                $say('block', 'Voting must close after it opens.');
            } elseif ($end <= $now) {
                $say('block', 'Voting would already be over.');
            }
        }

        if ($ballot['kind'] === 'election') {
            $dOpen  = $at('declare_open_at');
            $dClose = $at('declare_close_at');
            if (!$dClose) {
                $say('block', 'Set when declarations close.');
            } elseif ($dOpen && $dClose <= $dOpen) {
                $say('block', 'Declarations must close after they open.');
            } elseif ($open && $open < $dClose) {
                $say('block', 'Voting cannot open before declarations close.');
            } elseif (($ballot['status'] ?? '') === 'draft' && $dClose <= $now && !array_filter(array_merge(...array_column($items, 'candidates')), fn ($c) => in_array($c['status'], ['declared', 'qualified'], true))) {
                $say('block', 'Declarations would already be closed, and no one is standing. Choose a later date for them to close.');
            }
            $days = $rules['ElectionMinDays'];
            if (!$park && $days && $open && $end > $open && $end - $open < $days * 86400 - 3600) {
                $say('warn', 'Voting is open for ' . self::days($end - $open) . '. Elections are offered for at least ' . $days . ' days.', 'length');
            }
            return $out;
        }

        // Held online unless it also has a meeting. With nothing to vote on, vote_close_at is when discussion ends.
        if ($items && !$votable) {
            if (!$end && !$at('meeting_at')) {
                $say('block', 'Set when discussion ends.');
            } elseif (($end ?: $at('meeting_at')) <= $now) {
                $say('block', 'Discussion would already be over.');
            }
        }
        // It is "held" when voting opens, or when it meets if that is sooner.
        $starts = array_filter([$at('meeting_at'), $votable ? $open : $end]);
        $held   = $starts ? min($starts) : 0;
        if ($park || $held === 0) {
            return $out;
        }
        if (!empty($ballot['emergency_basis'])) {
            $say('info', 'Emergency Althing: ' . lcfirst($rules['EmergencyBases'][$ballot['emergency_basis']] ?? 'basis not recognized') . '.', 'emergency');
            return $out;
        }
        $posted = $at('posted_at') ?: $now;
        $notice = $rules['AlthingNoticeDays'];
        if ($notice && $held - $posted < $notice * 86400) {
            $say('warn', 'This gives ' . self::days(max(0, $held - $posted)) . ' of notice. ' . ($votable && $held === $open ? 'Voting may open' : 'The Althing may be held') . ' no earlier than ' . $notice . ' days after the agenda is posted: ' . date('F j', $posted + $notice * 86400) . ' if posted now.', 'notice');
        }
        if ($rules['AgendaByFirst'] && $posted >= strtotime(date('Y-m-01', $held))) {
            $say('warn', 'New items go on the agenda before the 1st of the month. Items posted now belong to the ' . date('F', strtotime('first day of next month', $posted)) . ' Althing.', 'agenda');
        }
        if ($votable && !empty($rules['Cites']['discussion'])) {
            $say('info', 'An item that needs discussion is voted on the month after it is added. Add it as a discussion item, then carry it to next month.', 'discussion');
        }
        return $out;
    }

    private static function days(int $seconds): string
    {
        $d = (int) round($seconds / 86400);
        return $d . ' day' . ($d === 1 ? '' : 's');
    }

    // -- candidates ----------------------------------------------------------------

    /**
     * What a candidate must show, from facts the ORK holds. state is 'yes', 'no'
     * or 'ask' (an officer has to confirm it).
     *
     * @param  array{voter: ?bool, reeve_until: ?string, corpora_until: ?string, attested: bool, holds: list<string>, suspended: bool} $facts
     * @return list<array{key: string, state: string, text: string, cite: string}>
     */
    public static function checkCandidate(array $rules, array $facts, string $asOf): array
    {
        $cite = fn (string $k) => (string) ($rules['Cites'][$k] ?? '');
        $out  = [];
        if ($facts['suspended']) {
            $out[] = ['key' => 'suspended', 'state' => 'no', 'text' => 'Currently suspended', 'cite' => ''];
        }
        if ($rules['CandidateVoter']) {
            $v     = $facts['voter'];
            $out[] = ['key' => 'voter', 'state' => $v === null ? 'ask' : ($v ? 'yes' : 'no'), 'text' => 'Voting member', 'cite' => $cite('voter')];
        }
        foreach ($rules['CandidateTests'] as $test) {
            $until = (string) ($facts[$test . '_until'] ?? '');
            $ok    = $until !== '' && $until !== '0000-00-00' && $until >= $asOf;
            $text  = ucfirst($test) . ' test ' . ($ok ? 'current through ' . date('M j, Y', strtotime($until)) : 'not current on ' . date('M j, Y', strtotime($asOf)));
            $out[] = ['key' => $test, 'state' => $ok ? 'yes' : 'no', 'text' => $text, 'cite' => $cite('candidate')];
        }
        if ($rules['CandidateMinAge']) {
            $out[] = ['key' => 'age', 'state' => 'ask', 'text' => $rules['CandidateMinAge'] . ' or older' . ($facts['attested'] ? ' (they say so)' : ''), 'cite' => $cite('candidate')];
        }
        if ($rules['TwoTermLimit']) {
            $out[] = ['key' => 'terms', 'state' => 'ask', 'text' => 'Within term limits' . ($facts['attested'] ? ' (they say so)' : ''), 'cite' => $cite('limits')];
        }
        if ($facts['holds']) {
            $out[] = ['key' => 'holds', 'state' => 'ask', 'text' => 'Now holds ' . implode(', ', $facts['holds']) . '. One Monarchy office at a time.', 'cite' => $cite('limits')];
        }
        return $out;
    }
}
