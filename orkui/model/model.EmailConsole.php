<?php

/**
 * Thin pass-through to the EmailStatus and EmailSwitch domain classes
 * (system/lib/ork3). No SQL and no business logic here.
 */
class Model_EmailConsole extends Model
{
    public function health(): array
    {
        return Ork3::$Lib->emailstatus->Health();
    }

    public function emails(): ?array
    {
        return Ork3::$Lib->emailstatus->Emails();
    }

    /** What a kingdom can turn on or off for its own players, or null when it cannot be read. */
    public function kingdom_emails(int $kingdomId): ?array
    {
        return Ork3::$Lib->emailstatus->Emails($kingdomId);
    }

    /** @return array<string, array{by: string, at: string}> who made each choice */
    public function kingdom_changes(int $kingdomId): array
    {
        return Ork3::$Lib->emailswitch->Changes($kingdomId);
    }

    public function turn_for_kingdom(int $kingdomId, string $type, bool $on, int $uid): bool
    {
        return $kingdomId > 0 && Ork3::$Lib->emailswitch->Set($kingdomId, $type, $on, $uid);
    }

    /** @param bool $unreviewed only what the kingdom has not reviewed */
    public function turn_all_for_kingdom(int $kingdomId, bool $on, int $uid, bool $unreviewed): bool
    {
        return Ork3::$Lib->emailswitch->SetAll($kingdomId, $on, $uid, $unreviewed);
    }

    /** Whether a kingdom has emails it has not reviewed. */
    public function needs_review(int $kingdomId): bool
    {
        return Ork3::$Lib->emailswitch->Unreviewed($kingdomId) !== [];
    }

    /** Every active kingdom, and what it has turned on. */
    public function kingdoms(): array
    {
        return Ork3::$Lib->emailstatus->Kingdoms();
    }

    /** Whether the switch for everything but account mail is on. */
    public function all_on(): bool
    {
        return !in_array(EmailSwitch::ALL, Ork3::$Lib->emailswitch->Off() ?? [], true);
    }

    public function failures(): array
    {
        return Ork3::$Lib->emailstatus->Failures();
    }

    public function player(int $mundaneId): ?array
    {
        return Ork3::$Lib->emailstatus->Player($mundaneId);
    }

    /** For the whole ORK. */
    public function turn(string $type, bool $on, int $uid): bool
    {
        return Ork3::$Lib->emailswitch->Set(0, $type, $on, $uid);
    }
}
