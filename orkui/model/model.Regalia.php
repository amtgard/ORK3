<?php

/**
 * Thin pass-through to the Regalia domain classes
 * (system/lib/ork3/class.Regalia.php, class.RegaliaCourt.php for sending a
 * court's piece to its maker, and class.RegaliaDesk.php for the desk): Regalia Preferences, the measurement
 * and style profile makers draw on. The only way controllers reach it.
 *
 * No SQL and no business logic here; every method forwards unchanged. The
 * domain takes the acting user's id, which the controller reads from the
 * session, and checks permission itself.
 *
 * Deliberately not forwarded: load(), which is unfiltered (view() is the only
 * read path), and the merge, Legend and court hooks, which check no
 * permission and are called from inside the domain.
 *
 * access() and everything that ends stale jobs first (view, assign,
 * renew, remove, list_for_player, work_for, jobs_for) may write, so never call these inside a read snapshot.
 */
class Model_Regalia extends Model
{
    /**
     * The base constructor also leaves an APIModel of the domain in
     * $this->Regalia, which forwards any name just as __call would. Drop it, so
     * the declared methods below stay the only way in.
     */
    public function __construct()
    {
        parent::__construct();
        unset($this->Regalia);
    }

    /**
     * The base Model forwards any undeclared name straight to the domain, which
     * would expose load() (unfiltered) and the merge, Legend and court hooks.
     * Only the methods declared here may be called.
     *
     * @param array<int, mixed> $args
     * @throws BadMethodCallException always
     */
    public function __call($method, $args)
    {
        throw new BadMethodCallException('Model_Regalia has no method ' . $method . '.');
    }

    /** @return array<string, array<string, mixed>> every piece, in catalog order */
    public function pieces(): array
    {
        return RegaliaCatalog::PIECES;
    }

    /** @return array<string, array<string, mixed>> every measurement; its position is its number */
    public function measures(): array
    {
        return RegaliaCatalog::MEASURES;
    }

    /** @return list<string> the measurements the guide asks for, in order */
    public function starter(): array
    {
        return RegaliaCatalog::STARTER;
    }

    /** @return array<string, array<string, string>> group label => [piece => label], for drop-downs */
    public function piece_options(): array
    {
        return RegaliaCatalog::pieceOptions();
    }

    public function piece_name(string $piece, string $label = ''): string
    {
        return RegaliaCatalog::pieceName($piece, $label);
    }

    /** @return array<string, string> silhouette key => label */
    public function silhouettes(): array
    {
        return RegaliaCatalog::SILHOUETTES;
    }

    /** @return array<string, array<string, mixed>> the field catalog, in display order */
    public function fields(): array
    {
        return RegaliaCatalog::fields();
    }

    public function max_text_chars(): int
    {
        return Regalia::MAX_TEXT_CHARS;
    }

    /** @param array<string, mixed> $input Silhouette, Unit, NoReminders, Fields and Confirm, each optional */
    public function save(int $uid, int $playerId, array $input): array
    {
        return Regalia::save($uid, $playerId, $input);
    }

    public function recheck(int $uid): array
    {
        return Regalia::recheck($uid);
    }

    public function clear_all(int $uid): array
    {
        return Regalia::clearAll($uid);
    }

    public function sheet_link(int $viewer, int $playerId): bool
    {
        return Regalia::sheetLink($viewer, $playerId);
    }

    public function makes_for_upcoming(int $maker, int $recipient): bool
    {
        return RegaliaCourt::makesForUpcoming($maker, $recipient);
    }

    public function starter_card(int $uid): ?array
    {
        return Regalia::starterCard($uid);
    }

    public function access(int $viewer, int $playerId): array
    {
        return Regalia::access($viewer, $playerId);
    }

    public function view(int $viewer, int $playerId): array
    {
        return Regalia::view($viewer, $playerId);
    }

    public function is_officer_for(int $uid, int $playerId): bool
    {
        return Regalia::isOfficerFor($uid, $playerId);
    }

    public function is_coordinator_for(int $uid, int $playerId): bool
    {
        return Regalia::isCoordinatorFor($uid, $playerId);
    }

