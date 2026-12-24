<?php

/**
 * Thin pass-through to the EmailMailing domain class
 * (system/lib/ork3/class.EmailMailing.php). No SQL and no business logic here.
 */
class Model_EmailMailing extends Model
{
    /** What the picker offers, and what stands in the way of sending. */
    public function options(): array
    {
        return [
            'places'  => Ork3::$Lib->emailmailing->Places(),
            'roles'   => EmailMailing::ROLES,
            'months'  => EmailMailing::MONTHS,
            'missing' => EmailMailing::Missing(),
        ];
    }

    /** @return array{error: string, count: array<string, int>|null} */
    public function count(string $type, array $audience, bool $again): array
    {
        $audience = EmailMailing::Clean($audience);
        $error = EmailMailing::Problem($audience);
        $count = $error === '' ? Ork3::$Lib->emailmailing->Count($type, $audience, $again) : null;

        return ['error' => $error !== '' || $count !== null ? $error : 'The players could not be counted.', 'count' => $count];
    }

    public function start(string $type, int $revision, array $audience, bool $again, int $uid): string
    {
        return Ork3::$Lib->emailmailing->Start($type, $revision, $audience, $again, $uid);
    }

    public function stop(int $mailingId, int $uid): bool
    {
        return Ork3::$Lib->emailmailing->Stop($mailingId, $uid);
    }

    public function history(string $type): ?array
    {
        return Ork3::$Lib->emailmailing->History($type);
    }

    /** The latest mailings of every design. */
    public function recent(): array
    {
        return Ork3::$Lib->emailmailing->Recent();
    }

    public function latest(): array
    {
        return Ork3::$Lib->emailmailing->Latest();
    }
}
