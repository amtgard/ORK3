<?php

/**
 * Voting: who may vote, and how to say why not.
 *
 * The rules are VotingRules' and the arithmetic is Report::GetVotingEligible's —
 * the same two the Voting Eligible report uses, so a ballot and the report can
 * never disagree. This class only resolves which rules apply, runs the report,
 * and puts the answer into words.
 */
class VotingEligibility
{
    // For a kingdom VotingRules has no entry for: an ordinary attendance rule,
    // so voting is never impossible there. The officer pages say it is in use.
    public const DEFAULT_RULES = [
        'AttendanceRequired'  => 6,
        'MonthsWindow'        => 6,
        'MinMembershipMonths' => 0,
        'AttendanceMode'      => 'weeks',
        'ProvinceMode'        => false,
    ];

    public static function resolveRules(int $kingdom_id): array
    {
        $rules = VotingRules::rulesForKingdom($kingdom_id);
        return $rules === null
            ? ['rules' => self::DEFAULT_RULES, 'is_default' => true]
            : ['rules' => $rules, 'is_default' => false];
    }

    /** The report's rows for a scope, or for one player in it. */
    public static function players(int $kingdom_id, int $park_id = 0, int $mundane_id = 0, ?string $as_of = null): array
    {
        $args = self::resolveRules($kingdom_id)['rules'];
        $args['KingdomId'] = $kingdom_id;
        if ($park_id > 0) {
            $args['ParkId'] = $park_id;
        }
        if ($mundane_id > 0) {
            $args['MundaneId'] = $mundane_id;
        }
        if ($as_of) {
            $args['AsOf'] = $as_of;
        }
        $r = (new Report())->GetVotingEligible($args);
        return $r['Players'] ?? [];
    }

    /** Everything is in order except dues: the ballot may be held until they are recorded. */
    public static function onlyDuesMissing(array $player, array $rules): bool
    {
        return !empty($player)
            && empty($player['VotingEligible'])
            && empty($player['Suspended'])
            && !empty($player['Waivered'])
            && !empty($player['MembershipOk'])
            && empty($player['DuesOk'])
            && (int) ($player['AttCount'] ?? 0) >= (int) ($rules['AttendanceRequired'] ?? 6)
            && !empty($player['MonthsOk'])
            && !empty($player['KingdomEventOk']);
    }

    private static function unit(array $rules, int $n): string
    {
        $mode = $rules['AttendanceMode'] ?? 'weeks';
        if ($mode === 'count') {
            return $n === 1 ? 'sign-in' : 'sign-ins';
        }
        if ($mode === 'days') {
            return $n === 1 ? 'day with a sign-in' : 'days with a sign-in';
        }
        return $n === 1 ? 'week with a sign-in' : 'weeks with a sign-in';
    }

    private static function window(array $rules): string
    {
        $days = (int) ($rules['DaysWindow'] ?? 0);
        if ($days > 0) {
            return 'the last ' . $days . ' days';
        }
        return 'the last ' . (int) ($rules['MonthsWindow'] ?? 6) . ' months';
    }

    private static function date($value): string
    {
        $ts = strtotime((string) $value);
        return $ts ? date('M j, Y', $ts) : '';
    }

