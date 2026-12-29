<?php

/**
 * Controller_Survey — survey module page routes (spec §5, §7).
 *
 * Route=Survey/index[/Kingdom|Park/{id}]  survey list for a scope
 * Route=Survey/build/{id}                 builder
 * Route=Survey/take/{id}[/preview]        runner
 * Route=Survey/preview/{token}            runner in preview, for anyone logged in with the link
 * Route=Survey/s/{slug}                   runner, resolved by share slug
 * Route=Survey/results/{id}               reporting
 * Route=Survey/export/{id}?filters=<json> CSV download
 *
 * Every structural mutation lives in Controller_SurveyAjax; this controller
 * only renders pages and gates them with Model_Survey::can_manage().
 */
class Controller_Survey extends Controller
{
    public function __construct($call = null, $id = null)
    {
        parent::__construct($call, $id);
        $this->load_model('Survey');
        // Every survey page posts to SurveyAjax, whose mutations require this
        // token in X-CSRF-Token (the templates hand it to SvConfig.csrf).
        $this->data['SurveyCsrf'] = $this->Survey->csrf_token();
    }

    /**
     * The theme echoes page_title into <title> unescaped, and survey titles are
     * user input, so escape here.
     */
    private function setPageTitle(string $title): void
    {
        $this->data['page_title'] = htmlspecialchars($title, ENT_QUOTES, 'UTF-8');
    }

    /**
     * Top-bar breadcrumb: the org, its surveys list, then the page's own crumbs
     * ([url => label]). It follows the survey's org, not the session's kingdom
     * and park that the base Controller seeds. An Amtgard-wide survey has no
     * org page, so its list is "Amtgard Surveys".
     */
    private function surveyBreadcrumb(string $scopeType, int $scopeId, array $crumbs = []): void
    {
        unset($this->data['menu']['kingdom'], $this->data['menu']['park']);
        $isOrg = in_array($scopeType, ['kingdom', 'park'], true);
        $orgs  = $isOrg ? [$scopeType => $scopeId] : [];
        if ($scopeType === 'park') {
            $orgs = ['kingdom' => $this->Survey->park_kingdom_id($scopeId)] + $orgs;
        }
        $trail = [];
        foreach ($orgs as $type => $id) {
            $name = $this->Survey->scope_name($type, $id);
            if ($name !== '') {
                $trail[UIR . ucfirst($type) . '/profile/' . $id] = $name;
            }
        }
        // Phones hide the breadcrumb, so the results header links here too.
        $list = UIR . 'Survey/index' . ($isOrg ? '/' . ucfirst($scopeType) . '/' . $scopeId : '');
        $this->data['SurveysUrl'] = $list;
        $trail[$list] = $isOrg ? 'Surveys' : 'Amtgard Surveys';
        $n = 0;
        foreach ($trail + $crumbs as $url => $label) {
            // The theme echoes these as they are, and survey titles are user input.
            $this->data['menu']['survey' . $n++] = [
                'url'     => htmlspecialchars($url, ENT_QUOTES, 'UTF-8'),
                'display' => htmlspecialchars(mb_strimwidth($label, 0, 70, '…', 'UTF-8'), ENT_QUOTES, 'UTF-8'),
            ];
        }
    }

    /** A survey's name followed by the page's, e.g. "Voice of the Kingdom Results". */
    private static function crumbTitle(array $row, string $page): string
    {
        $title = trim((string) ($row['title'] ?? ''));
        return $title === '' ? 'Survey ' . $page : mb_strimwidth($title, 0, 50, '…', 'UTF-8') . ' ' . $page;
    }

    private function uid(): int
    {
        return isset($this->session->user_id) ? (int) $this->session->user_id : 0;
    }

    /**
     * Runner pages only: restrict where images may load from, so survey copy
     * cannot carry a remote tracking pixel. img-src only — scripts, styles and
     * fonts (cdnjs, Google Fonts, analytics) are left alone. data: is kept for
     * the inline SVG/PNG backgrounds in orkui.css and theme.jui.css; the Google
     * hosts are the site-wide analytics beacons in default.theme.
     */
    private function sendRunnerImageCsp(): void
    {
        if (!headers_sent()) {
            header("Content-Security-Policy: img-src 'self' data: https://*.google-analytics.com https://*.googletagmanager.com");
        }
    }

