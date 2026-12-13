<?php

declare(strict_types=1);

require_once __DIR__ . '/EventsReadFixture.php';

/**
 * The W-11 world: the Events read world (EventsReadFixture, never edited) plus one player per capability on the published
 * event's occurrence $w->publishedOcc, and the draft's occurrence for the hidden-draft tests.
 *
 *   $creator    event `create` grant on the published event (may add and remove staff)
 *   $sched      staff with only can_schedule      $feast   staff with only can_feast
 *   $manager    staff with only can_manage        $attend  staff with only can_attendance
 *   $target     a signed-in player with no authority, the one the tests add as staff or as a lead
 *   $w->stranger, $w->farOfficer, $w->eventOfficer (edit grant), $w->scheduleStaff (schedule staff of the DRAFT occurrence)
 *
 * Everything is removed by ApiFactsFixture::cleanup() (occurrence rows cascade to schedule, staff and batch rows); the audit
 * rows the staff routes write are removed by cleanupAudit().
 */
final class EventScheduleWriteFixture
{
    public EventsReadFixture $w;
    public int $creator;
    public int $sched;
    public int $feast;
    public int $manager;
    public int $attend;
    public int $target;
    public int $schedStaff;
    public int $feastStaff;
    public int $managerStaff;
    public int $attendStaff;

    public function __construct(public readonly ApiFactsFixture $fx, private readonly PDO $pdo)
    {
        $this->w = new EventsReadFixture($fx, $pdo);
        $home = ['kingdom_id' => $this->w->kingdom, 'park_id' => $this->w->park];
        $tag = $this->w->tag;
        $this->creator = $fx->player(['persona' => "$tag Creator2"] + $home);
        $this->sched = $fx->player(['persona' => "$tag Sched"] + $home);
        $this->feast = $fx->player(['persona' => "$tag Feast"] + $home);
        $this->manager = $fx->player(['persona' => "$tag Manager"] + $home);
        $this->attend = $fx->player(['persona' => "$tag Attend"] + $home);
        $this->target = $fx->player(['persona' => "$tag Target"] + $home);
        $fx->insert('authorization', ['mundane_id' => $this->creator, 'event_id' => $this->w->published, 'park_id' => 0, 'kingdom_id' => 0, 'unit_id' => 0, 'role' => 'create']);
        $this->schedStaff = $this->w->staff($this->w->publishedOcc, $this->sched, 'Herald', ['can_schedule' => 1]);
        $this->feastStaff = $this->w->staff($this->w->publishedOcc, $this->feast, 'Feastmaster', ['can_feast' => 1]);
        $this->managerStaff = $this->w->staff($this->w->publishedOcc, $this->manager, 'Seneschal', ['can_manage' => 1]);
        $this->attendStaff = $this->w->staff($this->w->publishedOcc, $this->attend, 'Gate', ['can_attendance' => 1]);
    }

    /** A schedule item on the published occurrence (any category), for the write tests to change. */
    public function item(string $title, string $category = 'Other', ?int $occurrence = null): int
    {
        return $this->w->scheduleItem($occurrence ?? $this->w->publishedOcc, $title, $category);
    }

    /** Removes the danger-audit rows the staff writes left for the published and draft events. */
    public function cleanupAudit(): void
    {
        $ids = implode(',', [(int) $this->w->published, (int) $this->w->draft]);
        $this->pdo->exec('DELETE FROM ' . DB_PREFIX . "danger_audit WHERE entity = 'Event' AND entity_id IN ($ids) AND method_call LIKE 'EventStaff::%'");
    }
}