    /**
     * Why this player cannot vote, most serious first, and what to do about it.
     *
     * @return array{code:string, text:string, next:string, short:int}
     */
    public static function reason(bool $eligible, array $player, array $rules): array
    {
        $say = static fn ($code, $text, $next = '', $short = 0) => ['code' => $code, 'text' => $text, 'next' => $next, 'short' => $short];
        if ($eligible) {
            return $say('none', '');
        }
        if (!$player) {
            return $say('not_member', 'This vote is only for active members here.', 'If that is wrong, ask your park\'s officers to check your home park and active status.');
        }
        $park     = trim((string) ($player['ParkName'] ?? ''));
        $officers = 'Ask the officers at ' . ($park !== '' ? $park : 'your park');

        if (!empty($player['Suspended'])) {
            $until = self::date($player['SuspendedUntil'] ?? '');
            return $say('suspended', 'Your membership is suspended' . ($until !== '' ? ' until ' . $until : '') . ', so you cannot vote.');
        }
        if (empty($player['Waivered'])) {
            return $say('no_waiver', 'You need a waiver on file before you can vote.', $officers . ' to record your waiver.');
        }
        if (empty($player['MembershipOk'])) {
            $since = self::date($player['MemberSince'] ?? '');
            $need  = (int) ($rules['MinMembershipMonths'] ?? 0);
            return $say(
                'membership',
                'You need to have been a member for ' . $need . ' months to vote' . ($since !== '' ? '. Your membership here starts ' . $since : '') . '.'
            );
        }
        if (empty($player['DuesOk'])) {
            $where = !empty($rules['DuesHomeParkOnly']) && $park !== '' ? ' at ' . $park : '';
            $or    = !empty($rules['OfficeCountsAsDues']) ? ' or hold a kingdom or park office' : '';
            return $say('dues', 'You need to have paid dues' . $where . $or . ' to vote.', $officers . ' to take or record your dues.');
        }
        $need  = (int) ($rules['AttendanceRequired'] ?? 6);
        $have  = (int) ($player['AttCount'] ?? 0);
        $short = max(0, $need - $have);
        if ($short > 0) {
            $home = !empty($rules['HomeParkOnly']) ? ' at your home park' : '';
            return $say(
                'attendance',
                'You need ' . $need . ' ' . self::unit($rules, $need) . $home . ' in ' . self::window($rules) . ' to vote. You have ' . $have . '.',
                'If a sign-in is missing, ' . lcfirst($officers) . ' to add it before voting closes.',
                $short
            );
        }
        if (isset($player['MonthsOk']) && empty($player['MonthsOk'])) {
            $need_mo = (int) ($rules['MinDistinctMonths'] ?? 0);
            $have_mo = (int) ($player['MonthCount'] ?? 0);
            return $say('months', 'Your sign-ins need to fall in at least ' . $need_mo . ' different months. They fall in ' . $have_mo . '.', '', $need_mo - $have_mo);
        }
        if (isset($player['KingdomEventOk']) && empty($player['KingdomEventOk'])) {
            return $say('kingdom_event', 'You need at least one sign-in at a kingdom event in ' . self::window($rules) . ' to vote.', 'If a sign-in is missing, ask your kingdom\'s officers to add it before voting closes.');
        }
        return $say('unknown', 'You are not currently eligible to vote here.', $officers . ' to check your record.');
    }

    /** Requirements the ORK has no data for, for an officer to confirm by hand. */
    public static function caveats(array $rules): array
    {
        $out = [];
        if (!empty($rules['MinAge'])) {
            $out[] = 'Voters must be ' . (int) $rules['MinAge'] . ' or older. The ORK does not record ages, so it cannot check this.';
        }
        if (!empty($rules['WaiverAgeMonths'])) {
            $out[] = 'Waivers must have been on file for ' . (int) $rules['WaiverAgeMonths'] . ' months. The ORK records that a waiver exists, not when it was signed.';
        }
        return $out;
    }

    /** One plain sentence for the officer pages. */
    public static function summary(array $rules, bool $is_default): string
    {
        $n    = (int) ($rules['AttendanceRequired'] ?? 6);
        $dues = !empty($rules['OfficeCountsAsDues']) ? 'dues paid (or a current office)' : 'dues paid';
        if (!empty($rules['DuesHomeParkOnly'])) {
            $dues .= ' at their home park';
        }
        $line = 'Members with a waiver, ' . $dues . ', and at least ' . $n . ' ' . self::unit($rules, $n);
        if (!empty($rules['HomeParkOnly'])) {
            $line .= ' at their home park';
        }
        $line .= ' in ' . self::window($rules);
        if (!empty($rules['MinDistinctMonths'])) {
            $line .= ', spread over at least ' . (int) $rules['MinDistinctMonths'] . ' months';
        }
        if (!empty($rules['RequireKingdomEvent'])) {
            $line .= ', one of them at a kingdom event';
        }
        if ((int) ($rules['MinMembershipMonths'] ?? 0) > 0) {
            $line .= '; members for at least ' . (int) $rules['MinMembershipMonths'] . ' months';
        }
        $line .= '.';
        if ($is_default) {
            $line .= ' This kingdom has no voting rule of its own in the ORK, so this standard rule is used.';
        }
        return $line;
    }
}