    /**
     * Runner pages only: the SurveyAjax/definition payload, embedded in the page
     * so the runner draws without a second round trip on a weak park signal.
     * definition_for_respondent() records the survey_start row itself, exactly
     * as the definition action does. Null on any failure: the runner then falls
     * back to POSTing definition, which renders the proper error notice.
     */
    private function embeddedDefinition(int $surveyId, int $uid, bool $preview, string $previewToken = ''): ?array
    {
        $r = $this->Survey->definition_for_respondent($surveyId, $uid, $preview, $previewToken);
        if ((int) ($r['Status'] ?? 1) !== 0) {
            return null;
        }
        $edit = is_array($r['Edit'] ?? null) ? $r['Edit'] : null;
        return [
            'status'   => 0,
            'survey'   => $r['Survey'],
            'pages'    => $r['Pages'],
            'draft'    => $r['Draft'],
            // The viewer's own answered response (allow_edit), found by its
            // server key alone; null when there is nothing to change.
            'edit'     => $edit,
            'eligible' => (bool) $r['Eligible'],
            'reason'   => $r['Reason'],
        ];
    }

    /**
     * Runner <title>: the survey title only where the respondent payload shows
     * it (every respondent payload does, eligible or not), or to a manager.
     */
    private function setRunnerTitle(?array $definition, ?array $managedRow): void
    {
        $title = (string) ($definition['survey']['title'] ?? ($managedRow['title'] ?? ''));
        if ($title !== '') {
            $this->setPageTitle($title);
        }
    }

    // -----------------------------------------------------------------------
    // index — manageable surveys list, optionally scoped to one org
    // Route: Survey/index, Survey/index/Kingdom/17, Survey/index/Park/1049
    // -----------------------------------------------------------------------
    public function index($scope = null)
    {
        $this->setPageTitle('Surveys');
        $uid = $this->uid();

        $parts     = explode('/', trim((string) $scope, '/'));
        $scopeType = null;
        $scopeId   = null;
        if (isset($parts[0]) && in_array($parts[0], ['Kingdom', 'Park'], true)) {
            $scopeType = strtolower($parts[0]);
            $scopeId   = (int) preg_replace('/[^0-9]/', '', $parts[1] ?? '');
        }

        $scopes = $this->Survey->manageable_scopes($uid);
        if (empty($scopes)) {
            $this->no_authorization('', 'You do not have permission to manage any surveys.');
            return;
        }

        // An org page needs CREATE on that org (sharing spec §1); the picker's
        // scope list stays the create-modal's source.
        if ($scopeType !== null && !$this->Survey->is_ork_admin($uid) && !$this->Survey->can_create($uid, $scopeType, (int) $scopeId)) {
            $this->no_authorization('', 'You do not have permission to see surveys for this ' . $scopeType . '.');
            return;
        }

        // The picker list (manageable_scopes) only carries active kingdoms/parks,
        // so deriving the label from it left a blank scope chip for a retired org
        // or a hand-typed/bookmarked scope. scope_name() answers from
        // ork_kingdom/ork_park regardless of active.
        $scopeName = 'All of Amtgard';
        if ($scopeType !== null) {
            $scopeName = $this->Survey->scope_name($scopeType, $scopeId);
            if ($scopeName === '') {
                $scopeName = ucfirst($scopeType) . ' not found';
            }
        }

        $this->surveyBreadcrumb((string) $scopeType, (int) $scopeId);
        $buckets = $this->Survey->list_for_scope($uid, $scopeType, $scopeId);
        $this->data['Buckets']    = $buckets;
        $this->data['Surveys']    = array_merge($buckets['Rows']['ork'], $buckets['Rows']['kingdom'], $buckets['Rows']['park']);
        $this->data['Scopes']     = $scopes;
        $this->data['ScopeType']  = $scopeType;
        $this->data['ScopeId']    = $scopeId;
        $this->data['ScopeName']  = $scopeName;
        $this->data['IsOrkAdmin'] = $this->Survey->is_ork_admin($uid);
    }

