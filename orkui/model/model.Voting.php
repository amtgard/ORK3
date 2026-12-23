<?php

/**
 * Voting pages and AJAX talk to the voting library through this model.
 *
 * Every library method is available by name (the base Model forwards to it); the
 * methods below are the ones that reshape an argument or a result.
 */
class Model_Voting extends Model
{
    /** "Kingdom_10" / "Park_5" (the single URL argument) as ['type','label','id'], or null. */
    public static function parse_scope($scope)
    {
        if (!preg_match('/^(Kingdom|Park)_([1-9]\d*)$/i', (string) $scope, $m)) {
            return null;
        }
        $label = ucfirst(strtolower($m[1]));
        return ['type' => strtolower($label), 'label' => $label, 'id' => (int) $m[2]];
    }

    /** The event with its races and choices, or null. */
    public function get_event($voting_event_id)
    {
        $r = $this->Voting->GetEvent(['VotingEventId' => (int) $voting_event_id]);
        return ($r['Status'] ?? 1) == 0 ? $r['Event'] : null;
    }

    /** ['event' => …, 'tally' => …] once published, else null. */
    public function published_results($voting_event_id)
    {
        $r = $this->Voting->GetTallyPublic(['VotingEventId' => (int) $voting_event_id]);
        return ($r['Status'] ?? 1) == 0 ? ['event' => $r['Event'], 'tally' => $r['Tally']] : null;
    }

    public function list_for_scope($scope_type, $scope_id, $viewer_id)
    {
        $r = $this->Voting->ListEventsForScope(['ScopeType' => $scope_type, 'ScopeId' => (int) $scope_id, 'ViewerId' => (int) $viewer_id]);
        return $r['Events'] ?? [];
    }

    public function active_for_voter($mundane_id)
    {
        $r = $this->Voting->ActiveEventsForVoter(['MundaneId' => (int) $mundane_id]);
        return $r['Events'] ?? [];
    }
}
