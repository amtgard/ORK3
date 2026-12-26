<?php

/**
 * Thin pass-through to the EmailPreference domain class
 * (system/lib/ork3/class.EmailPreference.php). No SQL and no business logic here.
 */
class Model_EmailPreference extends Model
{
    /** The kinds of email a player can get, for display. */
    public function listed(int $mundaneId, bool $essential): array
    {
        return Ork3::$Lib->emailpreference->ListedFor($mundaneId, $essential);
    }

    /** @return list<string> the names of what their kingdom has turned off */
    public function kingdom_off(int $mundaneId): array
    {
        return Ork3::$Lib->emailpreference->KingdomOff($mundaneId);
    }

    public function get(int $mundaneId): ?array
    {
        return Ork3::$Lib->emailpreference->Get($mundaneId);
    }

    /**
     * @param list<string> $on
     * @param list<string> $shown
     */
    public function save(int $mundaneId, bool $all, array $on, array $shown): bool
    {
        return Ork3::$Lib->emailpreference->Save($mundaneId, $all, $on, $shown);
    }

    public function describe(string $token, string $type): ?array
    {
        return Ork3::$Lib->emailpreference->Describe($token, $type);
    }

    public function unsubscribe(string $token, string $type): bool
    {
        return Ork3::$Lib->emailpreference->Unsubscribe($token, $type);
    }

    public function unsubscribe_all(string $token): bool
    {
        return Ork3::$Lib->emailpreference->Unsubscribe($token, EmailPreference::ALL);
    }
}