    // -----------------------------------------------------------------------
    // build — survey builder
    // Route: Survey/build/{id}
    // -----------------------------------------------------------------------
    public function build($id = null)
    {
        $uid      = $this->uid();
        $surveyId = (int) preg_replace('/[^0-9]/', '', (string) $id);
        $this->setPageTitle('Survey Builder');

        $row = $this->Survey->get_row($surveyId);
        if ($row === null) {
            $this->data['Error'] = 'Survey not found.';
            return;
        }
        if (!$this->Survey->can_manage($uid, $row)) {
            $this->no_authorization('', 'You do not have permission to manage this survey.');
            return;
        }
        if ((string) ($row['title'] ?? '') !== '') {
            $this->setPageTitle('Survey Builder: ' . $row['title']);
        }
        $this->surveyBreadcrumb((string) $row['scope_type'], (int) $row['scope_id'], [
            UIR . 'Survey/build/' . $surveyId => self::crumbTitle($row, 'Builder'),
        ]);

        $result = $this->Survey->get($surveyId);
        if ((int) ($result['Status'] ?? 1) !== 0) {
            $this->data['Error'] = $result['Error'] ?? 'Survey not found.';
            return;
        }

        $this->data['Survey']   = $result;
        $this->data['SurveyId'] = $surveyId;
    }

    // -----------------------------------------------------------------------
    // take — survey runner
    // Route: Survey/take/{id}, Survey/take/{id}/preview
    // -----------------------------------------------------------------------
    public function take($p = null)
    {
        $this->sendRunnerImageCsp();
        $this->setPageTitle('Survey');
        $uid = $this->uid();

        $parts    = explode('/', trim((string) $p, '/'));
        $surveyId = (int) preg_replace('/[^0-9]/', '', $parts[0] ?? '');
        $preview  = isset($parts[1]) && $parts[1] === 'preview';

        $row = $this->Survey->get_row($surveyId);
        // Logged out: the link's own face (card for crawlers, lines for the
        // person) instead of a bare bounce to Login; see require_login().
        if (!$this->require_login('Survey/take/' . ltrim((string) $p, '/'), function () use ($row, $surveyId) {
            return $this->Survey->link_preview($row, UIR . 'Survey/take/' . $surveyId);
        })) {
            return;
        }
        if ($row === null) {
            $this->data['Error'] = 'Survey not found.';
            return;
        }
        $this->data['og'] = $this->Survey->link_preview($row, UIR . 'Survey/take/' . $surveyId)['og'];
        $canManage = $this->Survey->can_manage($uid, $row);
        if ($preview && !$canManage) {
            $this->no_authorization('', 'You do not have permission to preview this survey.');
            return;
        }

        $this->data['SurveyId']   = $surveyId;
        $this->data['IsPreview']  = $preview;
        $this->data['CanManage']  = $canManage;
        // Keys the runner's sessionStorage mirror to this player (shared devices).
        $this->data['ViewerId']   = $uid;
        $this->data['Definition'] = $this->embeddedDefinition($surveyId, $uid, $preview);
        $this->setRunnerTitle($this->data['Definition'], $canManage ? $row : null);
    }

    // -----------------------------------------------------------------------
    // preview — the survey as a respondent sees it, for anyone logged in who
    // was sent its preview link. Works on a draft; saves nothing.
    // Route: Survey/preview/{token}
    // -----------------------------------------------------------------------
    public function preview($token = null)
    {
        $this->sendRunnerImageCsp();
        if (!headers_sent()) {
            // The address is the key: keep it out of the Referer other sites get.
            header('Referrer-Policy: same-origin');
        }
        $this->setPageTitle('Survey preview');
        $this->data['no_index'] = true;
        $uid   = $this->uid();
        $token = preg_replace('/[^a-f0-9]/', '', (string) $token);

        // Logged out: say what the link is, but nothing about the survey (it
        // may be a draft), nor whether the link still works.
        if (!$this->require_login('Survey/preview/' . $token, [
            'og' => [
                'title'       => 'Survey preview',
                'url'         => UIR . 'Survey/preview/' . $token,
                'description' => 'Log in to the ORK to look through this survey. Nothing you enter is saved.',
            ],
            'kicker'  => 'Amtgard survey',
            'heading' => 'Survey preview',
            'lines'   => ['Someone would like your feedback on a survey.', 'Log in to the ORK to look through it. Nothing you enter is saved.'],
            'button'  => 'Log in to see the preview',
        ])) {
            return;
        }

        $this->template = 'Survey_take.tpl';
        $row = $this->Survey->get_by_preview_token($token);
        if ($row === null) {
            $this->data['Error'] = 'This preview link no longer works. Ask whoever sent it to you for a new one.';
            return;
        }

        $surveyId = (int) $row['survey_id'];
        $this->data['SurveyId']     = $surveyId;
        $this->data['IsPreview']    = true;
        $this->data['PreviewToken'] = $token;
        $this->data['CanManage']    = $this->Survey->can_manage($uid, $row);
        $this->data['ViewerId']     = $uid;
        $this->data['Definition']   = $this->embeddedDefinition($surveyId, $uid, true, $token);
        $this->setRunnerTitle($this->data['Definition'], $row);
    }

