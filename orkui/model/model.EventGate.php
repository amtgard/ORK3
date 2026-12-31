<?php

class Model_EventGate extends Model
{
    /** @return array<string, mixed> the gate page's data, or ['error' => true] when it may not be opened */
    public function gate(string $token, int $eventId, int $detailId): array
    {
        $r = $this->_gate()->GetGate($this->_request($token, $eventId, $detailId));

        return (int) ($r['Status']['Status'] ?? $r['Status'] ?? 1) === ServiceErrorIds::Success ? $r : ['error' => true];
    }

    /** One of the gate's own calls, by method name; the answer is for EventPlanning's json_error(). */
    public function call(string $method, string $token, int $eventId, int $detailId, array $request = []): array
    {
        return $this->_gate()->$method($this->_request($token, $eventId, $detailId) + $request);
    }

    /** @return list<array<string, mixed>> for the player themselves, never for another viewer */
    public function my_tickets(int $mundaneId, int $detailId = 0): array
    {
        return $this->_gate()->GetTickets($mundaneId, $detailId);
    }

    /** @return array<int, array<string, mixed>> those who hold a ticket, by player */
    public function tickets_by_player(string $token, int $eventId, int $detailId): array
    {
        $r = $this->_gate()->GetState($this->_request($token, $eventId, $detailId));
        $holders = array_filter($r['People'] ?? [], fn ($p) => (bool) $p['Tickets']);

        return array_column($holders, null, 'MundaneId');
    }

    public function newcomer_welcome(string $linkToken, int $mundaneId): ?array
    {
        return $this->_gate()->GetNewcomerWelcome($linkToken, $mundaneId);
    }

    private function _request(string $token, int $eventId, int $detailId): array
    {
        return ['Token' => $token, 'EventId' => $eventId, 'EventCalendarDetailId' => $detailId];
    }

    private function _gate(): EventGate
    {
        return new EventGate();
    }
}
