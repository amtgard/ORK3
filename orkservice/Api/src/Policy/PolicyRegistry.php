<?php

declare(strict_types=1);

namespace Ork\Api\Policy;

final class PolicyRegistry
{
    /** The closed plan 3.6 list, in that order; usable without startup.php (the linter reads it). */
    public const NAMES = [
        'public', 'key', 'authenticated', 'self', 'self_or_officer', 'player.officer',
        'park', 'kingdom', 'event', 'unit', 'org', 'unit.officer', 'event.cap',
        'attendance.scope', 'court.manage', 'court.scope',
        'calendar_item.manage', 'calendar_item.view',
        'survey.manage', 'survey.create', 'survey.results',
        'qualtest.manage', 'qualtest.attempt',
        'domain', 'link_token', 'admin',
    ];

    /** Policy name => class (namespace Ork\Api\Policy\Policies). */
    private const CLASSES = [
        'public' => 'PublicPolicy',
        'key' => 'KeyPolicy',
        'authenticated' => 'AuthenticatedPolicy',
        'self' => 'SelfPolicy',
        'self_or_officer' => 'SelfOrOfficerPolicy',
        'player.officer' => 'PlayerOfficerPolicy',
        'park' => 'ParkPolicy',
        'kingdom' => 'KingdomPolicy',
        'event' => 'EventPolicy',
        'unit' => 'UnitPolicy',
        'org' => 'OrgPolicy',
        'unit.officer' => 'UnitOfficerPolicy',
        'event.cap' => 'EventCapPolicy',
        'attendance.scope' => 'AttendanceScopePolicy',
        'court.manage' => 'CourtManagePolicy',
        'court.scope' => 'CourtScopePolicy',
        'calendar_item.manage' => 'CalendarItemManagePolicy',
        'calendar_item.view' => 'CalendarItemViewPolicy',
        'survey.manage' => 'SurveyManagePolicy',
        'survey.create' => 'SurveyCreatePolicy',
        'survey.results' => 'SurveyResultsPolicy',
        'qualtest.manage' => 'QualtestManagePolicy',
        'qualtest.attempt' => 'QualtestAttemptPolicy',
        'domain' => 'DomainPolicy',
        'link_token' => 'LinkTokenPolicy',
        'admin' => 'AdminPolicy',
    ];

    /** @var array<string,Policy> */
    private array $instances = [];

    public function names(): array
    {
        return self::NAMES;
    }

    /** Unknown name -> \InvalidArgumentException. */
    public function get(string $name): Policy
    {
        if (!in_array($name, self::NAMES, true) || !isset(self::CLASSES[$name])) {
            throw new \InvalidArgumentException('Unknown policy: ' . $name);
        }
        if (!isset($this->instances[$name])) {
            $class = __NAMESPACE__ . '\\Policies\\' . self::CLASSES[$name];
            $this->instances[$name] = new $class();
        }
        return $this->instances[$name];
    }
}