    // -----------------------------------------------------------------------
    // s — runner resolved by share slug
    // Route: Survey/s/{slug}
    // -----------------------------------------------------------------------
    public function s($slug = null)
    {
        $this->sendRunnerImageCsp();
        $this->setPageTitle('Survey');
        $uid  = $this->uid();
        $slug = ltrim((string) $slug, '/');
        $url  = UIR . 'Survey/s/' . $slug;

        $row = $this->Survey->get_by_slug($slug);
        // Logged out: the link's own face (card for crawlers, lines for the
        // person) instead of a bare bounce to Login; see require_login().
        if (!$this->require_login('Survey/s/' . $slug, function () use ($row, $url) {
            return $this->Survey->link_preview($row, $url);
        })) {
            return;
        }

        // Set after the login gate (which picks its own template) and before
        // the lookup result is used: the default template for this action
        // (Survey_s.tpl) does not exist, so the not-found notice needs it too.
        $this->template = 'Survey_take.tpl';
        if ($row === null) {
            $this->data['Error'] = 'Survey not found.';
            return;
        }
        $this->data['og'] = $this->Survey->link_preview($row, $url)['og'];

        $this->data['SurveyId']  = (int) $row['survey_id'];
        $this->data['IsPreview'] = false;
        $this->data['CanManage'] = $this->Survey->can_manage($uid, $row);
        $this->data['ViewerId']  = $uid;
        $this->data['Definition'] = $this->embeddedDefinition((int) $row['survey_id'], $uid, false);
        $this->setRunnerTitle($this->data['Definition'], $this->data['CanManage'] ? $row : null);
    }

    /** @param ?array{type:string,id:int} $context the org a shared viewer looks through */
    private function resultsBreadcrumb(array $row, ?array $context, array $more = []): void
    {
        $url = UIR . 'Survey/results/' . (int) $row['survey_id']
            . ($context !== null ? '/' . ucfirst($context['type']) . '/' . $context['id'] : '');
        $this->surveyBreadcrumb(
            (string) ($context['type'] ?? $row['scope_type']),
            (int) ($context['id'] ?? $row['scope_id']),
            [$url => self::crumbTitle($row, 'Results')] + $more
        );
    }