    public function add_maker(int $uid, int $makerId): array
    {
        return Regalia::addMaker($uid, $makerId);
    }

    public function remove_maker(int $uid, int $makerId): array
    {
        return Regalia::removeMaker($uid, $makerId);
    }

    /** @return list<array{MundaneId: int, Persona: string}> */
    public function makers(int $uid): array
    {
        return Regalia::makers($uid);
    }

    public function add_coordinator(int $uid, int $kingdomId, int $mundaneId): array
    {
        return Regalia::addCoordinator($uid, $kingdomId, $mundaneId);
    }

    public function remove_coordinator(int $uid, int $kingdomId, int $mundaneId): array
    {
        return Regalia::removeCoordinator($uid, $kingdomId, $mundaneId);
    }

    /**
     * A kingdom's coordinators, or null when $uid may not manage them.
     *
     * @return list<array{MundaneId: int, Persona: string, Active: bool, Inactive: string}>|null
     */
    public function coordinators(int $uid, int $kingdomId): ?array
    {
        return Regalia::coordinators($uid, $kingdomId);
    }

    public function assign(int $uid, int $playerId, int $makerId, string $piece, string $label = '', string $note = ''): array
    {
        return Regalia::assign($uid, $playerId, $makerId, $piece, $label, $note);
    }

    public function renew(int $uid, int $assignmentId): array
    {
        return Regalia::renew($uid, $assignmentId);
    }

    public function remove(int $uid, int $assignmentId): array
    {
        return Regalia::remove($uid, $assignmentId);
    }

    public function mark_done(int $uid, int $assignmentId): array
    {
        return Regalia::markDone($uid, $assignmentId);
    }

    /** @return list<array<string, mixed>> */
    public function list_for_player(int $uid, int $playerId): array
    {
        return Regalia::listForPlayer($uid, $playerId);
    }

    public function started(int $uid, int $assignmentId): array
    {
        return Regalia::started($uid, $assignmentId);
    }

    public function decline(int $uid, int $assignmentId): array
    {
        return Regalia::decline($uid, $assignmentId);
    }

    public function ask_officer(int $uid, int $assignmentId): array
    {
        return Regalia::askOfficer($uid, $assignmentId);
    }

    /** @return array{Jobs: list<array<string, mixed>>, PickedBy: list<array<string, mixed>>} */
    public function work_for(int $uid): array
    {
        return Regalia::workFor($uid);
    }

    /** @return list<array<string, mixed>> the viewer's own open jobs for this player */
    public function jobs_for(int $viewer, int $playerId): array
    {
        return Regalia::jobsFor($viewer, $playerId);
    }

    public function mark_seen(int $uid, int $playerId): void
    {
        Regalia::markSeen($uid, $playerId);
    }

    /** Send a court item to its maker. */
    public function send(int $uid, int $itemId, int $makerId, string $piece): array
    {
        return RegaliaCourt::send($uid, $itemId, $makerId, $piece);
    }

    public function stop_sharing(int $uid, int $itemId): array
    {
        return RegaliaCourt::stopSharing($uid, $itemId);
    }

    public function desk_can_open(int $uid, string $scope, int $id): bool
    {
        return RegaliaDesk::canOpenDesk($uid, $scope, $id);
    }

    /** @return list<int> kingdoms whose desk $uid may open as coordinator */
    public function desks_for(int $uid): array
    {
        return RegaliaDesk::desksFor($uid);
    }

    public function desk_jobs(int $uid, string $scope, int $id): array
    {
        return RegaliaDesk::jobs($uid, $scope, $id);
    }

    public function desk_sizes(int $uid, string $scope, int $id): array
    {
        return RegaliaDesk::sizes($uid, $scope, $id);
    }

    public function reminder(int $uid, string $scope, int $id, bool $send): array
    {
        return RegaliaDesk::reminder($uid, $scope, $id, $send);
    }

    public function can_manage_coordinators(int $uid, int $kingdomId): bool
    {
        return Regalia::canManageCoordinators($uid, $kingdomId);
    }
}
