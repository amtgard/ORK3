<?php

/**
 * Thin pass-through to the Beltline domain class
 * (system/lib/ork3/class.Beltline.php): self-service peer/associate
 * (sponsor/protégé) requests and the confirmation handshake.
 *
 * No SQL and no business logic here; every method forwards unchanged. The
 * domain takes the acting user's id, which the controller reads from the
 * session.
 */
class Model_Beltline extends Model
{
    public function for_player(int $mundaneId): array
    {
        return Beltline::forPlayer($mundaneId);
    }

    public function pending_for(int $uid): array
    {
        return Beltline::pendingFor($uid);
    }

    public function options(int $uid, string $otherIs, int $otherId): array
    {
        return Beltline::options($uid, $otherIs, $otherId);
    }

    public function request(int $uid, string $otherIs, int $otherId, int $kingdomAwardId, string $date, string $note, string $customName = '', string $aliasPeerage = ''): array
    {
        return Beltline::request($uid, $otherIs, $otherId, $kingdomAwardId, $date, $note, $customName, $aliasPeerage);
    }

    public function confirm(int $uid, int $requestId): array
    {
        return Beltline::confirm($uid, $requestId);
    }

    public function decline(int $uid, int $requestId): array
    {
        return Beltline::decline($uid, $requestId);
    }

    public function withdraw(int $uid, int $requestId): array
    {
        return Beltline::withdraw($uid, $requestId);
    }

    public function end(int $uid, int $awardsId): array
    {
        return Beltline::end($uid, $awardsId);
    }

    public function holds_peerage(int $mundaneId, string $peerage): bool
    {
        return Beltline::holdsPeerage($mundaneId, $peerage);
    }

    public function sponsor_ranks(int $mundaneId): array
    {
        return Beltline::sponsorRanks($mundaneId);
    }

    /** The Add modal's input limits, so the form mirrors the domain's own checks. */
    public function rules(): array
    {
        return [
            'MinDate'       => Beltline::MIN_DATE,
            'NoteMax'       => Beltline::MAX_NOTE_CHARS,
            'CustomNameMin' => Beltline::CUSTOM_NAME_MIN,
            'CustomNameMax' => Beltline::CUSTOM_NAME_MAX,
        ];
    }

    public function guidance(): string
    {
        return Beltline::KINGDOM_GUIDANCE;
    }

    public function labels(): array
    {
        return Award::ProtegePeerageLabels();
    }

    public function peerages(): array
    {
        return Award::ProtegePeerages();
    }
}