    // -----------------------------------------------------------------------
    // results — reporting
    // Route: Survey/results/{id}
    // -----------------------------------------------------------------------
    public function results($id = null)
    {
        $this->setPageTitle('Survey Results');
        $uid = $this->uid();

        // Survey/results/{id}[/Kingdom|Park/{orgId}] — segments past the third
        // collapse into this one string, so split before reading the id.
        $parts    = explode('/', trim((string) $id, '/'));
        $surveyId = (int) preg_replace('/[^0-9]/', '', $parts[0] ?? '');
        $context  = null;
        if (isset($parts[1]) && in_array($parts[1], ['Kingdom', 'Park'], true)) {
            $context = ['type' => strtolower($parts[1]), 'id' => (int) preg_replace('/[^0-9]/', '', $parts[2] ?? '')];
        }

        $row = $this->Survey->get_row($surveyId);
        if ($row === null) {
            $this->data['Error'] = 'Survey not found.';
            return;
        }
        $access = $this->Survey->results_access($uid, $row, $context);
        if ($access === null) {
            // Held by after-close timing: say when, rather than "no permission".
            $pending = $this->Survey->results_pending($uid, $row, $context);
            if ($pending !== null) {
                $this->resultsBreadcrumb($row, $context);
                if ((string) ($row['title'] ?? '') !== '') {
                    $this->setPageTitle('Survey Results: ' . $row['title']);
                    $this->data['page_title_verbatim'] = true;
                }
                $this->data['SurveyId']           = $surveyId;
                $this->data['Survey']             = ['Survey' => $this->Survey->with_creator($row)];
                $this->data['ResultsPendingText'] = $this->Survey->sharing_pending_text($pending['opens_at']);
                return;
            }
            $this->no_authorization('', 'You do not have permission to view results for this survey.');
            return;
        }

        // A shared viewer goes back to their own org's list, not the owner's.
        $this->resultsBreadcrumb($row, $access['level'] === 'shared' ? $context : null);
        $result = $this->Survey->get($surveyId);
        if ((string) ($row['title'] ?? '') !== '') {
            $this->setPageTitle('Survey Results: ' . $row['title']);
            // The survey's own name, as its author typed it: default.theme's
            // ucwords() would turn "Champion and GMR Survey" into "... And ...".
            $this->data['page_title_verbatim'] = true;
        }

        // The kingdom filter offers only kingdoms that actually appear in this
        // survey's responses, with counts (#33) — not every kingdom the viewer
        // manages. scope_type/scope_id are kept as aliases of kingdom_id so the
        // existing template keeps rendering until it reads kingdom_id/count.
        // Under a kingdom or park lens, the filter is already fixed by the lens.
        $kingdoms = [];
        if (empty($access['lens']['kingdom_ids']) && empty($access['lens']['park_id'])) {
            // A shared viewer is offered only the one-kingdom picks the server
            // allows (complementary suppression), with the counts those views
            // serve (an ongoing share's snapshot, not the live count).
            $choices = ($access['level'] ?? 'manage') === 'shared'
                ? $this->Survey->shared_kingdom_choices($surveyId, (array) ($access['lens'] ?? []))
                : null;
            foreach ($this->Survey->kingdoms_present($surveyId) as $k) {
                if ($choices !== null) {
                    if (!isset($choices[(int) $k['kingdom_id']])) {
                        continue;
                    }
                    $k['count'] = (int) $choices[(int) $k['kingdom_id']];
                }
                $k['scope_type'] = 'kingdom';
                $k['scope_id']   = (int) $k['kingdom_id'];
                $kingdoms[]      = $k;
            }
        }

        $this->data['SurveyId']       = $surveyId;
        $this->data['Survey']         = $result;
        $this->data['Kingdoms']       = $kingdoms;
        $this->data['Questions']      = $result['Questions'] ?? [];
        $this->data['ResultsAccess']  = $access;
        $this->data['ResultsContext'] = $context !== null ? ucfirst($context['type']) . '/' . $context['id'] : '';
        // The survey's own scope names the chip; empty for ORK scope, so the
        // template's 'ORK-wide' branch applies.
        $scopeName                    = (string) $row['scope_type'] === 'ork' ? '' : $this->Survey->scope_name((string) $row['scope_type'], (int) $row['scope_id']);
        $this->data['ScopeName']      = $scopeName;
        $this->data['OwnerName']      = $scopeName ?: 'All of Amtgard';
        $this->data['AnswerableTypes'] = $this->Survey->answerable_types();
        $this->data['CrosstabSources'] = $this->Survey->crosstab_sources();
        $this->data['CrosstabTargets'] = $this->Survey->crosstab_targets();
        $this->data['CrosstabTypes']   = $this->Survey->crosstab_types();
        // Managers only, as for a question split; with the data gate off every
        // response is anonymous, so there is nothing to split by.
        $this->data['SplitAwards'] = ($access['level'] ?? null) === 'manage' && !empty($row['data_gate_enabled'])
            ? $this->Survey->split_awards((string) $row['scope_type'], (int) $row['scope_id'])
            : [];
    }

