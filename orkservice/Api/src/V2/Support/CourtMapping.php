<?php

declare(strict_types=1);

namespace Ork\Api\V2\Support;

/** Court domain rows to API field sets, and the legacy zero-value conversions, shared by the Courts read resources. */
final class CourtMapping
{
    /** One getCourtAwards row as a CourtLine. */
    public static function mapLine(array $a): array
    {
        return [
            'line_id' => (int) $a['CourtAwardId'],
            'etag' => self::lineEtag($a['RowVersion']),
            'recipient_id' => self::id($a['MundaneId']),
            'recipient_persona' => self::text($a['Persona']),
            'recipient_is_legend' => (bool) $a['IsLegend'],
            'recipient_park_abbreviation' => self::text($a['ParkAbbrev']),
            'kingdom_award_id' => self::id($a['KingdomAwardId']),
            'award_id' => self::id($a['AwardId']),
            'award_name' => self::text($a['AwardName']),
            'is_ladder' => (bool) $a['IsLadder'],
            'is_title' => (bool) $a['IsTitle'],
            'peerage' => self::text($a['Peerage']),
            'rank' => (int) $a['Rank'],
            'recommendation_id' => self::id($a['RecommendationsId']),
            'is_walk_on' => (bool) $a['IsWalkOn'],
            'sort_order' => (int) $a['SortOrder'],
            'given_by_id' => self::id($a['GivenByMundaneId']),
            'given_by_persona' => self::text($a['GivenByPersona']),
            'pass_to_local' => (bool) $a['PassToLocal'],
            'notes' => self::text($a['Notes']),
            'public_comment' => self::text($a['PublicComment']),
            'public_comment_cleared' => (bool) $a['PublicCommentCleared'],
            'status' => (string) $a['Status'],
            'scroll_status' => (int) $a['ScrollStatus'],
            'regalia_status' => (int) $a['RegaliaStatus'],
            'scroll_maker_id' => self::id($a['ScrollMakerId']),
            'scroll_maker_persona' => self::text($a['ScrollMakerPersona']),
            'regalia_maker_id' => self::id($a['RegaliaMakerId']),
            'regalia_maker_persona' => self::text($a['RegaliaMakerPersona']),
            'rec_reason' => self::text($a['RecReason']),
            'rec_monarchy_only' => (bool) $a['RecMonarchyOnly'],
            'rec_by_persona' => self::text($a['RecByPersona']),
            'artisans' => array_map(static fn (array $r): array => [
                'artisan_id' => (int) $r['CourtAwardArtisanId'],
                'player_id' => self::id($r['MundaneId']),
                'persona' => self::text($r['Persona']),
                'is_legend' => (bool) $r['IsLegend'],
                'contribution' => (string) $r['Contribution'],
            ], $a['Artisans']),
        ];
    }

    /** One getCourtNotes row as a CourtNote. */
    public static function mapNote(array $n): array
    {
        return [
            'court_note_id' => (int) $n['CourtNoteId'],
            'title' => (string) $n['Title'],
            'details' => self::text($n['Details']),
            'sort_order' => (int) $n['SortOrder'],
        ];
    }

    public static function lineEtag(mixed $rowVersion): string
    {
        return '"rv-' . (int) $rowVersion . '"';
    }

    public static function id(mixed $v): ?int
    {
        return is_numeric($v) && (int) $v > 0 ? (int) $v : null;
    }

    public static function text(mixed $v): ?string
    {
        if ($v === null) {
            return null;
        }
        $s = (string) $v;
        return trim($s) === '' ? null : $s;
    }

    public static function date(mixed $v): ?string
    {
        $s = is_string($v) ? substr($v, 0, 10) : '';
        return $s === '' || str_starts_with($s, '0000') ? null : $s;
    }

    public static function dateTime(mixed $v): ?string
    {
        $s = is_string($v) ? trim($v) : '';
        return $s === '' || str_starts_with($s, '0000') ? null : str_replace(' ', 'T', substr($s, 0, 19));
    }
}
