<?php

/**
 * Regalia Preferences pages: a player's measurement and style profile
 * (Regalia/profile/{playerId}) and the maker's work list (Regalia/work). Who
 * may see what is decided in the domain (class.Regalia.php); writes are in
 * RegaliaAjax. Both pages need a login and are never indexed.
 */
class Controller_Regalia extends Controller
{
    /** A bare Regalia route goes to the work list, not the site home page. */
    public function index($action = null)
    {
        header('Location: ' . UIR . 'Regalia/work');
        exit;
    }

    /**
     * One player's regalia page. The template gets $Error alone when the viewer
     * may see nothing. The player themself gets Regalia_profile.tpl with their
     * $Makers; everyone else allowed in gets Regalia_sheet.tpl, with
     * $Assignments for an officer or coordinator over the player and $Jobs, the
     * viewer's own open jobs for them. Never either to the player.
     */
    public function profile($id = null)
    {
        // Anything but digits reads as 0, which the domain refuses.
        $playerId = ctype_digit((string) $id) ? (int) $id : 0;
        $this->require_login('Regalia/profile/' . $playerId);
        $uid = (int) $this->session->user_id;
        $this->template = '../revised-frontend/Regalia_profile.tpl';
        $this->data['no_index'] = true;
        $this->data['page_title'] = 'Regalia';

        try {
            $view = $this->Regalia->view($uid, $playerId);
            if ($view['Status'] !== 0) {
                $this->no_authorization('Regalia/profile/' . $playerId, $view['Error'] ?? null);
                return;
            }
            $page = [
                'Regalia' => $view,
                'Fields' => $this->Regalia->fields(),
                'Measures' => $this->Regalia->measures(),
                'Pieces' => $this->Regalia->pieces(),
                'PieceOptions' => $this->Regalia->piece_options(),
                'Silhouettes' => $this->Regalia->silhouettes(),
                'MaxTextChars' => $this->Regalia->max_text_chars(),
            ];
            if ($view['Access']['Level'] === 'owner') {
                $page['Starter'] = $this->Regalia->starter();
                $page['Makers'] = $this->Regalia->makers($uid);
                $page += $this->headerLinks($uid);
            } else {
                $this->template = '../revised-frontend/Regalia_sheet.tpl';
                $this->noStore();
                $page['Jobs'] = $this->Regalia->jobs_for($uid, $playerId);
                if ($page['Jobs']) {
                    $this->markSeen($uid, $playerId);
                }
                if ($view['Access']['CanAssign']) {
                    $page['Assignments'] = $this->Regalia->list_for_player($uid, $playerId);
                }
            }
        } catch (Throwable $e) {
            $this->unavailable('profile', $e, $uid === $playerId);
            return;
        }

        // The theme prints the title as it is.
        $this->data['page_title'] = $view['Access']['Level'] === 'owner'
            ? 'My Regalia Sizes'
            : 'Regalia: ' . htmlspecialchars($view['Player']['Persona'], ENT_QUOTES);
        $this->data = $page + $this->data;
    }

    /**
     * The player's own page header: Regalia work for someone with jobs or who was
     * picked, and a Regalia Desk link for each kingdom they coordinate. A failed
     * read leaves the links out.
     *
     * @return array{HasWork: bool, Desks: list<int>}
     */
    private function headerLinks(int $uid): array
    {
        try {
            $work = $this->Regalia->work_for($uid);

            return ['HasWork' => (bool) ($work['Jobs'] || $work['PickedBy']), 'Desks' => $this->Regalia->desks_for($uid)];
        } catch (Throwable $e) {
            error_log('Regalia: header links unavailable (' . get_class($e) . ')');
            return ['HasWork' => false, 'Desks' => []];
        }
    }

    /** Somebody else's sizes, or an award not announced yet: no cache may keep the page. */
    private function noStore(): void
    {
        if (!headers_sent()) {
            header('Cache-Control: private, no-store');
        }
    }

    /** The maker has the sheet open. Failing to note it must not cost them the sheet. */
    private function markSeen(int $uid, int $playerId): void
    {
        try {
            $this->Regalia->mark_seen($uid, $playerId);
        } catch (Throwable $e) {
            error_log('Regalia: sheet not marked seen (' . get_class($e) . ')');
        }
    }

    /**
     * The Regalia Desk of {kingdom|park}/{id}; segments after the third arrive as
     * one argument. The template gets $Error alone when the viewer may not open it.
     */
    public function desk($arg = null)
    {
        [$scope, $id] = array_pad(explode('/', (string) $arg, 2), 2, '');
        $scope = $scope === 'park' ? 'park' : 'kingdom';
        $id = ctype_digit($id) ? (int) $id : 0;
        $route = 'Regalia/desk/' . $scope . '/' . $id;
        $this->require_login($route);
        $uid = (int) $this->session->user_id;
        $this->noStore();
        $this->template = '../revised-frontend/Regalia_desk.tpl';
        $this->data['no_index'] = true;
        $this->data['page_title'] = 'Regalia Desk';
        try {
            $desk = $this->Regalia->desk_jobs($uid, $scope, $id);
            if ($desk['Status'] !== 0) {
                $this->no_authorization($route, $desk['Error'] ?? null);
                return;
            }
            $page = [
                'Scope' => $scope,
                'ScopeId' => $id,
                'Desk' => $desk,
                'Sizes' => $this->Regalia->desk_sizes($uid, $scope, $id),
                'Reminder' => $this->Regalia->reminder($uid, $scope, $id, false),
                'CanCoordinators' => $scope === 'kingdom' && $this->Regalia->can_manage_coordinators($uid, $id),
            ];
        } catch (Throwable $e) {
            $this->unavailable('desk', $e);
            return;
        }
        $this->data = $page + $this->data;
    }

    /** The viewer's own work list: their open jobs and the players who picked them. */
    public function work($action = null)
    {
        $this->require_login('Regalia/work');
        $this->noStore();
        $this->template = '../revised-frontend/Regalia_work.tpl';
        $this->data['no_index'] = true;
        $this->data['page_title'] = 'Regalia work';
        $uid = (int) $this->session->user_id;
        $this->data['ViewerId'] = $uid;
        try {
            $work = $this->Regalia->work_for($uid);
            $keeps = [];
            foreach ($work['Jobs'] as $job) {
                // Would they still see these sizes once the job is over? Their
                // office, the player's pick, or it was their own job all along.
                $keeps[$job['MundaneId']] ??= $job['IsSelf'] || $this->Regalia->access($uid, $job['MundaneId'])['Level'] === 'full';
            }
        } catch (Throwable $e) {
            $this->unavailable('work', $e);
            return;
        }
        $this->data['Work'] = $work;
        $this->data['KeepsAccess'] = $keeps;
    }

    /**
     * A read failed: the page says so plainly. The exception's message carries
     * SQL, so only its class is logged and nothing of it is shown. $own: it was
     * the player's own page, which offers to try again.
     */
    private function unavailable(string $page, Throwable $e, bool $own = false): void
    {
        error_log('Regalia: ' . $page . ' page unavailable (' . get_class($e) . ')');
        $this->data['Error'] = $own
            ? 'Your sizes could not be loaded. Nothing has been lost.'
            : 'Regalia could not be loaded just now. Please try again in a moment.';
        $this->data['Retry'] = $own;
    }
}