    // -----------------------------------------------------------------------
    // crosstabs — one question by one or two splits, as a table
    // Route: Survey/crosstabs/{id} (managers only, like every split)
    // -----------------------------------------------------------------------
    public function crosstabs($id = null)
    {
        $this->setPageTitle('Survey Crosstabs');
        $uid      = $this->uid();
        $surveyId = (int) preg_replace('/[^0-9]/', '', (string) $id);

        $row = $this->Survey->get_row($surveyId);
        if ($row === null) {
            $this->data['Error'] = 'Survey not found.';
            return;
        }
        if (!$this->Survey->can_manage($uid, $row)) {
            $this->no_authorization('', 'You do not have permission to split results for this survey.');
            return;
        }
        if ((string) ($row['title'] ?? '') !== '') {
            $this->setPageTitle('Survey Crosstabs: ' . $row['title']);
            $this->data['page_title_verbatim'] = true;
        }
        $this->resultsBreadcrumb($row, null, [UIR . 'Survey/crosstabs/' . $surveyId => 'Crosstabs']);

        $this->data['SurveyId']        = $surveyId;
        $this->data['SurveyTitle']     = (string) ($row['title'] ?? '');
        $this->data['Questions']       = $this->Survey->get($surveyId)['Questions'] ?? [];
        $this->data['Kingdoms']        = $this->Survey->kingdoms_present($surveyId);
        $this->data['AnswerableTypes'] = $this->Survey->answerable_types();
        $this->data['CrosstabTypes']   = $this->Survey->crosstab_types();
        $this->data['CrosstabSources'] = $this->Survey->crosstab_sources();
        // With the data gate off every response is anonymous: question splits only.
        $this->data['SplitAwards']     = !empty($row['data_gate_enabled'])
            ? $this->Survey->split_awards((string) $row['scope_type'], (int) $row['scope_id'])
            : [];
        $this->data['GroupSets']       = $this->Survey->group_sets($uid);
    }

    // -----------------------------------------------------------------------
    // export — CSV download of the filtered rows
    // Route: Survey/export/{id}?filters=<json>
    // -----------------------------------------------------------------------
    public function export($id = null)
    {
        $uid      = $this->uid();
        $surveyId = (int) preg_replace('/[^0-9]/', '', (string) $id);

        $row = $this->Survey->get_row($surveyId);
        if ($row === null) {
            $this->data['Error'] = 'Survey not found.';
            return;
        }
        if (!$this->Survey->can_manage($uid, $row)) {
            if ($uid > 0) {
                // A CSV route should not answer 200 with an HTML page to a scripted client.
                http_response_code(403);
            }
            $this->no_authorization('', 'You do not have permission to export this survey.');
            return;
        }

        $filters = [];
        if (isset($_GET['filters'])) {
            $decoded = json_decode((string) $_GET['filters'], true);
            $filters = is_array($decoded) ? $decoded : [];
        }
        // The domain normalizes the filters and writes the export audit row.
        // format=analysis: coded wide CSV; format=codebook: its codebook (#36).
        // format=crosstab: the crosstabs explorer's table, from ?spec=.
        $format = isset($_GET['format']) && in_array($_GET['format'], ['analysis', 'codebook', 'crosstab'], true) ? $_GET['format'] : '';

        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="survey-' . $surveyId . ($format !== '' ? '-' . $format : '') . '.csv"');
        header('Cache-Control: no-cache, must-revalidate');
        header('X-Content-Type-Options: nosniff');

        // Stream each 500-row batch as it is built (#42) rather than holding
        // the whole file in memory. Drop any output buffers first so flush()
        // actually reaches the client and stray buffered output cannot
        // corrupt the CSV. Release the session lock too, so a long export does
        // not block the viewer's other tabs.
        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        session_write_close();
        if ($format === 'crosstab') {
            echo $this->Survey->crosstab_csv($surveyId, isset($_GET['spec']) && is_string($_GET['spec']) ? $_GET['spec'] : '');
            exit();
        }
        if ($format === 'codebook') {
            echo $this->Survey->analysis_codebook($surveyId);
            exit();
        }
        $stream = $format === 'analysis' ? 'analysis_stream' : 'csv_stream';
        $this->Survey->$stream($surveyId, $filters, function (string $chunk): void {
            echo $chunk;
            flush();
        });
        exit();
    }
}
