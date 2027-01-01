<?php

/**
 * Release Feature Utilization: how much each release's features are used.
 *
 * The page is a stack of cards, one per feature. Outline() describes every card
 * without running a query, so the page can be drawn at once; Card() runs the
 * queries for one card, and the page asks for each as the reader nears it.
 *
 * To add a card: give it an entry in releases() and a card<Key>() method that
 * returns kpis, charts and links. `shape` is how many of each it draws, for the
 * placeholder that holds its space; ReleaseUtilizationTest checks it is right.
 *
 * A failed query throws, and Card() turns that into 'unavailable'. A missing table
 * must never read as a feature nobody uses.
 *
 * Every figure is an org-wide count. ORK admins only (gated in controller.Reports).
 */
class ReleaseUtilization extends Ork3
{
    /** Placeholder until release; keep in step with orkui/whats_new_content.php. */
    public const HYDRA_II_DATE = '2026-12-31';

    /** How long the cards of one visit share the active-player count. */
    private const SHARED_SECONDS = 600;

    /** @var array<string, int> counts more than one card divides by */
    private array $shared = [];

    // ---------------------------------------------------------------- Outline

    /**
     * Every release and card, newest first, with no queries.
     *
     * @return list<array{version: string, name: string, date: string, blurb: string, features: list<array<string, mixed>>}>
     */
    public function Outline(): array
    {
        $out = [];
        foreach (self::releases() as $release) {
            $features = [];
            foreach ($release['features'] as $key => [$title, $description, $shape]) {
                $features[] = ['key' => $key, 'title' => $title, 'description' => $description, 'shape' => $shape];
            }
            $release['features'] = $features;
            $out[] = $release;
        }
        return $out;
    }

    /**
     * One card's numbers. Null when there is no such card; 'unavailable' => true
     * when any of its queries failed.
     *
     * @return array{key: string, title: string, description: string, kpis: list<array<string, mixed>>, charts: list<array<string, mixed>>, links: list<array<string, mixed>>, unavailable: bool}|null
     */
    public function Card($key): ?array
    {
        foreach (self::releases() as $release) {
            if (!isset($release['features'][$key])) {
                continue;
            }
            [$title, $description] = $release['features'][$key];
            $card = ['key' => $key, 'title' => $title, 'description' => $description, 'kpis' => [], 'charts' => [], 'links' => [], 'unavailable' => false];
            try {
                return array_merge($card, $this->{'card' . str_replace('_', '', ucwords($key, '_'))}());
            } catch (ReleaseUtilizationQueryFailed $e) {
                logtrace('ReleaseUtilization card failed: ' . $key, $e->getMessage());
                return array_merge($card, ['unavailable' => true]);
            }
        }
        return null;
    }

    /** The strip across the top of the page. A value is null when it could not be read. */
    public function Totals(): array
    {
        $read = static function (callable $count): ?int {
            try {
                return $count();
            } catch (ReleaseUtilizationQueryFailed $e) {
                logtrace('ReleaseUtilization total failed', $e->getMessage());
                return null;
            }
        };
        return [
            'active_players'         => $read(fn () => $this->activePlayers()),
            'players_with_design'    => $read(fn () => $this->playersWithDesign()),
            'active_recommendations' => $read(fn () => $this->openRecommendations()),
        ];
    }

    /** The whole report at once: every card's queries. The page itself never asks for this. */
    public function Report(): array
    {
        $this->shared = [];
        $releases = $this->Outline();
        foreach ($releases as &$release) {
            $release['features'] = array_map(fn ($f) => $this->Card($f['key']), $release['features']);
        }
        unset($release);
        return ['generated_at' => date('Y-m-d H:i:s'), 'totals' => $this->Totals(), 'releases' => $releases];
    }

    /** key => [title, description, shape: [KPI tiles, charts, link tiles]] per release. */
    private static function releases(): array
    {
        $sessCap = (int)Authorization::MAX_SESSIONS_PER_USER;
        return [
            [
                'version' => '3.5.9',
                'name' => 'Hydra II',
                'date' => self::HYDRA_II_DATE,
                'blurb' => 'Paying dues, running an event and planning regalia from the ORK, with beltlines players keep up themselves.',
                'features' => [
                    'gate_payments' => ['Event Payments', 'Event staff record who has paid, at the gate or ahead of time. The ORK does not take the money; it keeps the log.', [4, 1, 1]],
                    'event_status' => ['Cancelled and Postponed Events', 'Organizers mark an event Cancelled or Postponed, with a note, instead of deleting it.', [3, 0, 0]],
                    'dues_setup' => ['Dues Payment Setup', 'Parks tell members how to pay dues: instructions, and a button to PayPal, Venmo or wherever the park takes them.', [3, 1, 0]],
                    'dues_results' => ['Paying Dues', 'Members open the Pay dues panel from their Dues card or the dues reminder and go on to pay.', [4, 1, 0]],
                    'beltline_requests' => ['Beltline Requests', 'Players add peers and associates themselves from My Amtgard. Nothing shows until the other person confirms.', [6, 1, 0]],
                    'beltline_relationships' => ['Beltline Associations', 'Every association on record that names its sponsor, whether a player or an officer entered it.', [5, 1, 0]],
                    'regalia_preferences' => ['Regalia Preferences', 'Players keep measurements and preferences on file for the people who make their regalia. Only the number of people is counted here.', [6, 0, 0]],
                    'regalia_court' => ['Regalia at Court', 'The Court Planner lists the pieces each award needs, who is making them, and how far along they are.', [6, 1, 0]],
                    'event_site_maps' => ['Event Site Maps', 'Organizers upload a map of the site and mark what is where.', [3, 0, 1]],
                    'event_sharing' => ['Events Shared Between Kingdoms', 'A Kingdom shows another Kingdom\'s event on its own page.', [4, 0, 1]],
                    'recruitment_source' => ['How Did You Find Us?', 'New players can say how they found Amtgard when their account is created, or add it later.', [3, 1, 0]],
                ],
            ],
            [
                'version' => '3.5.8',
                'name' => 'Dragon II',
                'date' => '2026-12-03',
                'blurb' => 'The Scrollery: award certificates printed from the ORK record by players, officers and whole courts, with custom scrolls, a new typesetting engine and a deeper Court Planner behind them.',
                'features' => [
                    'scrollery_prints' => ['Certificates Printed', 'Award certificates sent to print from the Scrollery, from a player\'s own record, an officer\'s award records, the composer or a court.', [7, 3, 1]],
                    'scrollery_courts' => ['Scrollery at Court', 'Court lines set to Scrollery Print and printed in one run from the planner, alongside the deeper scroll tracking and Kingdom Courts held at a park.', [6, 1, 0]],
                    'scrollery_design' => ['Custom Scrolls & Design', 'Custom Award and Custom Title scrolls, certificates composed by hand, and the design choices officers made along the way.', [3, 2, 0]],
                ],
            ],
            [
                'version' => '3.5.7',
                'name' => 'Garber',
                'date' => '2026-11-22',
                'blurb' => 'Surveys come to the ORK: Amtgard, a kingdom or a park builds a phone-friendly survey and eligible players answer it from My Amtgard, choosing how much of their identity travels with their answers — with bonus credit toward class levels as a thank-you.',
                'features' => [
                    'surveys_created' => ['Surveys Created', 'Amtgard, a kingdom or a park builds a survey, narrows who it is for, opens it, and later closes it. Counts are of surveys that still exist — a deleted survey is gone from every figure.', [12, 4, 1]],
                    'survey_responses' => ['Survey Responses & Trends', 'Eligible players answer an open survey from My Amtgard or a share link. Test submissions by survey authors are excluded; every figure is an org-wide count, never broken out by respondent.', [12, 5, 0]],
                    'survey_credit' => ['Bonus Credit for Answering', 'A kingdom or park can reward everyone who completes a survey and links it to their profile with bonus credit toward class levels. Credit is granted the moment the response is submitted.', [8, 2, 0]],
                    'bonus_credits' => ['Bonus Credits Awarded', 'Bonus credit counts toward a player\'s class levels and lives in its own category on their profile. Survey credit is one source; kingdoms can also create credits and appoint officers to grant them. Figures cover every bonus credit, whatever its origin.', [12, 3, 0]],
                    'survey_discovery' => ['Finding Surveys', 'Open surveys promote themselves with a site banner, an Available Surveys card on My Amtgard, kingdom and park pages, and a share link. Link opens are not tracked, so reach is read from the banner and what players do with it.', [4, 0, 0]],
                ],
            ],
            [
                'version' => '3.5.6',
                'name' => 'Crown',
                'date' => '2026-10-09',
                'blurb' => 'Court Planner and the Recommendations Manager: plan a court, run it or record it from the printed packet, credit the artisans, and work the recommendation queue — pass down, snooze, queue for court or grant — from one page.',
                'features' => [
                    'court_planner' => ['Court Planner', 'Kingdom and park officers plan a court as an ordered list of awards — drawn from recommendations or added directly — before it is held.', [7, 2, 1]],
                    'court_run' => ['Running & Recording Court', 'A published court is run live or recorded afterwards from the printed packet. Grants are staged at court and written to the permanent award record when the court is completed.', [6, 2, 1]],
                    'court_artisans' => ['Scrolls, Regalia & Artisans', 'Each court award can track whether its scroll and regalia are ready, and credit the people who made them — credit the herald reads out and the public Court Report prints.', [6, 1, 0]],
                    'recs_workflow' => ['Recommendations Manager', 'Officers work the recommendation queue from one page: pass a recommendation down to the recipient\'s park, snooze it until the next monarchy, put it on a court, or grant it directly.', [7, 2, 1]],
                    'rec_notifications' => ['Grant Notifications', 'When a recommendation is granted — at court or straight from the manager — the people who recommended and seconded it are told on their own profile.', [4, 1, 0]],
                ],
            ],
            [
                'version' => '3.5.5',
                'name' => 'Hydra',
                'date' => '2026-08-22',
                'blurb' => 'Engine hardening and multi-device sessions: up to three concurrent sign-ins per player, session visibility with Log Out Everywhere, unified tables, and a broad regression-audit pass.',
                'features' => [
                    'multi_sessions' => ['Multi-Device Sessions', 'Up to ' . $sessCap . ' concurrent sign-ins per player, with session visibility and Log Out Everywhere in the account menu. Live snapshot: these numbers reflect sessions open right now, not a running total.', [5, 3, 0]],
                ],
            ],
            [
                'version' => '3.5.4',
                'name' => 'Walker',
                'date' => '2026-07-15',
                'blurb' => "Qualification Tests: kingdoms build a Reeve's and Corpora question bank, publish a versioned test, and players sit it for a dated qualification.",
                'features' => [
                    'qual_adoption' => ['Qualification Tests', "Kingdoms opt in to the Reeve's and Corpora qualification tests, then build and publish the version their players sit.", [4, 1, 2]],
                    'qual_bank' => ['Question Banks & Versions', 'Managers write or import questions, gather them into named versions, and publish one version at a time as the live test.', [8, 2, 0]],
                    'qual_sharing' => ['Question Library Sharing', "Kingdoms opt in to share their published Reeve's Test questions with other kingdoms, and in return can import from the shared library.", [3, 1, 2]],
                    'qual_taking' => ['Taking the Test', 'Players sit their kingdom\'s published test and earn a dated qualification; every submission is logged, pass or fail.', [8, 1, 0]],
                ],
            ],
            [
                'version' => '3.5.3',
                'name' => 'Rose',
                'date' => '2026-07-01',
                'blurb' => 'Event Planning Expansion: schedule, staff, fees and feast on the event page, day-of QR sign-in and self-registration, custom hero banners, and a smarter calendar.',
                'features' => [
                    'event_schedule' => ['Event Schedule & Activity Leads', 'Organizers build a per-occurrence agenda — activities with categories, locations, and the members leading each one.', [6, 1, 1]],
                    'event_staff' => ['Event Staff & Delegated Capabilities', 'Officers appoint event staff and grant granular powers — manage, attendance, schedule, feast — without handing over full park-officer rights.', [7, 1, 1]],
                    'event_fees' => ['Admission, Fees & Ticket Links', 'Events publish priced admission tiers and a ticket-sales link so attendees know costs up front.', [5, 1, 1]],
                    'feast' => ['Feast Planning & Dietary Needs', 'Feast is part of the event schedule — menus, costs, dietary notes and allergens together — and players can record dietary preferences for planners.', [5, 1, 1]],
                    'signin_selfreg' => ['Day-of Sign-In & Self-Registration', 'QR sign-in links let players check themselves in, and self-registration links let brand-new players create an account on the spot.', [8, 1, 0]],
                    'account_helper' => ['Account Helper', 'In-person account recovery, added December 16, 2026. An officer who can edit a player shows a QR code from their profile; the player scans it and sets a new password, username and email on their phone, no email on file needed.', [10, 1, 1]],
                    'hero_banners' => ['Custom Hero Banners', 'Players, parks, kingdoms, units and events can upload a framed hero banner image for their profile masthead.', [5, 1, 5]],
                    'calendar_items' => ['Calendar Items & Smarter Calendar', 'Kingdoms and parks add standalone calendar items — kingdom-wide entries plus officer-only or locals-only visibility.', [5, 1, 1]],
                    'event_type' => ['Event Types', 'Occurrences can be typed (Coronation, Midreign, Warmaster, etc.), driving the icons and labels that distinguish them on the Kingdom events tab.', [1, 1, 0]],
                    'event_links' => ['Event External Links', 'Events attach external links — registration, rules, Discord, ticket sales and more.', [2, 1, 0]],
                    'parkday_recurrence' => ['Flexible Park-Day Recurrence', "Park days can recur on an 'every X weeks' cadence in addition to weekly, monthly and week-of-month.", [1, 1, 0]],
                ],
            ],
            [
                'version' => '3.5.2',
                'name' => 'Mask',
                'date' => '2026-05-13',
                'blurb' => 'Profile storytelling: custom nameplates, milestones, and recommendation seconds.',
                'features' => [
                    'nameplate' => ['Nameplate & Profile Story', 'Players personalize their profile masthead with custom colors, prefixes/suffixes, fonts, pronunciation guides and a written persona.', [8, 3, 0]],
                    'viewer_fonts' => ['Accessibility Fonts', 'Readers can swap profile typography for simpler or dyslexia-friendly typefaces.', [2, 0, 0]],
                    'milestones' => ['Personal Milestones', 'Players pin dated, captioned milestones to their profile timeline.', [3, 0, 0]],
                    'rec_seconds' => ['Recommendation Seconds', 'Members add weight to an award recommendation by seconding it, optionally with a note.', [5, 0, 0]],
                    'rec_activity' => ['Recommendation Activity (before vs after)', 'Monthly award-recommendation submission rate in the 180 days before the 3.5.2 release versus the period since launch (normalized per month).', [1, 1, 0]],
                ],
            ],
            [
                'version' => '3.5.1',
                'name' => 'Owl',
                'date' => '2026-04-18',
                'blurb' => 'A supercharged Event RSVP tab.',
                'features' => [
                    'event_rsvp' => ['Event RSVP', 'Players signal attendance on event pages as going or interested.', [5, 2, 0]],
                ],
            ],
            [
                'version' => '3.5.0',
                'name' => 'Dragon',
                'date' => '2026-04-02',
                'blurb' => 'The big redesign: new profiles, events, tournaments — plus org-level adoption signals.',
                'features' => [
                    'heraldry' => ['Heraldry Adoption', 'Players and events display custom heraldry and banners.', [3, 0, 0]],
                    'weekly_recap' => ['Weekly Recap', 'Auto-generated weekly digests of kingdom activity.', [1, 0, 0]],
                    'awareness' => ['Feature Awareness (What\'s New)', 'Players are shown a What\'s New modal each release; this tracks who has seen each version.', [1, 1, 0]],
                    'activity_impact' => ['Activity Impact (before vs after redesign)', 'Events held and RSVPs made per month in the 180 days before the 3.5.0 redesign versus the period since launch (normalized per month).', [2, 1, 0]],
                ],
            ],
        ];
    }

    // ---------------------------------------------------------------- Reading the database

    /** Run a query, or throw: callers never have to tell "none" from "broken". */
    private function select($sql)
    {
        $this->db->Clear();
        $r = $this->db->query($sql);
        $error = $r ? ($r->__ERROR[0] ?? null) : ['', 'no result', []];
        if ($error !== null && $error[1] !== '00000') {
            throw new ReleaseUtilizationQueryFailed($error[1] . ' ' . ($error[2][2] ?? ''));
        }
        return $r;
    }

    /** The first row's `c`, as an int. */
    private function scalar($sql): int
    {
        $r = $this->select($sql);
        return $r->next() ? (int)$r->c : 0;
    }

    /**
     * Several counts over the same rows, in one pass of the table. $counts are
     * rows() and distinct() expressions; the result is in the same order.
     *
     * @param string       $from   What follows FROM (it may carry its own WHERE).
     * @param list<string> $counts
     * @return list<int>
     */
    private function tally($from, array $counts): array
    {
        $cols = [];
        foreach ($counts as $i => $expr) {
            $cols[] = $expr . ' AS n' . $i;
        }
        $r = $this->select('SELECT ' . implode(', ', $cols) . ' FROM ' . $from);
        $r->next();
        $out = [];
        foreach ($counts as $i => $_) {
            $out[] = (int)$r->{'n' . $i};
        }
        return $out;
    }

    /** For tally(): how many rows match. */
    private static function rows($where = '1 = 1'): string
    {
        return "COUNT(CASE WHEN {$where} THEN 1 END)";
    }

    /** For tally(): how many different values of $column the matching rows hold. */
    private static function distinct($column, $where = '1 = 1'): string
    {
        return "COUNT(DISTINCT CASE WHEN {$where} THEN {$column} END)";
    }

    /** Rows of a "SELECT ... AS k, COUNT(*) AS c" query. */
    private function breakdown($sql): array
    {
        $out = [];
        $r = $this->select($sql);
        while ($r->next()) {
            $out[] = ['k' => (string)$r->k, 'c' => (int)$r->c];
        }
        return $out;
    }

    /** Run a "SELECT <Y-m-d> AS k, COUNT(*) AS c" query into a k => c map. */
    private function dateCounts($sql): array
    {
        return array_column($this->breakdown($sql), 'c', 'k');
    }

    // ---------------------------------------------------------------- Counts several cards divide by

    private function shared($name, $sql): int
    {
        return $this->shared[$name] ??= $this->scalar($sql);
    }

    /**
     * Distinct players with an attendance record in the last two years. Most cards
     * show a share of it and it is the one slow count here, so the separate requests
     * of one visit share it briefly.
     */
    private function activePlayers(): int
    {
        if (!isset($this->shared['active_players'])) {
            $cache = Ork3::$Lib->ghettocache;
            $count = $cache->get('ReleaseUtilization.activePlayers', 'all', self::SHARED_SECONDS);
            if (!is_int($count)) {
                $count = $this->scalar(
                    'SELECT COUNT(DISTINCT mundane_id) AS c FROM ' . DB_PREFIX . 'attendance WHERE `date` >= DATE_SUB(CURDATE(), INTERVAL 2 YEAR)'
                );
                $cache->cache('ReleaseUtilization.activePlayers', 'all', $count);
            }
            $this->shared['active_players'] = $count;
        }
        return $this->shared['active_players'];
    }

    private function playersWithDesign(): int
    {
        return $this->shared('designs', 'SELECT COUNT(*) AS c FROM ' . DB_PREFIX . 'mundane_design');
    }

    private function openRecommendations(): int
    {
        return $this->shared('recommendations', 'SELECT COUNT(*) AS c FROM ' . DB_PREFIX . 'recommendations WHERE deleted_at IS NULL');
    }

    /** Includes principalities and leaves out Retired Kingdoms. */
    private function activeKingdoms(): int
    {
        return $this->shared('kingdoms', 'SELECT COUNT(*) AS c FROM ' . DB_PREFIX . "kingdom WHERE active = 'Active'");
    }

    private function activeParks(): int
    {
        return $this->shared('parks', 'SELECT COUNT(*) AS c FROM ' . DB_PREFIX . "park WHERE active = 'Active'");
    }

    private function courts(): int
    {
        return $this->shared('courts', 'SELECT COUNT(*) AS c FROM ' . DB_PREFIX . 'court');
    }

    /** Lines on a court that still exists. */
    private function courtAwards(): int
    {
        return $this->shared('court_awards', 'SELECT COUNT(*) AS c FROM ' . DB_PREFIX . 'court_award ca JOIN ' . DB_PREFIX . 'court c ON c.court_id = ca.court_id');
    }

    private function awardsGivenAtCourt(): int
    {
        return $this->shared('awards_given', 'SELECT COUNT(*) AS c FROM ' . DB_PREFIX . 'court_award ca JOIN ' . DB_PREFIX . "court c ON c.court_id = ca.court_id WHERE ca.status = 'given'");
    }

    private function surveys(): int
    {
        return $this->shared('surveys', 'SELECT COUNT(*) AS c FROM ' . DB_PREFIX . 'survey');
    }

    private function openSurveys(): int
    {
        return $this->shared('open_surveys', 'SELECT COUNT(*) AS c FROM ' . DB_PREFIX . "survey WHERE status = 'open'");
    }

    /** $value as a percentage of $of, or null when there is nothing to be a share of. */
    private static function share($value, $of): ?float
    {
        return $of > 0 ? round(($value / $of) * 100, 1) : null;
    }

    private function pctOfPlayers($value): ?float
    {
        return self::share($value, $this->activePlayers());
    }

    /** For features a Kingdom opts in to, where a share of players would mean nothing. */
    private function pctOfKingdoms($value): ?float
    {
        return self::share($value, $this->activeKingdoms());
    }

    // ---------------------------------------------------------------- Building tiles and charts

    /**
     * Quantile of a list of durations (seconds), linear interpolation between
     * the two nearest ranks. $q = 0.5 is the median. Null for an empty list.
     * Non-positive values are ignored, matching the query that feeds it.
     *
     * @param int[]|float[] $seconds
     */
    public static function DurationQuantile(array $seconds, float $q): ?float
    {
        $v = array_values(array_filter(array_map('floatval', $seconds), fn ($x) => $x > 0));
        $n = count($v);
        if ($n === 0) {
            return null;
        }
        sort($v);
        $q = max(0.0, min(1.0, $q));
        $pos = $q * ($n - 1);
        $lo = (int)floor($pos);
        $hi = (int)ceil($pos);
        return $v[$lo] + ($v[$hi] - $v[$lo]) * ($pos - $lo);
    }

    /**
     * One KPI tile. $delta is a preformatted signed percentage ('+37%') and $deltaDir
     * ('up' | 'down' | 'flat') colours it.
     */
    private static function kpi($label, $value, $denom, $pct, $hint, $delta = null, $deltaDir = null, $pctLabel = null, $suffix = null, $decimals = 0)
    {
        $kpi = array(
            'label'    => $label,
            'value'    => $value,
            'denom'    => ($denom === null) ? null : (int)$denom,
            'pct'      => ($pct === null) ? null : $pct,
            'hint'     => ($hint === null) ? null : $hint,
            'delta'    => ($delta === null) ? null : (string)$delta,
            'deltaDir' => ($deltaDir === null) ? 'flat' : $deltaDir,
        );
        if ($pctLabel !== null && $pctLabel !== '') {
            $kpi['pctLabel'] = (string)$pctLabel;
        }
        if ($suffix !== null && $suffix !== '') {
            $kpi['suffix'] = (string)$suffix;
        }
        // Rates and averages carry a decimal place; plain counts render whole.
        if ((int)$decimals > 0) {
            $kpi['decimals'] = (int)$decimals;
        }
        return $kpi;
    }

    /**
     * Fill a date-keyed count map into a gap-free series, so a quiet day or week shows
     * as 0 instead of vanishing from the chart. Weeks start on Monday, as in the SQL.
     *
     * @param string $step 'day' | 'week'
     */
    private static function fillSeries(array $counts, $periods, $step): array
    {
        $rows = array();
        $today = strtotime(date('Y-m-d'));
        if ($step === 'week') {
            $start = strtotime('monday this week', $today);
            for ($i = $periods - 1; $i >= 0; $i--) {
                $ts = strtotime('-' . $i . ' week', $start);
                $rows[] = array('k' => date('M j', $ts), 'c' => (int)($counts[date('Y-m-d', $ts)] ?? 0));
            }
        } else {
            for ($i = $periods - 1; $i >= 0; $i--) {
                $ts = strtotime('-' . $i . ' day', $today);
                $rows[] = array('k' => date('M j', $ts), 'c' => (int)($counts[date('Y-m-d', $ts)] ?? 0));
            }
        }
        return $rows;
    }

    /**
     * Format a raw DB datetime as a human-readable date. The project never
     * surfaces raw ISO timestamps, so link-tile subtitles go through here.
     * Returns null for empty / zero / unparseable values so the tile simply
     * omits the subtitle rather than printing a bogus date.
     */
    private static function niceDate($raw)
    {
        if ($raw === null || $raw === '' || strncmp((string)$raw, '0000-00-00', 10) === 0) {
            return null;
        }
        $ts = strtotime((string)$raw);
        return ($ts === false) ? null : date('F j, Y', $ts);
    }

    /**
     * Build one link-tile entry for the data contract. Always emits a valid tile
     * (empty items[] when there is nothing to link) so the template can render a
     * graceful empty state, mirroring chart()'s contract.
     *
     * @param array $rows Each ['label' => string, 'route' => string, 'sub' => string|null].
     *                    Rows with a blank label are skipped.
     */
    private static function linkTile($title, $rows)
    {
        $items = array();
        foreach ($rows as $row) {
            $label = isset($row['label']) ? trim((string)$row['label']) : '';
            if ($label === '') {
                continue;
            }
            $item = array(
                'label' => $label,
                'route' => (string)$row['route'],
            );
            if (isset($row['sub']) && $row['sub'] !== null && $row['sub'] !== '') {
                $item['sub'] = (string)$row['sub'];
            }
            $items[] = $item;
        }
        return array(
            'title' => $title,
            'items' => $items,
        );
    }

    /**
     * Build a "3 random example events" link tile for a Rose event feature.
     * Every Rose event table keys on event_calendardetail_id, so the route needs
     * both ids: join up to the occurrence for event_id and to the event for its
     * name. $table / $extraWhere are code-supplied constants, never user input.
     *
     * @param string $table      Event child table, minus the DB prefix.
     * @param string $extraWhere Optional additional filter on that table (alias `src`).
     */
    private function eventLinkTile($title, $table, $extraWhere = '')
    {
        $p = DB_PREFIX;
        $where = "e.name IS NOT NULL AND e.name <> ''";
        if ($extraWhere !== '') {
            $where .= ' AND ' . $extraWhere;
        }
        $rows = array();
        $r = $this->select(
            "SELECT DISTINCT e.name AS label, cd.event_id AS eid,
                    cd.event_calendardetail_id AS cdid, cd.event_start AS starts
               FROM `{$p}{$table}` src
               JOIN `{$p}event_calendardetail` cd ON cd.event_calendardetail_id = src.event_calendardetail_id
               JOIN `{$p}event` e ON e.event_id = cd.event_id
              WHERE {$where}
              ORDER BY RAND() LIMIT 3"
        );
        while ($r->next()) {
            $rows[] = array(
                'label' => $r->label,
                'route' => 'Event/detail/' . (int)$r->eid . '/' . (int)$r->cdid,
                'sub'   => self::niceDate($r->starts),
            );
        }
        return self::linkTile($title, $rows);
    }

    /**
     * Build the full list of active kingdoms that have a qualification-test switch
     * turned on, as a link tile. The switch lives in ork_configuration and its
     * value is JSON round-tripped, so the stored literal is '"1"' (quotes included).
     * $key is a code-supplied constant, never user input, but it is whitelisted
     * anyway since it is inlined into the SQL.
     *
     * @param string $key 'QualTestReeveEnabled' | 'QualTestCorporaEnabled'
     */
    private function qualKingdomTile($title, $key)
    {
        $p = DB_PREFIX;
        $allowed = array('QualTestReeveEnabled', 'QualTestCorporaEnabled');
        if (!in_array($key, $allowed, true)) {
            return self::linkTile($title, array());
        }
        $rows = array();
        $r = $this->select(
            "SELECT k.kingdom_id, k.name
               FROM `{$p}configuration` cfg
               JOIN `{$p}kingdom` k ON k.kingdom_id = cfg.id AND k.active = 'Active'
              WHERE cfg.type = 'Kingdom' AND cfg.`key` = '{$key}' AND cfg.value = '\"1\"'
              ORDER BY k.name ASC"
        );
        while ($r->next()) {
            $rows[] = array(
                'label' => $r->name,
                'route' => 'Kingdom/index/' . (int)$r->kingdom_id,
            );
        }
        return self::linkTile($title, $rows);
    }

    /**
     * Every active kingdom with its shared-question-library state, by name.
     * shares   — a saved REEVE qual_config row with share_questions = 1 (no row = out).
     * reeve_on — the QualTestReeveEnabled switch is on ('"1"', JSON round-tripped).
     * shared_q — active Reeve questions in a PUBLISHED version, i.e. what the
     *            kingdom would put in the library; mirrors the join in
     *            QualTest::getLibraryQuestions() minus the share filter.
     *
     * @return array list of ['kingdom_id' => int, 'name' => string, 'shares' => bool, 'reeve_on' => bool, 'shared_q' => int]
     */
    private function qualSharingKingdoms()
    {
        $p = DB_PREFIX;
        $rows = array();
        $r = $this->select(
            "SELECT k.kingdom_id, k.name,
                    COALESCE(qc.share_questions, 0) AS shares,
                    EXISTS (
                        SELECT 1 FROM `{$p}configuration` cfg
                         WHERE cfg.type = 'Kingdom' AND cfg.id = k.kingdom_id
                           AND cfg.`key` = 'QualTestReeveEnabled' AND cfg.value = '\"1\"'
                    ) AS reeve_on,
                    (
                        SELECT COUNT(DISTINCT q.qual_question_id)
                          FROM `{$p}qual_question` q
                          JOIN `{$p}qual_set_question` sq ON sq.qual_question_id = q.qual_question_id
                          JOIN `{$p}qual_question_set` s
                            ON s.qual_question_set_id = sq.qual_question_set_id
                           AND s.kingdom_id = q.kingdom_id AND s.test_type = 'reeve' AND s.status = 'published'
                         WHERE q.kingdom_id = k.kingdom_id AND q.test_type = 'reeve' AND q.status = 'active'
                    ) AS shared_q
               FROM `{$p}kingdom` k
               LEFT JOIN `{$p}qual_config` qc
                 ON qc.kingdom_id = k.kingdom_id AND qc.test_type = 'reeve'
              WHERE k.active = 'Active'
              ORDER BY k.name ASC"
        );
        while ($r->next()) {
            $rows[] = array(
                'kingdom_id' => (int)$r->kingdom_id,
                'name'       => $r->name,
                'shares'     => ((int)$r->shares === 1),
                'reeve_on'   => ((int)$r->reeve_on === 1),
                'shared_q'   => (int)$r->shared_q,
            );
        }
        return $rows;
    }

    /**
     * Build a link tile listing kingdoms from a caller-supplied query. The query
     * must select kingdom_id, name and a count aliased `c`; each tile row links to
     * the kingdom and carries "<c> <noun>" as its subtitle. $sql is assembled from
     * code constants by the caller, never from user input.
     *
     * @param string $singular Subtitle noun when c is 1 (e.g. 'court').
     * @param string $plural   Subtitle noun otherwise (e.g. 'courts').
     */
    private function kingdomTile($title, $sql, $singular, $plural)
    {
        $rows = array();
        $r = $this->select($sql);
        while ($r->next()) {
            $count  = (int)$r->c;
            $rows[] = array(
                'label' => $r->name,
                'route' => 'Kingdom/index/' . (int)$r->kingdom_id,
                'sub'   => number_format($count) . ' ' . ($count === 1 ? $singular : $plural),
            );
        }
        return self::linkTile($title, $rows);
    }

    /**
     * Convert a breakdown array into a chart entry. Always emits a valid chart
     * (empty categories/data when the breakdown is empty) so the template can
     * render a graceful "No data yet" state.
     *
     * @param string $type 'column' | 'bar' | 'pie'
     */
    private static function chart($id, $type, $title, $breakdown, $seriesName = 'Count')
    {
        $categories = array();
        $data = array();
        foreach ($breakdown as $row) {
            $categories[] = $row['k'];
            $data[] = (int)$row['c'];
        }
        $chart = array(
            'id'         => $id,
            'type'       => $type,
            'title'      => $title,
            'categories' => $categories,
        );
        if ($type === 'pie') {
            $chart['data'] = $data;
        } else {
            $chart['series'] = array(
                array('name' => $seriesName, 'data' => $data),
            );
        }
        return $chart;
    }

    /**
     * Compute a before/after per-month impact bundle for a release, matching the
     * recon windowDefinition exactly:
     *   BEFORE = [release - 180 days, release - 1 day]  -> 180 / 30.44 months
     *   AFTER  = [release, today]                       -> inclusive days / 30.44
     * Per-month rate = count / months. Delta% = round((after-before)/before*100).
     * Divide-by-zero guarded (delta=null, deltaDir='flat' when before rate is 0).
     *
     * @return array {beforeCount, afterCount, beforePerMonth, afterPerMonth,
     *                deltaPct(int|null), delta(string|null), deltaDir}
     */
    private function impact($table, $dateCol, $releaseDate, $extraWhere = '')
    {
        $today  = date('Y-m-d');
        $relTs  = strtotime($releaseDate);
        $beforeStart = date('Y-m-d', strtotime('-180 days', $relTs));
        $beforeEnd   = date('Y-m-d', strtotime('-1 day', $relTs));

        $p = DB_PREFIX;
        $where = "`{$dateCol}` >= '{$beforeStart} 00:00:00' AND `{$dateCol}` <= '{$today} 23:59:59'" . ($extraWhere !== '' ? ' AND ' . $extraWhere : '');
        [$beforeCount, $afterCount] = $this->tally("`{$p}{$table}` WHERE {$where}", array(
            self::rows("`{$dateCol}` <= '{$beforeEnd} 23:59:59'"),
            self::rows("`{$dateCol}` >= '{$releaseDate} 00:00:00'"),
        ));

        // Inclusive day spans -> month equivalents (30.44 days/month, per recon).
        $beforeMonths = 180 / 30.44;
        $afterDays    = (int)round((strtotime($today) - $relTs) / 86400) + 1; // inclusive
        $afterMonths  = $afterDays / 30.44;

        $beforePerMonth = ($beforeMonths > 0) ? round($beforeCount / $beforeMonths, 1) : 0.0;
        $afterPerMonth  = ($afterMonths > 0) ? round($afterCount / $afterMonths, 1) : 0.0;

        if ($beforePerMonth > 0) {
            $deltaPct = (int)round((($afterPerMonth - $beforePerMonth) / $beforePerMonth) * 100);
            $delta    = ($deltaPct >= 0 ? '+' : '') . $deltaPct . '%';
            if ($afterPerMonth > $beforePerMonth) {
                $deltaDir = 'up';
            } elseif ($afterPerMonth < $beforePerMonth) {
                $deltaDir = 'down';
            } else {
                $deltaDir = 'flat';
            }
        } else {
            $deltaPct = null;
            $delta    = null;
            $deltaDir = 'flat';
        }

        return array(
            'beforeCount'    => (int)$beforeCount,
            'afterCount'     => (int)$afterCount,
            'beforePerMonth' => $beforePerMonth,
            'afterPerMonth'  => $afterPerMonth,
            'deltaPct'       => $deltaPct,
            'delta'          => $delta,
            'deltaDir'       => $deltaDir,
        );
    }

    /**
     * How many rows of a profile table have a hero banner, and three of them at random.
     *
     * @return array{0: int, 1: list<array{label: string, route: string}>}
     */
    private function bannerSample($table, $idColumn, $nameColumn, $route): array
    {
        $total = 0;
        $rows  = [];
        // The name is only sorted on, never filtered on: filtering made MySQL walk the
        // persona index over every player to find the few hundred with a banner.
        $r = $this->select(
            "SELECT {$idColumn} AS id, {$nameColumn} AS label, COUNT(*) OVER () AS total
               FROM {$table} WHERE has_banner = 1
              ORDER BY COALESCE({$nameColumn}, '') <> '' DESC, RAND() LIMIT 3"
        );
        while ($r->next()) {
            $total  = (int)$r->total;
            $rows[] = ['label' => (string)$r->label, 'route' => $route . (int)$r->id];
        }
        return [$total, $rows];
    }

    // ================================================================
    // 3.5.9 Hydra II. Everything here is new, so these are adoption counts
    // with no before and after.
    //
    // Not measured, because nothing is stored: opening Gate Mode or Event Mode,
    // reading the in-app docs, and printing on plain paper.
    // ================================================================

    /** One row is one ticket on a payment. A voided ticket stays on file, so every count but Voided leaves it out. */
    private function cardGatePayments(): array
    {
        $p = DB_PREFIX;
        [$recorded, $valid, $events, $payers, $voided] = $this->tally("`{$p}event_payment`", [
            self::rows(),
            self::rows('voided_at IS NULL'),
            self::distinct('event_calendardetail_id', 'voided_at IS NULL'),
            self::distinct('mundane_id', 'voided_at IS NULL'),
            self::rows('voided_at IS NOT NULL'),
        ]);
        $methods = $this->breakdown(
            "SELECT CASE method WHEN 'cash' THEN 'Cash' WHEN 'card' THEN 'Card' WHEN 'online' THEN 'Online' ELSE 'Other' END AS k, COUNT(*) AS c
             FROM `{$p}event_payment` WHERE voided_at IS NULL GROUP BY method ORDER BY c DESC"
        );
        return [
            'kpis' => [
                self::kpi('Events recording payments', $events, null, null, 'event dates with at least one ticket recorded and not voided'),
                self::kpi('Tickets recorded', $valid, null, null, 'tickets on a recorded payment, leaving out voided ones'),
                self::kpi('Players with a ticket', $payers, $this->activePlayers(), $this->pctOfPlayers($payers), 'distinct players with a recorded ticket'),
                self::kpi('Tickets voided', $voided, $recorded, self::share($voided, $recorded), 'recorded and then voided, for example entered by mistake', null, null, 'of tickets recorded'),
            ],
            'charts' => [self::chart('rfu-payment-method', 'pie', 'How tickets were paid', $methods, 'Tickets')],
            'links' => [$this->eventLinkTile('Example Events Recording Payments', 'event_payment', 'src.voided_at IS NULL')],
        ];
    }

    private function cardEventStatus(): array
    {
        $p = DB_PREFIX;
        [$cancelled, $postponed, $noted] = $this->tally("`{$p}event_calendardetail` WHERE occurrence_status <> 'scheduled'", [
            self::rows("occurrence_status = 'cancelled'"),
            self::rows("occurrence_status = 'postponed'"),
            self::rows("status_note IS NOT NULL AND status_note <> ''"),
        ]);
        $changed = $cancelled + $postponed;
        return [
            'kpis' => [
                self::kpi('Events cancelled', $cancelled, null, null, 'event dates marked Cancelled now; one that was put back on is not counted'),
                self::kpi('Events postponed', $postponed, null, null, 'event dates marked Postponed now'),
                self::kpi('Included a note', $noted, $changed, self::share($noted, $changed), 'organizers who told people why, or what happens next', null, null, 'of cancelled or postponed events'),
            ],
        ];
    }

    private function cardDuesSetup(): array
    {
        $p = DB_PREFIX;
        // 'None' is off, as in DuesPayment::isConfigured(); instructions stay on file but nobody sees them.
        [$ready, $button, $kingdoms] = $this->tally("`{$p}park` WHERE active = 'Active'", [
            self::rows("dues_cta_type <> 'None'"),
            self::rows("dues_cta_type NOT IN ('None', 'PrimeMinister')"),
            self::distinct('kingdom_id', "dues_cta_type <> 'None'"),
        ]);
        $types = $this->breakdown(
            "SELECT CASE dues_cta_type WHEN 'CashApp' THEN 'Cash App' WHEN 'PrimeMinister' THEN 'See the Prime Minister' ELSE dues_cta_type END AS k, COUNT(*) AS c
             FROM `{$p}park` WHERE active = 'Active' AND dues_cta_type <> 'None' GROUP BY dues_cta_type ORDER BY c DESC, k ASC"
        );
        return [
            'kpis' => [
                self::kpi('Parks with dues set up', $ready, $this->activeParks(), self::share($ready, $this->activeParks()), 'active parks that chose a way to pay, so members see the Pay dues button', null, null, 'of active parks'),
                self::kpi('Parks with a payment link', $button, $this->activeParks(), self::share($button, $this->activeParks()), 'active parks sending members to a payment site or app', null, null, 'of active parks'),
                self::kpi('Kingdoms with a park set up', $kingdoms, $this->activeKingdoms(), $this->pctOfKingdoms($kingdoms), 'Kingdoms where at least one active park has dues set up', null, null, 'of active Kingdoms'),
            ],
            'charts' => [self::chart('rfu-dues-type', 'bar', 'How parks take dues', $types, 'Parks')],
        ];
    }

    /** The ORK never sees the payment. A result is dues an officer recorded soon after the button was pressed. */
    private function cardDuesResults(): array
    {
        $p = DB_PREFIX;
        $days = (int)DuesPayment::CONVERSION_DAYS;
        [$opens, $openers, $presses, $pressers] = $this->tally("`{$p}dues_pay_click`", [
            self::rows("event = 'open'"),
            self::distinct('mundane_id', "event = 'open'"),
            self::rows("event = 'cta'"),
            self::distinct('mundane_id', "event = 'cta'"),
        ]);
        $paid = $this->scalar(
            "SELECT COUNT(DISTINCT c.mundane_id) AS c FROM `{$p}dues_pay_click` c
             JOIN `{$p}dues` d ON d.mundane_id = c.mundane_id AND d.revoked = 0
              AND d.created_on >= DATE(c.clicked_at) AND d.created_on <= DATE_ADD(DATE(c.clicked_at), INTERVAL {$days} DAY)
             WHERE c.event = 'cta'"
        );
        return [
            'kpis' => [
                self::kpi('Pay dues panel opened', $opens, null, null, 'times a player opened the Pay dues panel'),
                self::kpi('Payment button pressed', $presses, null, null, 'times a player pressed the button to go and pay'),
                self::kpi('Players who pressed it', $pressers, $openers, self::share(min($pressers, $openers), $openers), 'distinct players who went on to the payment link', null, null, 'of players who opened the panel'),
                self::kpi('Dues recorded afterwards', $paid, $pressers, self::share($paid, $pressers), "players whose dues an officer recorded within {$days} days of pressing the button", null, null, 'of players who pressed it'),
            ],
            'charts' => [[
                'id'         => 'rfu-dues-funnel',
                'type'       => 'bar',
                'title'      => 'From opening the panel to dues on record',
                'categories' => ['Opened the panel', 'Pressed the button', 'Dues recorded'],
                'series'     => [['name' => 'Players', 'data' => [$openers, $pressers, $paid]]],
            ]],
        ];
    }

    private function cardBeltlineRequests(): array
    {
        $p = DB_PREFIX;
        // A request past its expiry keeps the status 'pending' until someone next touches it.
        $lapsed = "(status = 'expired' OR (status = 'pending' AND expires_at <= NOW()))";
        [$sent, $senders, $confirmed, $declined, $expired, $withdrawn, $waiting] = $this->tally("`{$p}beltline_request`", [
            self::rows(),
            self::distinct('requested_by_id'),
            self::rows("status = 'confirmed'"),
            self::rows("status = 'declined'"),
            self::rows($lapsed),
            self::rows("status = 'withdrawn'"),
            self::rows("status = 'pending' AND expires_at > NOW()"),
        ]);
        $seconds = [];
        $r = $this->select("SELECT TIMESTAMPDIFF(SECOND, created_at, resolved_at) AS s FROM `{$p}beltline_request` WHERE status = 'confirmed' AND resolved_at IS NOT NULL");
        while ($r->next()) {
            $seconds[] = (int)$r->s;
        }
        $median = self::DurationQuantile($seconds, 0.5);
        $inDays = $median !== null && $median >= 2 * 86400;
        return [
            'kpis' => [
                self::kpi('Requests sent', $sent, null, null, 'requests to add a peer or an associate'),
                self::kpi('Players sending requests', $senders, $this->activePlayers(), $this->pctOfPlayers($senders), 'distinct players who asked'),
                self::kpi('Confirmed', $confirmed, $sent, self::share($confirmed, $sent), 'the other person agreed, so it is on their record', null, null, 'of requests'),
                self::kpi('Declined', $declined, $sent, self::share($declined, $sent), 'the other person said no', null, null, 'of requests'),
                self::kpi('Expired unanswered', $expired, $sent, self::share($expired, $sent), 'no answer in ' . (int)Beltline::EXPIRY_DAYS . ' days', null, null, 'of requests'),
                self::kpi('Typical time to confirm', $median === null ? '—' : round($median / ($inDays ? 86400 : 3600), 1), null, null, 'the median, from sending to confirming', null, null, null, $median === null ? null : ($inDays ? ' days' : ' hours'), 1),
            ],
            'charts' => [[
                'id'         => 'rfu-beltline-status',
                'type'       => 'pie',
                'title'      => 'What became of beltline requests',
                'categories' => ['Confirmed', 'Waiting', 'Declined', 'Expired', 'Withdrawn'],
                'data'       => [$confirmed, $waiting, $declined, $expired, $withdrawn],
            ]],
        ];
    }

    /** Every association on record, however it was entered; the request card has what players added themselves. */
    private function cardBeltlineRelationships(): array
    {
        $p = DB_PREFIX;
        $type = Award::sqlProtegePeerage();
        $ranks = "'" . implode("','", Award::ProtegePeerages()) . "'";
        $byName = "LOWER(name) LIKE '%woman%at%arms%'";
        // The shared predicate reads three tables per award, so first drop the awards that
        // could not pass it whatever those tables say: nearly all of them.
        $possible = "(ma.alias_award_id IS NOT NULL OR ma.custom_name <> ''
              OR ma.award_id IN (SELECT award_id FROM `{$p}award` WHERE peerage IN ({$ranks}) OR {$byName})
              OR ma.kingdomaward_id IN (SELECT kingdomaward_id FROM `{$p}kingdomaward` WHERE {$byName}))";
        $counts = array_column($this->breakdown(
            "SELECT {$type} AS k, COUNT(*) AS c
             FROM `{$p}awards` ma
             JOIN `{$p}award` a ON a.award_id = ma.award_id
             LEFT JOIN `{$p}award` alias ON alias.award_id = ma.alias_award_id
             LEFT JOIN `{$p}kingdomaward` ka ON ka.kingdomaward_id = ma.kingdomaward_id
             WHERE (ma.revoked = 0 OR ma.revoked IS NULL) AND ma.given_by_id > 0 AND {$possible} AND " . Award::sqlProtegePredicate() . '
             GROUP BY k'
        ), 'c', 'k');
        $kpis = [];
        $types = [];
        foreach (Award::ProtegePeerageLabels() as $peerage => $label) {
            $n = $counts[$peerage] ?? 0;
            $kpis[] = self::kpi($label['many'], $n, null, null, 'associations on record that name the sponsor and have not been revoked');
            $types[] = ['k' => $label['many'], 'c' => $n];
        }
        return ['kpis' => $kpis, 'charts' => [self::chart('rfu-beltline-types', 'column', 'Associations on record', $types, 'Associations')]];
    }

    private function cardRecruitmentSource(): array
    {
        $p = DB_PREFIX;
        $bySource = array_column($this->breakdown(
            "SELECT recruitment_source AS k, COUNT(*) AS c FROM `{$p}mundane` WHERE recruitment_source <> '' GROUP BY recruitment_source"
        ), 'c', 'k');
        arsort($bySource);
        $sources = [];
        foreach ($bySource as $code => $n) {
            $sources[] = ['k' => RecruitmentSource::CODES[$code] ?? 'Other', 'c' => $n];
        }
        $answered = array_sum($bySource);
        $family = $bySource['friend_family'] ?? 0;

        // Nobody could answer before the release, so new players are counted from it, or
        // over the last 90 days once it is older than that.
        $since = max(self::HYDRA_II_DATE, date('Y-m-d', strtotime('-90 days')));
        [$new, $newAnswered] = $this->tally(
            "(SELECT DISTINCT mundane_id FROM `{$p}attendance` WHERE `date` >= '{$since}' AND mundane_id > 0) recent
             JOIN `{$p}mundane` m ON m.mundane_id = recent.mundane_id
             WHERE NOT EXISTS (SELECT 1 FROM `{$p}attendance` a WHERE a.mundane_id = recent.mundane_id AND a.`date` < '{$since}')",
            [self::rows(), self::rows("m.recruitment_source <> ''")]
        );
        return [
            'kpis' => [
                self::kpi('Players with an answer', $answered, null, null, 'players with a How did you find us? answer on file'),
                self::kpi('New players who answered', $newAnswered, $new, self::share($newAnswered, $new), 'first sign-in since ' . self::niceDate($since), null, null, 'of new players'),
                self::kpi('Came through friends or family', $family, $answered, self::share($family, $answered), 'answered Friend/family', null, null, 'of answers'),
            ],
            'charts' => [self::chart('rfu-recruitment', 'bar', 'How players found Amtgard', $sources, 'Players')],
        ];
    }

    private function cardEventSharing(): array
    {
        $p = DB_PREFIX;
        $from = "`{$p}event_kingdom_share` s JOIN `{$p}event` e ON e.event_id = s.event_id JOIN `{$p}kingdom` k ON k.kingdom_id = s.kingdom_id AND k.active = 'Active'";
        [$shares, $events, $showing, $hosts] = $this->tally($from, [
            self::rows(),
            self::distinct('s.event_id'),
            self::distinct('s.kingdom_id'),
            self::distinct('e.kingdom_id', 'e.kingdom_id > 0'),
        ]);
        return [
            'kpis' => [
                self::kpi('Events shared', $events, null, null, 'events shown on another Kingdom\'s page'),
                self::kpi('Listings on other Kingdoms', $shares, null, null, 'one event shown by three Kingdoms counts three times'),
                self::kpi('Kingdoms showing a shared event', $showing, $this->activeKingdoms(), $this->pctOfKingdoms($showing), 'Kingdoms with another Kingdom\'s event on their page', null, null, 'of active Kingdoms'),
                self::kpi('Kingdoms whose events are shared', $hosts, $this->activeKingdoms(), $this->pctOfKingdoms(min($hosts, $this->activeKingdoms())), 'Kingdoms hosting an event another Kingdom shows', null, null, 'of active Kingdoms'),
            ],
            'links' => [$this->kingdomTile(
                'Kingdoms showing shared events',
                "SELECT k.kingdom_id, k.name, COUNT(*) AS c FROM {$from} GROUP BY k.kingdom_id, k.name ORDER BY c DESC, k.name ASC",
                'event',
                'events'
            )],
        ];
    }

    /** Counts of people only. Nobody's measurements, sizes or preferences are read here. */
    private function cardRegaliaPreferences(): array
    {
        $p = DB_PREFIX;
        [$players, $measured] = $this->tally("`{$p}regalia_value`", [
            self::distinct('mundane_id'),
            self::distinct('mundane_id', 'length_cm IS NOT NULL'),
        ]);
        [$choosing, $makers] = $this->tally("`{$p}regalia_maker`", [self::distinct('mundane_id'), self::distinct('maker_id')]);
        [$coordinators, $kingdoms] = $this->tally(
            "`{$p}regalia_coordinator` rc JOIN `{$p}kingdom` k ON k.kingdom_id = rc.kingdom_id AND k.active = 'Active'",
            [self::distinct('rc.mundane_id'), self::distinct('rc.kingdom_id')]
        );
        return [
            'kpis' => [
                self::kpi('Players with regalia preferences', $players, $this->activePlayers(), $this->pctOfPlayers($players), 'players who saved at least one measurement or preference'),
                self::kpi('Players with a measurement saved', $measured, $players, self::share($measured, $players), 'at least one size on file; the sizes themselves are never read here', null, null, 'of players with preferences'),
                self::kpi('Players who named a maker', $choosing, $players, self::share(min($choosing, $players), $players), 'players who let a maker of their choice see their preferences', null, null, 'of players with preferences'),
                self::kpi('Makers named', $makers, null, null, 'distinct people players named as their maker'),
                self::kpi('Regalia coordinators', $coordinators, null, null, 'people appointed by a Kingdom'),
                self::kpi('Kingdoms with a coordinator', $kingdoms, $this->activeKingdoms(), $this->pctOfKingdoms($kingdoms), 'active Kingdoms that appointed at least one', null, null, 'of active Kingdoms'),
            ],
        ];
    }

    private function cardRegaliaCourt(): array
    {
        $p = DB_PREFIX;
        $status = fn ($value) => self::rows('i.status = ' . (int)$value);
        [$pieces, $lines, $credited, $pending, $assigned, $working, $done, $notNeeded] = $this->tally(
            "`{$p}court_regalia_item` i JOIN `{$p}court_award` ca ON ca.court_award_id = i.court_award_id WHERE ca.status <> 'cancelled'",
            [
                self::rows(),
                self::distinct('i.court_award_id'),
                self::rows('i.maker_id > 0'),
                $status(Court::REGALIA_PENDING),
                $status(Court::REGALIA_ASSIGNED),
                $status(Court::REGALIA_IN_PROGRESS),
                $status(Court::REGALIA_COMPLETE),
                $status(Court::REGALIA_NOT_NEEDED),
            ]
        );
        [$jobs, $people, $open] = $this->tally("`{$p}regalia_assignment`", [
            self::rows(),
            self::distinct('maker_id'),
            self::rows('ended_at IS NULL AND expires_at > NOW()'),
        ]);
        $needed = $pieces - $notNeeded;
        // Skipped awards are left out of the pieces above, so they are left out here too.
        $awards = $this->scalar(
            "SELECT COUNT(*) AS c FROM `{$p}court_award` ca JOIN `{$p}court` c ON c.court_id = ca.court_id WHERE ca.status <> 'cancelled'"
        );
        return [
            'kpis' => [
                self::kpi('Pieces tracked', $pieces, null, null, 'pieces of regalia listed on court awards, leaving out skipped awards'),
                self::kpi('Court awards with pieces', $lines, $awards, self::share($lines, $awards), 'awards with at least one piece listed, leaving out skipped awards', null, null, 'of court awards not skipped'),
                self::kpi('Pieces finished', $done, $needed, self::share($done, $needed), 'marked Complete', null, null, 'of pieces needed'),
                self::kpi('Pieces with a maker', $credited, $pieces, self::share($credited, $pieces), 'someone is named as making it', null, null, 'of pieces'),
                self::kpi('Assignments made', $jobs, null, null, 'times a maker was asked to make something, at court or not'),
                self::kpi('Makers with an assignment', $people, null, null, $open . ' assignments open now'),
            ],
            'charts' => [[
                'id'         => 'rfu-regalia-pieces',
                'type'       => 'column',
                'title'      => 'Court regalia by status',
                'categories' => ['Pending', 'Assigned', 'In progress', 'Complete', 'Not needed'],
                'series'     => [['name' => 'Pieces', 'data' => [$pending, $assigned, $working, $done, $notNeeded]]],
            ]],
        ];
    }

    private function cardEventSiteMaps(): array
    {
        $p = DB_PREFIX;
        $maps = $this->scalar("SELECT COUNT(*) AS c FROM `{$p}event_sitemap`");
        [$markers, $marked] = $this->tally("`{$p}event_sitemap_poi`", [self::rows(), self::distinct('event_calendardetail_id')]);
        return [
            'kpis' => [
                self::kpi('Events with a site map', $maps, null, null, 'event dates with a map uploaded'),
                self::kpi('Maps with markers', $marked, $maps, self::share($marked, $maps), 'maps where someone placed at least one marker', null, null, 'of site maps'),
                self::kpi('Markers per map', $marked > 0 ? round($markers / $marked, 1) : 0, null, null, 'average over maps with any', null, null, null, null, 1),
            ],
            'links' => [$this->eventLinkTile('Example Events with a Site Map', 'event_sitemap')],
        ];
    }

    // ================================================================
    // Earlier releases
    // ================================================================

    private function cardQualAdoption(): array
    {
        $p = DB_PREFIX;

        [$qualReeveKingdoms, $qualCorporaKingdoms, $qualEitherKingdoms] = $this->tally("`{$p}configuration` cfg JOIN `{$p}kingdom` k ON k.kingdom_id = cfg.id AND k.active = 'Active'", array(
            // --- qualification test adoption -------------------------------------
            // The on/off switches live in ork_configuration rows, not a kingdom column,
            // and the value is JSON round-tripped: the stored literal is '"1"' / '"0"'
            // (a JSON-encoded string, quotes included), so compare against '"1"'. Each
            // count joins ork_kingdom so the numerator can never exceed the active-
            // kingdom denominator if a kingdom retires while its config row lingers.
            self::rows("cfg.type = 'Kingdom' AND cfg.`key` = 'QualTestReeveEnabled' AND cfg.value = '\"1\"'"),
            self::rows("cfg.type = 'Kingdom' AND cfg.`key` = 'QualTestCorporaEnabled' AND cfg.value = '\"1\"'"),
            self::distinct('cfg.id', "cfg.type = 'Kingdom' AND cfg.`key` IN ('QualTestReeveEnabled', 'QualTestCorporaEnabled') AND cfg.value = '\"1\"'"),
        ));
        // "Takeable" is the honest companion to "enabled": a kingdom can flip the
        // switch on and still have nothing a player could sit. It counts only where
        // the test is enabled AND a published version exists AND that version holds
        // at least as many ACTIVE questions as the kingdom's configured
        // question_count. The app serves config defaults in-memory without writing
        // an ork_qual_config row, so a missing row means the default of 10.
        $qualTakeableKingdoms = $this->scalar(
            "SELECT COUNT(DISTINCT k.kingdom_id) AS c
               FROM `{$p}kingdom` k
               JOIN `{$p}configuration` cfg
                 ON cfg.type = 'Kingdom' AND cfg.id = k.kingdom_id AND cfg.value = '\"1\"'
                AND cfg.`key` IN ('QualTestReeveEnabled', 'QualTestCorporaEnabled')
               JOIN `{$p}qual_question_set` qs
                 ON qs.kingdom_id = k.kingdom_id AND qs.status = 'published'
                AND qs.test_type = CASE cfg.`key`
                                       WHEN 'QualTestReeveEnabled' THEN 'reeve'
                                       ELSE 'corpora'
                                   END
               LEFT JOIN `{$p}qual_config` qc
                 ON qc.kingdom_id = k.kingdom_id AND qc.test_type = qs.test_type
              WHERE k.active = 'Active'
                AND (
                      SELECT COUNT(*) FROM `{$p}qual_set_question` sq
                      JOIN `{$p}qual_question` q
                        ON q.qual_question_id = sq.qual_question_id AND q.status = 'active'
                      WHERE sq.qual_question_set_id = qs.qual_question_set_id
                    ) >= COALESCE(qc.question_count, 10)"
        );
        $qualAdoptChart = array(
            'id'         => 'rfu-qual-adoption',
            'type'       => 'bar',
            'title'      => 'Kingdoms with each test enabled',
            'categories' => array("Reeve's Test", 'Corpora Test'),
            'series'     => array(
                array('name' => 'Enabled kingdoms', 'data' => array($qualReeveKingdoms, $qualCorporaKingdoms)),
            ),
        );
        return array(
            'kpis' => array(
                self::kpi("Kingdoms with the Reeve's Test enabled", $qualReeveKingdoms, $this->activeKingdoms(), $this->pctOfKingdoms($qualReeveKingdoms), "active kingdoms with QualTestReeveEnabled turned on", null, null, 'of active kingdoms'),
                self::kpi('Kingdoms with the Corpora Test enabled', $qualCorporaKingdoms, $this->activeKingdoms(), $this->pctOfKingdoms($qualCorporaKingdoms), 'active kingdoms with QualTestCorporaEnabled turned on', null, null, 'of active kingdoms'),
                self::kpi('Kingdoms with either test enabled', $qualEitherKingdoms, $this->activeKingdoms(), $this->pctOfKingdoms($qualEitherKingdoms), 'active kingdoms running at least one of the two tests', null, null, 'of active kingdoms'),
                self::kpi('Kingdoms with a takeable test', $qualTakeableKingdoms, $this->activeKingdoms(), $this->pctOfKingdoms($qualTakeableKingdoms), 'enabled AND a published version with enough active questions — players can actually sit it', null, null, 'of active kingdoms'),
            ),
            'charts' => array($qualAdoptChart),
            'links' => array(
                $this->qualKingdomTile("Kingdoms with the Reeve's Test enabled", 'QualTestReeveEnabled'),
                $this->qualKingdomTile('Kingdoms with the Corpora Test enabled', 'QualTestCorporaEnabled'),
            ),
        );
    }

    private function cardQualBank(): array
    {
        $p = DB_PREFIX;

        [$qualQuestions, $qualQActive, $qualQArchived, $qualImported] = $this->tally("`{$p}qual_question`", array(
            // --- question banks & versions ---------------------------------------
            self::rows(),
            self::rows("status = 'active'"),
            self::rows("status = 'archived'"),
            self::rows("source_question_id IS NOT NULL"),
        ));
        // The pool others can actually import from. Mirrors the joins in
        // QualTest::getLibraryQuestions() so the tile and the library agree:
        // sharing turned on AND the question sits in a PUBLISHED set (a draft
        // must never leak) AND it is active. Reeve-only, because the library
        // itself is — Corpora questions are never shared. This is the global
        // pool; no single kingdom sees all of it, since the library excludes
        // your own kingdom and dedups against what you already hold.
        $qualShared    = $this->scalar(
            "SELECT COUNT(DISTINCT q.qual_question_id) AS c
               FROM `{$p}qual_question` q
               JOIN `{$p}qual_config` c
                 ON c.kingdom_id = q.kingdom_id AND c.test_type = 'reeve' AND c.share_questions = 1
               JOIN `{$p}qual_set_question` sq ON sq.qual_question_id = q.qual_question_id
               JOIN `{$p}qual_question_set` s
                 ON s.qual_question_set_id = sq.qual_question_set_id
                AND s.kingdom_id = q.kingdom_id AND s.test_type = 'reeve' AND s.status = 'published'
              WHERE q.test_type = 'reeve' AND q.status = 'active'"
        );
        [$qualSets, $qualSetsLive] = $this->tally("`{$p}qual_question_set`", array(
            self::rows(),
            self::rows("status = 'published'"),
        ));
        $qualFlagged   = $this->scalar("SELECT COUNT(DISTINCT qual_question_id) AS c FROM `{$p}qual_report`");
        $qualSetBreak  = $this->breakdown(
            "SELECT CASE status
                        WHEN 'draft'     THEN 'Draft'
                        WHEN 'published' THEN 'Published'
                        ELSE 'Retired'
                    END AS k, COUNT(*) AS c
               FROM `{$p}qual_question_set`
              GROUP BY k ORDER BY c DESC, k ASC"
        );
        $qualFlagBreak = $this->breakdown(
            "SELECT CASE reason
                        WHEN 'wording'  THEN 'Unclear wording'
                        WHEN 'correct'  THEN 'Incorrect answer'
                        WHEN 'outdated' THEN 'Outdated'
                        ELSE 'Other'
                    END AS k, COUNT(*) AS c
               FROM `{$p}qual_report`
              GROUP BY k ORDER BY c DESC, k ASC"
        );
        return array(
            'kpis' => array(
                self::kpi('Questions created', $qualQuestions, null, null, 'rows in qual question'),
                self::kpi('Active questions', $qualQActive, null, null, 'questions available to be drawn into a test'),
                self::kpi('Archived questions', $qualQArchived, null, null, 'questions retired from the bank'),
                self::kpi('Available in the shared library', $qualShared, null, null, "active Reeve's-test questions offered by kingdoms that both share AND have a published version — the pool others can import from (Corpora questions are never shared)"),
                self::kpi('Imported from the shared library', $qualImported, null, null, 'questions copied from another kingdom rather than written locally'),
                self::kpi('Test versions created', $qualSets, null, null, 'rows in qual question set'),
                self::kpi('Published (live) versions', $qualSetsLive, null, null, "versions with status 'published' — one per kingdom and test type"),
                self::kpi('Questions flagged', $qualFlagged, null, null, 'distinct questions with an OPEN flag — flags are deleted once a manager resolves them, so this is not a lifetime total'),
            ),
            'charts' => array(
                self::chart('rfu-qual-sets', 'bar', 'Test versions by status', $qualSetBreak, 'Versions'),
                self::chart('rfu-qual-flags', 'bar', 'Open question flags by reason', $qualFlagBreak, 'Flags'),
            ),
        );
    }

    private function cardQualSharing(): array
    {
        $p = DB_PREFIX;

        // --- shared question library opt-in -----------------------------------
        // Opting in is ork_qual_config.share_questions = 1 on the kingdom's REEVE
        // row (sharing is Reeve-only). No saved row means NOT opted in — the same
        // rule QualTest::getConfig() and getLibraryQuestions() apply. One pass
        // over the active kingdoms feeds the KPIs, the pie and both lists, so the
        // counts and the lists can never disagree.
        $shareRows = $this->qualSharingKingdoms();
        $shareIn = array();
        $shareOut = array();
        $shareContributing = 0;
        $shareOutNoReeve = 0;
        foreach ($shareRows as $row) {
            if ($row['shares']) {
                if ($row['shared_q'] > 0) {
                    $shareContributing++;
                }
                $shareIn[] = array(
                    'label' => $row['name'],
                    'route' => 'Kingdom/index/' . $row['kingdom_id'],
                    'sub'   => ($row['shared_q'] > 0)
                        ? number_format($row['shared_q']) . ' question' . ($row['shared_q'] === 1 ? '' : 's') . ' in the library'
                        : 'No published questions shared yet',
                );
            } else {
                if (!$row['reeve_on']) {
                    $shareOutNoReeve++;
                }
                $shareOut[] = array(
                    'label' => $row['name'],
                    'route' => 'Kingdom/index/' . $row['kingdom_id'],
                    'sub'   => $row['reeve_on'] ? "Reeve's Test enabled" : "Reeve's Test off",
                );
            }
        }
        $shareInCount  = count($shareIn);
        $shareOutCount = count($shareOut);
        // The pie splits opted-out kingdoms by whether they run the Reeve's Test
        // at all, so "declined to share" reads apart from "nothing to share".
        // Opting in takes precedence: a kingdom that opted in with its Reeve's
        // Test switched off still has library access, so it stays "opted in" and
        // the pie agrees with the KPI.
        return array(
            'kpis' => array(
                self::kpi('Kingdoms opted in', $shareInCount, $this->activeKingdoms(), $this->pctOfKingdoms($shareInCount), "active kingdoms with sharing turned on in their Reeve's Test settings", null, null, 'of active kingdoms'),
                self::kpi('Kingdoms opted out', $shareOutCount, $this->activeKingdoms(), $this->pctOfKingdoms($shareOutCount), 'active kingdoms that have not opted in — never saving test settings counts as opted out', null, null, 'of active kingdoms'),
                self::kpi('Opted in and contributing', $shareContributing, $this->activeKingdoms(), $this->pctOfKingdoms($shareContributing), 'opted in AND at least one active question in a published version — actually adding to the library', null, null, 'of active kingdoms'),
            ),
            'charts' => array(
                array(
                    'id'         => 'rfu-qual-sharing',
                    'type'       => 'pie',
                    'title'      => 'Active kingdoms: library sharing',
                    'categories' => array('Kingdoms opted in', 'Kingdoms opted out', "Kingdoms without the Reeve's Test enabled"),
                    'data'       => array($shareInCount, $shareOutCount - $shareOutNoReeve, $shareOutNoReeve),
                ),
            ),
            'links' => array(
                self::linkTile('Opted in to sharing', $shareIn),
                self::linkTile('Opted out of sharing', $shareOut),
            ),
        );
    }

    private function cardQualTaking(): array
    {
        $p = DB_PREFIX;

        [$qualAttempts, $qualAttemptsReeve, $qualAttemptsCorpora, $qualPassed, $qualPassedReeve, $qualPassedCorpora, $qualTakers] = $this->tally("`{$p}qual_attempt`", array(
            // --- taking the test --------------------------------------------------
            // ork_qual_attempt logs EVERY submission, pass or fail, so pass rate is
            // per attempt (SUM(passed)/COUNT(*)). ork_qual_result is pass-only current
            // standing (one row per player+kingdom+type) and must not be used for it.
            self::rows(),
            self::rows("test_type = 'reeve'"),
            self::rows("test_type = 'corpora'"),
            self::rows("passed = 1"),
            self::rows("passed = 1 AND test_type = 'reeve'"),
            self::rows("passed = 1 AND test_type = 'corpora'"),
            self::distinct('player_id'),
        ));
        $qualCurrent         = $this->scalar("SELECT COUNT(*) AS c FROM `{$p}qual_result` WHERE expires_at > NOW()");
        $qualRate        = ($qualAttempts > 0) ? round(100.0 * $qualPassed / $qualAttempts, 1) : null;
        $qualRateReeve   = ($qualAttemptsReeve > 0) ? round(100.0 * $qualPassedReeve / $qualAttemptsReeve, 1) : null;
        $qualRateCorpora = ($qualAttemptsCorpora > 0) ? round(100.0 * $qualPassedCorpora / $qualAttemptsCorpora, 1) : null;
        $qualOutcomeChart = array(
            'id'         => 'rfu-qual-outcomes',
            'type'       => 'column',
            'title'      => 'Attempts by test type: passed vs failed',
            'categories' => array("Reeve's Test", 'Corpora Test'),
            'series'     => array(
                array('name' => 'Passed', 'data' => array($qualPassedReeve, $qualPassedCorpora)),
                array('name' => 'Failed', 'data' => array($qualAttemptsReeve - $qualPassedReeve, $qualAttemptsCorpora - $qualPassedCorpora)),
            ),
        );
        return array(
            'kpis' => array(
                self::kpi('Tests taken', $qualAttempts, null, null, 'total submissions logged, pass or fail'),
                self::kpi("Reeve's Test attempts", $qualAttemptsReeve, null, null, "submissions of the Reeve's Test"),
                self::kpi('Corpora Test attempts', $qualAttemptsCorpora, null, null, 'submissions of the Corpora Test'),
                self::kpi('Pass rate', $qualRate, null, null, 'share of all attempts that passed — retakes count as separate attempts', null, null, null, '%', 1),
                self::kpi("Reeve's Test pass rate", $qualRateReeve, null, null, "share of Reeve's Test attempts that passed — retakes count separately", null, null, null, '%', 1),
                self::kpi('Corpora Test pass rate', $qualRateCorpora, null, null, 'share of Corpora Test attempts that passed — retakes count separately', null, null, null, '%', 1),
                self::kpi('Players who have taken a test', $qualTakers, null, null, 'distinct players with at least one attempt'),
                self::kpi('Players currently qualified', $qualCurrent, null, null, 'standing qualifications that have not yet expired'),
            ),
            'charts' => array($qualOutcomeChart),
        );
    }

    private function cardMultiSessions(): array
    {
        $p = DB_PREFIX;

        [$sessActive, $sessPlayers] = $this->tally("`{$p}session`", array(
            // ork_session holds one row per live session and the login path prunes
            // to three per player, so "current" counts read the table directly.
            // user_agent stores a self-identified client label (Authorize `Client`
            // field / X-ORK-Client header) when one was sent, else the browser UA.
            self::rows("expires > NOW()"),
            self::distinct('mundane_id', "expires > NOW()"),
        ));
        // The cap lives in one place; every threshold and label below derives
        // from it so raising it again cannot leave this report counting the
        // old number.
        $sessCap = (int)Authorization::MAX_SESSIONS_PER_USER;
        $sessMulti2 = $this->scalar(
            "SELECT COUNT(*) AS c FROM (
                SELECT mundane_id FROM `{$p}session` WHERE expires > NOW()
                 GROUP BY mundane_id HAVING COUNT(*) >= 2 AND COUNT(*) < {$sessCap}) m"
        );
        // At the cap: one more login silently evicts their oldest session. A
        // persistently large number here is the signal the cap is too tight.
        $sessAtCap = $this->scalar(
            "SELECT COUNT(*) AS c FROM (
                SELECT mundane_id FROM `{$p}session` WHERE expires > NOW()
                 GROUP BY mundane_id HAVING COUNT(*) >= {$sessCap}) m"
        );
        // Accumulating sign-in counts come from ork_signin_tally (anonymous
        // per-day/per-client counters bumped in CreateSession) — ork_session
        // itself can't provide them, since logout / Log Out Everywhere / the
        // session cap all DELETE rows.
        $signins7 = $this->scalar(
            "SELECT COALESCE(SUM(signins),0) AS c FROM `{$p}signin_tally`
              WHERE day >= DATE_SUB(CURDATE(), INTERVAL 7 DAY)"
        );
        $signins30 = $this->scalar(
            "SELECT COALESCE(SUM(signins),0) AS c FROM `{$p}signin_tally`
              WHERE day >= DATE_SUB(CURDATE(), INTERVAL 30 DAY)"
        );
        $signinDayBreak = $this->breakdown(
            "SELECT DATE_FORMAT(day, '%b %e') AS k, SUM(signins) AS c
               FROM `{$p}signin_tally`
              WHERE day >= DATE_SUB(CURDATE(), INTERVAL 30 DAY)
              GROUP BY day ORDER BY day ASC"
        );
        $signinClientBreak = $this->breakdown(
            "SELECT client AS k, SUM(signins) AS c
               FROM `{$p}signin_tally`
              WHERE day >= DATE_SUB(CURDATE(), INTERVAL 30 DAY)
              GROUP BY client ORDER BY c DESC LIMIT 14"
        );
        // Client breakdown is labeled in PHP so the buckets match the session
        // list in the account menu (nav_session_client_label in the theme).
        $sessClientCounts = array();
        $r = $this->select("SELECT user_agent FROM `{$p}session` WHERE expires > NOW()");
        while ($r->next()) {
            $label = ork_session_client_label($r->user_agent);
            $sessClientCounts[$label] = ($sessClientCounts[$label] ?? 0) + 1;
        }
        arsort($sessClientCounts);
        // Self-identified API clients always keep their own bar, however small —
        // this chart doubles as the adoption tracker for the Client field.
        // Prefix match: mORK labels carry a platform ("mORK on iOS").
        $isApiClient = function ($label) {
            return strncasecmp($label, 'jsork', 5) === 0 || strncasecmp($label, 'mORK', 4) === 0;
        };
        $sessClientBreak = array();
        foreach ($sessClientCounts as $label => $count) {
            if (count($sessClientBreak) >= 14 && !$isApiClient($label)) {
                $sessClientBreak['Other'] = ($sessClientBreak['Other'] ?? 0) + $count;
                continue;
            }
            $sessClientBreak[$label] = $count;
        }
        $sessClientRows = array();
        foreach ($sessClientBreak as $label => $count) {
            $sessClientRows[] = array('k' => $label, 'c' => $count);
        }

        return array(
            'kpis' => array(
                self::kpi('Signed-in players right now', $sessPlayers, null, null, 'distinct players with at least one unexpired session'),
                self::kpi('Active sessions', $sessActive, null, null, 'unexpired sessions — at most ' . $sessCap . ' per player'),
                self::kpi('Players with 2+ sessions', $sessMulti2 + $sessAtCap, $sessPlayers, $sessPlayers > 0 ? round((($sessMulti2 + $sessAtCap) / $sessPlayers) * 100, 1) : null, $sessMulti2 . ' on 2–' . ($sessCap - 1) . ' sessions, ' . $sessAtCap . ' at the ' . $sessCap . '-session cap (their next sign-in evicts their oldest session — if the capped share stays high, the cap may be too tight)', null, null, 'of signed-in players'),
                self::kpi('Sign-ins (7 days)', $signins7, null, null, 'sessions created in the last 7 days — anonymous daily tally, no player attribution'),
                self::kpi('Sign-ins (30 days)', $signins30, null, null, 'sessions created in the last 30 days — anonymous daily tally, no player attribution'),
            ),
            'charts' => array(
                self::chart('rfu-sessions-client', 'bar', 'Active sessions by client', $sessClientRows, 'Sessions'),
                self::chart('rfu-signins-day', 'bar', 'Sign-ins per day (last 30 days, all clients)', $signinDayBreak, 'Sign-ins'),
                self::chart('rfu-signins-client', 'bar', 'Sign-ins by client (last 30 days)', $signinClientBreak, 'Sign-ins'),
            ),
        );
    }

    private function cardCourtPlanner(): array
    {
        $p = DB_PREFIX;

        // Every Crown table/column below is new this release, so these are pure
        // post-launch adoption counts. A before/after activity-impact pass is
        // deferred for the same reason as Rose: with ~0 days of "after" window
        // the comparison would be noise, not signal.
        //
        // ork_court has no creation timestamp (only `modified`), so nothing here
        // is windowed by when a court was made. The one time axis available is
        // court_date — the day the ceremony is held.
        // Share of an arbitrary base, for KPIs that are not player-scoped.

        [$courts, $courtsKingdom, $courtPlanners] = $this->tally("`{$p}court`", array(
            // --- Court Planner ----------------------------------------------------
            self::rows(),
            self::rows("park_id = 0"),
            self::distinct('created_by', "created_by > 0"),
        ));
        $courtsPark    = $courts - $courtsKingdom;
        // A park court carries its kingdom_id too, so this is "kingdoms where a
        // court has been planned at either level". Joined to active kingdoms so
        // the numerator can never exceed the denominator.
        $courtKingdoms = $this->scalar(
            "SELECT COUNT(DISTINCT c.kingdom_id) AS c
               FROM `{$p}court` c
               JOIN `{$p}kingdom` k ON k.kingdom_id = c.kingdom_id AND k.active = 'Active'"
        );
        $courtParks = $this->scalar(
            "SELECT COUNT(DISTINCT c.park_id) AS c
               FROM `{$p}court` c
               JOIN `{$p}park` pk ON pk.park_id = c.park_id AND pk.active = 'Active'
              WHERE c.park_id > 0"
        );
        [$courtAwards, $courtFromRec] = $this->tally("`{$p}court_award` ca JOIN `{$p}court` c ON c.court_id = ca.court_id", array(
            self::rows(),
            self::rows("ca.recommendations_id IS NOT NULL AND ca.recommendations_id > 0"),
        ));
        $courtAwardAvg = ($courts > 0) ? round($courtAwards / $courts, 1) : 0;
        $courtStatusBreak = $this->breakdown(
            "SELECT CASE status
                        WHEN 'draft'     THEN 'Planning (draft)'
                        WHEN 'published' THEN 'Published'
                        ELSE 'Complete'
                    END AS k, COUNT(*) AS c
               FROM `{$p}court`
              GROUP BY status ORDER BY FIELD(status, 'draft', 'published', 'complete')"
        );
        $courtMonthBreak = $this->breakdown(
            "SELECT DATE_FORMAT(MIN(court_date), '%b %Y') AS k, COUNT(*) AS c
               FROM `{$p}court`
              WHERE court_date IS NOT NULL
                AND court_date >= DATE_SUB(CURDATE(), INTERVAL 12 MONTH)
              GROUP BY DATE_FORMAT(court_date, '%Y-%m') ORDER BY MIN(court_date) ASC"
        );
        return array(
            'kpis' => array(
                self::kpi('Courts planned', $courts, null, null, $courtsKingdom . ' kingdom courts, ' . $courtsPark . ' park courts — every court created, whatever its status'),
                self::kpi('Kingdoms with a court planned', $courtKingdoms, $this->activeKingdoms(), $this->pctOfKingdoms($courtKingdoms), 'active kingdoms where at least one court has been planned, at kingdom or park level', null, null, 'of active kingdoms'),
                self::kpi('Parks with a court planned', $courtParks, $this->activeParks(), self::share($courtParks, $this->activeParks()), 'active parks with at least one park-level court', null, null, 'of active parks'),
                self::kpi('Officers planning courts', $courtPlanners, null, null, 'distinct players who have created a court'),
                self::kpi('Awards placed on a court', $courtAwards, null, null, 'award lines across every court, in any state'),
                self::kpi('Average awards per court', $courtAwardAvg, null, null, 'award lines ÷ courts planned', null, null, null, null, 1),
                self::kpi('Court awards drawn from a recommendation', $courtFromRec, $courtAwards, self::share($courtFromRec, $courtAwards), 'lines added from a pending recommendation rather than as a walk-on award or title', null, null, 'of court awards'),
            ),
            'charts' => array(
                self::chart('rfu-court-status', 'bar', 'Courts by status', $courtStatusBreak, 'Courts'),
                self::chart('rfu-court-month', 'column', 'Courts by court date (last 12 months and upcoming)', $courtMonthBreak, 'Courts'),
            ),
            'links' => array(
                $this->kingdomTile(
                    'Kingdoms with a court planned',
                    "SELECT k.kingdom_id, k.name, COUNT(*) AS c
                       FROM `{$p}court` c
                       JOIN `{$p}kingdom` k ON k.kingdom_id = c.kingdom_id AND k.active = 'Active'
                      GROUP BY k.kingdom_id, k.name ORDER BY k.name ASC",
                    'court',
                    'courts'
                ),
            ),
        );
    }

    private function cardCourtRun(): array
    {
        $p = DB_PREFIX;

        [$courtsComplete, $courtsPrinted, $courtsOverdue] = $this->tally("`{$p}court`", array(
            // --- Running & recording court ---------------------------------------
            // Granting at court only STAGES a line; nothing reaches the permanent
            // award record until the court is finalized. 'given' is therefore the
            // honest "awarded through a court" count, and 'staged' is reported
            // beside it rather than folded in.
            self::rows("status = 'complete'"),
            self::rows("last_printed_at IS NOT NULL"),
            self::rows("status = 'published' AND court_date IS NOT NULL AND court_date < CURDATE()"),
        ));
        [$awardsGiven, $awardsStaged, $awardsSkipped] = $this->tally("`{$p}court_award` ca JOIN `{$p}court` c ON c.court_id = ca.court_id", array(
            self::rows("ca.status = 'given'"),
            self::rows("ca.status = 'staged'"),
            self::rows("ca.status = 'cancelled'"),
        ));
        $recordReminders = $this->scalar(
            "SELECT COUNT(*) AS c FROM `{$p}notification` WHERE type = 'court_awaiting_record'"
        );
        $courtLineBreak = $this->breakdown(
            "SELECT CASE ca.status
                        WHEN 'planned'   THEN 'Planned'
                        WHEN 'announced' THEN 'Announced'
                        WHEN 'staged'    THEN 'Granted, awaiting finalize'
                        WHEN 'given'     THEN 'Given (on the record)'
                        ELSE 'Skipped'
                    END AS k, COUNT(*) AS c
               FROM `{$p}court_award` ca
               JOIN `{$p}court` c ON c.court_id = ca.court_id
              GROUP BY ca.status
              ORDER BY FIELD(ca.status, 'planned', 'announced', 'staged', 'given', 'cancelled')"
        );
        // Mode is chosen when a court is published, so drafts (which only carry
        // the column default) are left out.
        $courtModeBreak = $this->breakdown(
            "SELECT CASE mode WHEN 'plan' THEN 'Plan (record afterwards)' ELSE 'Run at Court (live)' END AS k,
                    COUNT(*) AS c
               FROM `{$p}court`
              WHERE status IN ('published', 'complete')
              GROUP BY mode ORDER BY c DESC"
        );
        $recentCourtRows = array();
        $r = $this->select(
            "SELECT court_id, name, court_date
               FROM `{$p}court`
              WHERE status = 'complete' AND name <> ''
              ORDER BY court_date DESC, court_id DESC LIMIT 5"
        );
        while ($r->next()) {
            $recentCourtRows[] = array(
                'label' => $r->name,
                'route' => 'Reports/court&CourtId=' . (int)$r->court_id,
                'sub'   => self::niceDate($r->court_date),
            );
        }
        return array(
            'kpis' => array(
                self::kpi('Courts completed', $courtsComplete, $this->courts(), self::share($courtsComplete, $this->courts()), 'finalized — every grant on them is on the permanent award record', null, null, 'of courts planned'),
                self::kpi('Awards granted through a court', $awardsGiven, null, null, 'court lines committed to a player\'s award record at Finalize; ' . $awardsStaged . ' more granted at court and awaiting Finalize'),
                self::kpi('Awards skipped at court', $awardsSkipped, $this->courtAwards(), self::share($awardsSkipped, $this->courtAwards()), 'planned lines marked skipped rather than given', null, null, 'of court awards'),
                self::kpi('Court packets printed', $courtsPrinted, $this->courts(), self::share($courtsPrinted, $this->courts()), 'courts whose Order of Court / Court Record / Prep Sheet packet has been printed at least once', null, null, 'of courts planned'),
                self::kpi('Published courts past their date', $courtsOverdue, null, null, 'published, dated before today and not yet completed — held but still waiting to be recorded'),
                self::kpi('Unrecorded-court reminders sent', $recordReminders, null, null, 'in-app nudges sent to a court\'s recorder when a published court has nothing recorded'),
            ),
            'charts' => array(
                self::chart('rfu-court-lines', 'bar', 'Court award lines by status', $courtLineBreak, 'Award lines'),
                self::chart('rfu-court-mode', 'pie', 'Published courts: run live vs record afterwards', $courtModeBreak),
            ),
            'links' => array(
                self::linkTile('Most recent completed courts (public Court Report)', $recentCourtRows),
            ),
        );
    }

    private function cardCourtArtisans(): array
    {
        $p = DB_PREFIX;

        [$scrollTracked, $scrollNotNeeded, $regaliaNotNeeded, $scrollDone, $regaliaTracked, $regaliaDone, $scrollMakers, $regaliaMakers] = $this->tally("`{$p}court_award`", array(
            // --- Scrolls, regalia & artisan credit --------------------------------
            // Tracking status: 0 Pending, 1 Assigned, 2 Complete, 3 Scrollery Print (scroll only),
            // 4 In Progress, 5 Not Needed. Tracked = any non-zero value; done = 2; in progress =
            // tracked minus done minus Not Needed (5, which needs no work).
            self::rows("scroll_status > 0"),
            self::rows("scroll_status = 5"),
            self::rows("regalia_status = 5"),
            self::rows("scroll_status = 2"),
            self::rows("regalia_status > 0"),
            self::rows("regalia_status = 2"),
            self::rows("scroll_maker_id > 0"),
            self::rows("regalia_maker_id > 0"),
        ));
        $artisanCredits = $this->scalar("SELECT COUNT(*) AS c FROM `{$p}court_award_artisan` WHERE mundane_id > 0");
        $artisanPeople  = $this->scalar(
            "SELECT COUNT(DISTINCT who) AS c FROM (
                    SELECT scroll_maker_id AS who FROM `{$p}court_award` WHERE scroll_maker_id > 0
                    UNION
                    SELECT regalia_maker_id FROM `{$p}court_award` WHERE regalia_maker_id > 0
                    UNION
                    SELECT mundane_id FROM `{$p}court_award_artisan` WHERE mundane_id > 0
                ) credited"
        );
        return array(
            'kpis' => array(
                self::kpi('Awards with scroll tracking', $scrollTracked, $this->courtAwards(), self::share($scrollTracked, $this->courtAwards()), $scrollDone . ' marked done, ' . ($scrollTracked - $scrollDone - $scrollNotNeeded) . ' in progress', null, null, 'of court awards'),
                self::kpi('Awards with regalia tracking', $regaliaTracked, $this->courtAwards(), self::share($regaliaTracked, $this->courtAwards()), $regaliaDone . ' marked done, ' . ($regaliaTracked - $regaliaDone - $regaliaNotNeeded) . ' in progress', null, null, 'of court awards'),
                self::kpi('Awards with a scroll maker credited', $scrollMakers, $this->courtAwards(), self::share($scrollMakers, $this->courtAwards()), 'court awards naming the scribe who made the scroll', null, null, 'of court awards'),
                self::kpi('Awards with a regalia maker credited', $regaliaMakers, $this->courtAwards(), self::share($regaliaMakers, $this->courtAwards()), 'court awards naming who made the belt, medallion or other regalia', null, null, 'of court awards'),
                self::kpi('Contributing artisan credits', $artisanCredits, null, null, 'additional "artisans to thank" entries beyond the scroll and regalia makers'),
                self::kpi('Artisans credited', $artisanPeople, $this->activePlayers(), $this->pctOfPlayers($artisanPeople), 'distinct players credited as a scroll maker, regalia maker or contributing artisan'),
            ),
            'charts' => array(
                array(
                    'id'         => 'rfu-court-tracking',
                    'type'       => 'column',
                    'title'      => 'Scroll and regalia readiness on tracked awards',
                    'categories' => array('In progress', 'Done', 'Not needed'),
                    'series'     => array(
                        array('name' => 'Scrolls', 'data' => array($scrollTracked - $scrollDone - $scrollNotNeeded, $scrollDone, $scrollNotNeeded)),
                        array('name' => 'Regalia', 'data' => array($regaliaTracked - $regaliaDone - $regaliaNotNeeded, $regaliaDone, $regaliaNotNeeded)),
                    ),
                ),
            ),
        );
    }

    private function cardRecsWorkflow(): array
    {
        $p = DB_PREFIX;

        [$recsPassed, $recsSnoozed, $recsSnoozers, $recsAnonymous] = $this->tally("`{$p}recommendations`", array(
            // --- Recommendations Manager workflow --------------------------------
            // All four counts are of OPEN recommendations (deleted_at IS NULL): a
            // recommendation that has since been granted or dismissed is resolved,
            // so its flags no longer describe anything an officer is working with.
            // The base is the same open-recommendation total the page header shows.
            self::rows("deleted_at IS NULL AND passed_to_local = 1"),
            // snoozed_by_id is the mark that an officer snoozed a recommendation; only
            // an explicit un-snooze clears it. A snooze stops hiding the recommendation
            // on its own once the throne it was taken against changes hands, and a
            // scope with a vacant throne stores no snoozed_monarch_id at all — so this
            // is "open recommendations an officer has snoozed", lapsed ones included.
            // A usage count, not a count of what is hidden right now.
            self::rows("deleted_at IS NULL AND snoozed_by_id > 0"),
            self::distinct('snoozed_by_id', "deleted_at IS NULL AND snoozed_by_id > 0"),
            self::rows("deleted_at IS NULL AND mask_giver = 1"),
        ));
        $recsPassedKingdoms = $this->scalar(
            "SELECT COUNT(DISTINCT m.kingdom_id) AS c
               FROM `{$p}recommendations` recs
               JOIN `{$p}mundane` m ON m.mundane_id = recs.mundane_id
               JOIN `{$p}kingdom` k ON k.kingdom_id = m.kingdom_id AND k.active = 'Active'
              WHERE recs.deleted_at IS NULL AND recs.passed_to_local = 1"
        );
        // Skipped court lines do not count: the recommendation is no longer
        // actually queued for a court.
        $recsOnCourt = $this->scalar(
            "SELECT COUNT(DISTINCT ca.recommendations_id) AS c
               FROM `{$p}court_award` ca
               JOIN `{$p}recommendations` recs
                 ON recs.recommendations_id = ca.recommendations_id AND recs.deleted_at IS NULL
              WHERE ca.status <> 'cancelled'"
        );
        $recsGrantedAtCourt = $this->scalar(
            "SELECT COUNT(*) AS c
               FROM `{$p}court_award` ca
               JOIN `{$p}court` c ON c.court_id = ca.court_id
              WHERE ca.status = 'given'
                AND ca.recommendations_id IS NOT NULL AND ca.recommendations_id > 0"
        );
        $recsPassedByKingdom = $this->breakdown(
            "SELECT k.name AS k, COUNT(*) AS c
               FROM `{$p}recommendations` recs
               JOIN `{$p}mundane` m ON m.mundane_id = recs.mundane_id
               JOIN `{$p}kingdom` k ON k.kingdom_id = m.kingdom_id
              WHERE recs.deleted_at IS NULL AND recs.passed_to_local = 1
              GROUP BY k.kingdom_id, k.name ORDER BY c DESC, k.name ASC LIMIT 10"
        );
        return array(
            'kpis' => array(
                self::kpi('Recommendations passed to a local park', $recsPassed, $this->openRecommendations(), self::share($recsPassed, $this->openRecommendations()), 'open recommendations a kingdom has approved and handed down for the recipient\'s park to give', null, null, 'of open recommendations'),
                self::kpi('Kingdoms passing recommendations down', $recsPassedKingdoms, $this->activeKingdoms(), $this->pctOfKingdoms($recsPassedKingdoms), 'active kingdoms with at least one open passed-down recommendation', null, null, 'of active kingdoms'),
                self::kpi('Recommendations snoozed', $recsSnoozed, $this->openRecommendations(), self::share($recsSnoozed, $this->openRecommendations()), 'open recommendations an officer has set aside until the next monarchy — includes snoozes that have since lapsed with a change of throne', null, null, 'of open recommendations'),
                self::kpi('Officers who have snoozed', $recsSnoozers, null, null, 'distinct officers behind those snoozes'),
                self::kpi('Recommendations on a court plan', $recsOnCourt, $this->openRecommendations(), self::share($recsOnCourt, $this->openRecommendations()), 'open recommendations currently queued on a court (skipped lines excluded)', null, null, 'of open recommendations'),
                self::kpi('Recommendations granted through a court', $recsGrantedAtCourt, $this->awardsGivenAtCourt(), self::share($recsGrantedAtCourt, $this->awardsGivenAtCourt()), 'finalized court awards that began as a recommendation', null, null, 'of awards granted through a court'),
                self::kpi('Anonymous recommendations', $recsAnonymous, $this->openRecommendations(), self::share($recsAnonymous, $this->openRecommendations()), 'open recommendations submitted with the recommender\'s name hidden', null, null, 'of open recommendations'),
            ),
            'charts' => array(
                array(
                    'id'         => 'rfu-recs-actions',
                    'type'       => 'bar',
                    'title'      => 'Open recommendations by workflow state',
                    'categories' => array('Passed to local park', 'Snoozed', 'On a court plan', 'Anonymous'),
                    'series'     => array(
                        array('name' => 'Recommendations', 'data' => array($recsPassed, $recsSnoozed, $recsOnCourt, $recsAnonymous)),
                    ),
                ),
                self::chart('rfu-recs-passed-kingdom', 'bar', 'Passed-down recommendations by kingdom (top 10)', $recsPassedByKingdom, 'Recommendations'),
            ),
            'links' => array(
                $this->kingdomTile(
                    'Kingdoms passing recommendations down',
                    "SELECT k.kingdom_id, k.name, COUNT(*) AS c
                       FROM `{$p}recommendations` recs
                       JOIN `{$p}mundane` m ON m.mundane_id = recs.mundane_id
                       JOIN `{$p}kingdom` k ON k.kingdom_id = m.kingdom_id AND k.active = 'Active'
                      WHERE recs.deleted_at IS NULL AND recs.passed_to_local = 1
                      GROUP BY k.kingdom_id, k.name ORDER BY k.name ASC",
                    'passed down',
                    'passed down'
                ),
            ),
        );
    }

    private function cardRecNotifications(): array
    {
        $p = DB_PREFIX;

        [$notifRecommender, $notifSeconder, $notifPlayers, $notifRead] = $this->tally("`{$p}notification`", array(
            // --- Grant notifications ---------------------------------------------
            // ork_notification is a general store, so every count is pinned to the
            // two types this release writes when a recommendation is granted.
            self::rows("type = 'rec_granted'"),
            self::rows("type = 'second_granted'"),
            self::distinct('mundane_id', "type IN ('rec_granted', 'second_granted')"),
            self::rows("type IN ('rec_granted', 'second_granted') AND read_at IS NOT NULL"),
        ));
        $notifSent = $notifRecommender + $notifSeconder;
        return array(
            'kpis' => array(
                self::kpi('Recommenders told their recommendation was granted', $notifRecommender, null, null, 'notifications to the player who wrote the recommendation'),
                self::kpi('Seconders told the recommendation was granted', $notifSeconder, null, null, 'notifications to players who seconded it'),
                self::kpi('Players notified', $notifPlayers, $this->activePlayers(), $this->pctOfPlayers($notifPlayers), 'distinct players who have received at least one grant notification'),
                self::kpi('Grant notifications read', $notifRead, $notifSent, self::share($notifRead, $notifSent), 'marked read by opening the Notifications card on the player\'s own profile', null, null, 'of grant notifications sent'),
            ),
            'charts' => array(
                array(
                    'id'         => 'rfu-rec-notif',
                    'type'       => 'pie',
                    'title'      => 'Grant notifications by recipient',
                    'categories' => array('Recommenders', 'Seconders'),
                    'data'       => array($notifRecommender, $notifSeconder),
                ),
            ),
        );
    }

    private function cardSurveysCreated(): array
    {
        $p = DB_PREFIX;

        // Every survey and bonus-credit table is new this release, so these are
        // pure post-launch adoption counts (no before/after impact pass).
        //
        // Privacy: respondents choose how much of their identity travels with
        // their answers (full / partial / anonymous). Everything here is an
        // org-wide aggregate COUNT — never a per-respondent or per-small-group
        // breakdown — and test responses (is_test = 1, preview runs by the
        // author) are excluded from every response metric.

        // Fill a date-keyed count map into a gap-free series so a quiet day or
        // week shows as 0 instead of silently vanishing from the trend chart.
        // $step is 'day' or 'week'; weeks start on Monday to match the SQL.
        // Run a "SELECT <Y-m-d> AS k, COUNT(*) AS c" query into a k => c map.

        [$svTotal, $svOpened, $svOpenNow, $svAuthors, $svEventAudience, $svNarrowed, $svSharing] = $this->tally("`{$p}survey`", array(
            // --- Surveys created ---------------------------------------------------
            self::rows(),
            self::rows("opened_at IS NOT NULL"),
            self::rows("status = 'open'"),
            self::distinct('created_by', "created_by > 0"),
            self::rows("audience_event_calendardetail_id IS NOT NULL AND audience_event_calendardetail_id > 0"),
            self::rows("audience_recent_months > 0 OR audience_min_tenure_months > 0 OR (audience_event_calendardetail_id IS NOT NULL AND audience_event_calendardetail_id > 0)"),
            self::rows("results_share <> 'none'"),
        ));
        $svKingdoms = $this->scalar(
            "SELECT COUNT(DISTINCT s.scope_id) AS c
               FROM `{$p}survey` s
               JOIN `{$p}kingdom` k ON k.kingdom_id = s.scope_id AND k.active = 'Active'
              WHERE s.scope_type = 'kingdom'"
        );
        $svParks = $this->scalar(
            "SELECT COUNT(DISTINCT s.scope_id) AS c
               FROM `{$p}survey` s
               JOIN `{$p}park` pk ON pk.park_id = s.scope_id AND pk.active = 'Active'
              WHERE s.scope_type = 'park'"
        );
        $svQuestions = $this->scalar(
            "SELECT COUNT(*) AS c FROM `{$p}survey_question` WHERE type NOT IN ('section', 'image')"
        );
        $svAvgQuestions = ($svTotal > 0) ? round($svQuestions / $svTotal, 1) : 0;
        $svCloned = $this->scalar("SELECT COUNT(*) AS c FROM `{$p}survey_activity` WHERE action = 'clone'");
        $svStatusBreak = $this->breakdown(
            "SELECT CASE status
                        WHEN 'draft'    THEN 'Draft'
                        WHEN 'open'     THEN 'Open'
                        WHEN 'closed'   THEN 'Closed'
                        ELSE 'Archived'
                    END AS k, COUNT(*) AS c
               FROM `{$p}survey`
              GROUP BY status ORDER BY FIELD(status, 'draft', 'open', 'closed', 'archived')"
        );
        $svScopeBreak = $this->breakdown(
            "SELECT CASE scope_type
                        WHEN 'ork'     THEN 'Amtgard-wide'
                        WHEN 'kingdom' THEN 'Kingdom'
                        ELSE 'Park'
                    END AS k, COUNT(*) AS c
               FROM `{$p}survey`
              GROUP BY scope_type ORDER BY FIELD(scope_type, 'ork', 'kingdom', 'park')"
        );
        $svWeekCounts = $this->dateCounts(
            "SELECT DATE_FORMAT(DATE_SUB(DATE(created_at), INTERVAL WEEKDAY(created_at) DAY), '%Y-%m-%d') AS k, COUNT(*) AS c
               FROM `{$p}survey`
              WHERE created_at >= DATE_SUB(CURDATE(), INTERVAL 12 WEEK)
              GROUP BY k"
        );
        $svTypeBreak = $this->breakdown(
            "SELECT CASE type
                        WHEN 'single'     THEN 'Single choice'
                        WHEN 'multi'      THEN 'Multiple choice'
                        WHEN 'dropdown'   THEN 'Dropdown'
                        WHEN 'yesno'      THEN 'Yes / No'
                        WHEN 'rating'     THEN 'Rating'
                        WHEN 'nps'        THEN 'Net Promoter'
                        WHEN 'matrix'     THEN 'Matrix'
                        WHEN 'ranking'    THEN 'Ranking'
                        WHEN 'pairwise'   THEN 'Pairwise ranking'
                        WHEN 'short_text' THEN 'Short text'
                        WHEN 'paragraph'  THEN 'Paragraph'
                        WHEN 'number'     THEN 'Number'
                        ELSE 'Date'
                    END AS k, COUNT(*) AS c
               FROM `{$p}survey_question`
              WHERE type NOT IN ('section', 'image')
              GROUP BY type ORDER BY c DESC, k ASC"
        );
        return array(
            'kpis' => array(
                self::kpi('Surveys created', $svTotal, null, null, 'every survey in the builder, whatever its status'),
                self::kpi('Surveys opened', $svOpened, $svTotal, self::share($svOpened, $svTotal), 'surveys opened to respondents at least once — the rest are still drafts', null, null, 'of surveys created'),
                self::kpi('Surveys open right now', $svOpenNow, null, null, 'status Open — currently accepting responses'),
                self::kpi('Survey authors', $svAuthors, null, null, 'distinct players who have created a survey'),
                self::kpi('Kingdoms with a kingdom survey', $svKingdoms, $this->activeKingdoms(), $this->pctOfKingdoms($svKingdoms), 'active kingdoms that have created a survey scoped to the kingdom', null, null, 'of active kingdoms'),
                self::kpi('Parks with a park survey', $svParks, $this->activeParks(), self::share($svParks, $this->activeParks()), 'active parks that have created a survey scoped to the park', null, null, 'of active parks'),
                self::kpi('Questions written', $svQuestions, null, null, 'answerable questions across all surveys — section headings and images are not counted'),
                self::kpi('Average questions per survey', $svAvgQuestions, null, null, 'answerable questions ÷ surveys created', null, null, null, null, 1),
                self::kpi('Surveys cloned', $svCloned, null, null, 'times a survey was cloned to run again or somewhere else — read from the activity log, so it includes clones whose survey was later deleted'),
                self::kpi('Surveys with a narrowed audience', $svNarrowed, $svTotal, self::share($svNarrowed, $svTotal), 'a recent-sign-in, minimum-tenure or event-attendance filter on top of the scope (the default "not retired" filter is not counted)', null, null, 'of surveys created'),
                self::kpi('Surveys aimed at an event', $svEventAudience, $svTotal, self::share($svEventAudience, $svTotal), 'audience limited to players who attended a particular event', null, null, 'of surveys created'),
                self::kpi('Surveys sharing results', $svSharing, $svTotal, self::share($svSharing, $svTotal), 'results shared down to kingdoms or parks, as responses arrive or after close', null, null, 'of surveys created'),
            ),
            'charts' => array(
                self::chart('rfu-survey-status', 'bar', 'Surveys by status', $svStatusBreak, 'Surveys'),
                self::chart('rfu-survey-scope', 'pie', 'Surveys by scope', $svScopeBreak),
                self::chart('rfu-survey-created', 'column', 'Surveys created per week (last 12 weeks)', self::fillSeries($svWeekCounts, 12, 'week'), 'Surveys'),
                self::chart('rfu-survey-types', 'bar', 'Questions by type', $svTypeBreak, 'Questions'),
            ),
            'links' => array(
                $this->kingdomTile(
                    'Kingdoms with a kingdom survey',
                    "SELECT k.kingdom_id, k.name, COUNT(*) AS c
                       FROM `{$p}survey` s
                       JOIN `{$p}kingdom` k ON k.kingdom_id = s.scope_id AND k.active = 'Active'
                      WHERE s.scope_type = 'kingdom'
                      GROUP BY k.kingdom_id, k.name ORDER BY k.name ASC",
                    'survey',
                    'surveys'
                ),
            ),
        );
    }

    private function cardSurveyResponses(): array
    {
        $p = DB_PREFIX;

        [$rsTotal, $rsSurveys, $rs7, $rs30] = $this->tally("`{$p}survey_response`", array(
            // --- Survey responses & trends -----------------------------------------
            // survey_participation holds one row per player per survey and is only
            // written for real (non-test) submissions, so it is the clean count of
            // distinct completions; survey_start is the matching count of players
            // who opened the runner, giving an honest completion rate.
            self::rows("is_test = 0"),
            self::distinct('survey_id', "is_test = 0"),
            self::rows("is_test = 0 AND submitted_at >= DATE_SUB(NOW(), INTERVAL 7 DAY)"),
            self::rows("is_test = 0 AND submitted_at >= DATE_SUB(NOW(), INTERVAL 30 DAY)"),
        ));
        $rsAvgPerSurvey = ($rsSurveys > 0) ? round($rsTotal / $rsSurveys, 1) : 0;
        [$rsRespondents, $rsCompletions] = $this->tally("`{$p}survey_participation`", array(
            self::distinct('mundane_id'),
            self::rows(),
        ));
        $rsActiveRespondents = $this->scalar(
            "SELECT COUNT(DISTINCT p.mundane_id) AS c
               FROM `{$p}survey_participation` p
              WHERE EXISTS (SELECT 1 FROM `{$p}attendance` a
                             WHERE a.mundane_id = p.mundane_id AND a.`date` >= DATE_SUB(CURDATE(), INTERVAL 2 YEAR))"
        );
        $rsStarts      = $this->scalar("SELECT COUNT(*) AS c FROM `{$p}survey_start`");
        $rsCompletionRate = ($rsStarts > 0) ? min(100.0, round(100.0 * $rsCompletions / $rsStarts, 1)) : null;
        $rsInProgress  = $this->scalar("SELECT COUNT(*) AS c FROM `{$p}survey_draft`");
        // Duration is stored only for fully linked responses (partial responses
        // have it stripped by design). It runs from opening the runner to
        // submitting, so a tab left open for days counts as days: a plain
        // average sat at 166 minutes while the median was just over one. The
        // card shows the median, with the 95th percentile for the long tail.
        $rsDurations = array();
        $r = $this->select(
            "SELECT duration_seconds AS d FROM `{$p}survey_response`
              WHERE is_test = 0 AND duration_seconds IS NOT NULL AND duration_seconds > 0"
        );
        while ($r->next()) {
            $rsDurations[] = (int)$r->d;
        }
        $rsMedianSec = self::DurationQuantile($rsDurations, 0.5);
        $rsP95Sec    = self::DurationQuantile($rsDurations, 0.95);
        $rsMedianMinutes = ($rsMedianSec === null) ? '—' : round($rsMedianSec / 60, 1);
        $rsP95Minutes    = ($rsP95Sec === null) ? '—' : round($rsP95Sec / 60, 1);
        $rsDurationSfx   = ($rsMedianSec === null) ? null : ' min';
        $rsConsent = array('full' => 0, 'partial' => 0, 'anonymous' => 0);
        foreach ($this->breakdown("SELECT consent AS k, COUNT(*) AS c FROM `{$p}survey_response` WHERE is_test = 0 GROUP BY consent") as $row) {
            $rsConsent[$row['k']] = $row['c'];
        }
        $rsLinkedPct = ($rsTotal > 0) ? round(100.0 * $rsConsent['full'] / $rsTotal, 1) : null;
        $rsDayCounts = $this->dateCounts(
            "SELECT DATE_FORMAT(submitted_at, '%Y-%m-%d') AS k, COUNT(*) AS c
               FROM `{$p}survey_response`
              WHERE is_test = 0 AND submitted_at >= DATE_SUB(CURDATE(), INTERVAL 30 DAY)
              GROUP BY k"
        );
        $rsWeekCounts = $this->dateCounts(
            "SELECT DATE_FORMAT(DATE_SUB(DATE(submitted_at), INTERVAL WEEKDAY(submitted_at) DAY), '%Y-%m-%d') AS k, COUNT(*) AS c
               FROM `{$p}survey_response`
              WHERE is_test = 0 AND submitted_at >= DATE_SUB(CURDATE(), INTERVAL 12 WEEK)
              GROUP BY k"
        );
        $rsScopeBreak = $this->breakdown(
            "SELECT CASE s.scope_type
                        WHEN 'ork'     THEN 'Amtgard-wide'
                        WHEN 'kingdom' THEN 'Kingdom'
                        ELSE 'Park'
                    END AS k, COUNT(*) AS c
               FROM `{$p}survey_response` r
               JOIN `{$p}survey` s ON s.survey_id = r.survey_id
              WHERE r.is_test = 0
              GROUP BY s.scope_type ORDER BY FIELD(s.scope_type, 'ork', 'kingdom', 'park')"
        );
        // Top surveys by volume — titles only, never respondent detail.
        $rsTopBreak = $this->breakdown(
            "SELECT s.title AS k, COUNT(*) AS c
               FROM `{$p}survey_response` r
               JOIN `{$p}survey` s ON s.survey_id = r.survey_id
              WHERE r.is_test = 0
              GROUP BY s.survey_id, s.title ORDER BY c DESC, s.survey_id ASC LIMIT 8"
        );
        $consentChart = array(
            'id'         => 'rfu-survey-consent',
            'type'       => 'pie',
            'title'      => 'Responses by the respondent\'s data-gate choice',
            'categories' => array('Linked to their profile', 'Kingdom only, no name', 'Fully anonymous'),
            'data'       => array($rsConsent['full'], $rsConsent['partial'], $rsConsent['anonymous']),
        );
        return array(
            'kpis' => array(
                self::kpi('Responses submitted', $rsTotal, null, null, 'completed, non-test responses across every survey'),
                self::kpi('Responses in the last 7 days', $rs7, null, null, 'completed responses submitted in the past week'),
                self::kpi('Responses in the last 30 days', $rs30, null, null, 'completed responses submitted in the past month'),
                self::kpi('Surveys with a response', $rsSurveys, $this->surveys(), self::share($rsSurveys, $this->surveys()), 'surveys that have drawn at least one completed response', null, null, 'of surveys created'),
                self::kpi('Average responses per survey', $rsAvgPerSurvey, null, null, 'responses ÷ surveys that have received any', null, null, null, null, 1),
                self::kpi('Players who have answered a survey', $rsRespondents, null, null, 'distinct players with at least one completed survey, whatever privacy choice they made'),
                self::kpi('Active players who have answered a survey', $rsActiveRespondents, $this->activePlayers(), $this->pctOfPlayers($rsActiveRespondents), 'distinct respondents who also attended in the past 2 years — the active-player share that has taken part', null, null, 'of active players'),
                self::kpi('Completion rate', $rsCompletionRate, null, null, 'players who finished a survey ÷ players who opened it to answer', null, null, null, '%', 1),
                self::kpi('Surveys in progress', $rsInProgress, null, null, 'saved drafts — a player part-way through a survey they can resume'),
                self::kpi('Typical time to complete', $rsMedianMinutes, null, null, 'median minutes from opening a survey to submitting it, so half of respondents were quicker. Only fully linked responses carry a duration (it is withheld from the others to protect identity). A plain average is not shown: a few tabs left open for days dragged it to hours.', null, null, null, $rsDurationSfx, 1),
                self::kpi('95% finish within', $rsP95Minutes, null, null, 'the 95th percentile of the same durations — the long tail, not counting the rare response left open for days', null, null, null, $rsDurationSfx, 1),
                self::kpi('Responses linked to a profile', $rsConsent['full'], $rsTotal, $rsLinkedPct, 'respondents who chose the full-identity option on the data gate', null, null, 'of responses'),
            ),
            'charts' => array(
                self::chart('rfu-survey-resp-day', 'column', 'Responses per day (last 30 days)', self::fillSeries($rsDayCounts, 30, 'day'), 'Responses'),
                self::chart('rfu-survey-resp-week', 'column', 'Responses per week (last 12 weeks)', self::fillSeries($rsWeekCounts, 12, 'week'), 'Responses'),
                $consentChart,
                self::chart('rfu-survey-resp-scope', 'pie', 'Responses by survey scope', $rsScopeBreak),
                self::chart('rfu-survey-resp-top', 'bar', 'Most-answered surveys', $rsTopBreak, 'Responses'),
            ),
        );
    }

    private function cardSurveyCredit(): array
    {
        $p = DB_PREFIX;

        // --- Survey bonus credit ------------------------------------------------
        // A survey's credit is a bonus_credit_category (source_type 'survey')
        // switched on by a kingdom or park (survey_credit). Each grant is one
        // survey_credit_grant row pointing at the bonus_credit it created.
        // "Granted" excludes revoked credits; revoked ones are reported apart.
        $scSurveys = $this->scalar(
            "SELECT COUNT(DISTINCT survey_id) AS c FROM `{$p}survey_credit` WHERE disabled_at IS NULL"
        );
        $scKingdoms = $this->scalar(
            "SELECT COUNT(DISTINCT sc.grantor_id) AS c
               FROM `{$p}survey_credit` sc
               JOIN `{$p}kingdom` k ON k.kingdom_id = sc.grantor_id AND k.active = 'Active'
              WHERE sc.grantor_type = 'kingdom' AND sc.disabled_at IS NULL"
        );
        $scParks = $this->scalar(
            "SELECT COUNT(DISTINCT sc.grantor_id) AS c
               FROM `{$p}survey_credit` sc
               JOIN `{$p}park` pk ON pk.park_id = sc.grantor_id AND pk.active = 'Active'
              WHERE sc.grantor_type = 'park' AND sc.disabled_at IS NULL"
        );
        [$scGranted, $scPlayers] = $this->tally("`{$p}survey_credit_grant` g JOIN `{$p}bonus_credit` b ON b.bonus_credit_id = g.bonus_credit_id AND b.revoked_at IS NULL", array(
            self::rows(),
            self::distinct('g.mundane_id'),
        ));
        $scRevoked = $this->scalar(
            "SELECT COUNT(*) AS c
               FROM `{$p}survey_credit_grant` g
               JOIN `{$p}bonus_credit` b ON b.bonus_credit_id = g.bonus_credit_id AND b.revoked_at IS NOT NULL"
        );
        $scValue = 0.0;
        $r = $this->select(
            "SELECT COALESCE(SUM(b.credits), 0) AS v
               FROM `{$p}survey_credit_grant` g
               JOIN `{$p}bonus_credit` b ON b.bonus_credit_id = g.bonus_credit_id AND b.revoked_at IS NULL"
        );
        if ($r->next()) {
            $scValue = (float)$r->v;
        }
        // Of the surveys that offer credit, the share of linked respondents who
        // earned it. A respondent only earns credit when they link their profile,
        // so the denominator is full-consent responses to credit-bearing surveys.
        $scEligibleResponses = $this->scalar(
            "SELECT COUNT(*) AS c
               FROM `{$p}survey_response` r
              WHERE r.is_test = 0 AND r.consent = 'full'
                AND r.survey_id IN (SELECT survey_id FROM `{$p}survey_credit`)"
        );
        $scEarnedPct = self::share(min($scGranted, $scEligibleResponses), $scEligibleResponses);
        $scGrantorBreak = $this->breakdown(
            "SELECT CASE sc.grantor_type WHEN 'kingdom' THEN 'Kingdom-funded' ELSE 'Park-funded' END AS k, COUNT(*) AS c
               FROM `{$p}survey_credit_grant` g
               JOIN `{$p}survey_credit` sc ON sc.credit_id = g.credit_id
               JOIN `{$p}bonus_credit` b ON b.bonus_credit_id = g.bonus_credit_id AND b.revoked_at IS NULL
              GROUP BY sc.grantor_type ORDER BY FIELD(sc.grantor_type, 'kingdom', 'park')"
        );
        $scWeekCounts = $this->dateCounts(
            "SELECT DATE_FORMAT(DATE_SUB(DATE(b.granted_at), INTERVAL WEEKDAY(b.granted_at) DAY), '%Y-%m-%d') AS k, COUNT(*) AS c
               FROM `{$p}survey_credit_grant` g
               JOIN `{$p}bonus_credit` b ON b.bonus_credit_id = g.bonus_credit_id AND b.revoked_at IS NULL
              WHERE b.granted_at >= DATE_SUB(CURDATE(), INTERVAL 12 WEEK)
              GROUP BY k"
        );
        return array(
            'kpis' => array(
                self::kpi('Surveys offering credit', $scSurveys, $this->surveys(), self::share($scSurveys, $this->surveys()), 'surveys with credit switched on by at least one kingdom or park (and not since switched off)', null, null, 'of surveys created'),
                self::kpi('Kingdoms funding survey credit', $scKingdoms, $this->activeKingdoms(), $this->pctOfKingdoms($scKingdoms), 'active kingdoms that have switched on credit for a survey — adopting an Amtgard-wide one counts', null, null, 'of active kingdoms'),
                self::kpi('Parks funding survey credit', $scParks, $this->activeParks(), self::share($scParks, $this->activeParks()), 'active parks that have switched on credit for a survey', null, null, 'of active parks'),
                self::kpi('Survey credits granted', $scGranted, null, null, 'bonus credits awarded for answering a survey, not counting any later revoked'),
                self::kpi('Class credit awarded for surveys', $scValue, null, null, 'total credit value of the survey credits granted — a credit may be worth more or less than 1', null, null, null, null, 2),
                self::kpi('Players credited for a survey', $scPlayers, null, null, 'distinct players holding at least one survey credit'),
                self::kpi('Linked respondents who earned credit', $scGranted, $scEligibleResponses, $scEarnedPct, 'survey credits granted ÷ fully linked responses to surveys that offer credit — the gap is respondents who answered before credit was switched on or who did not qualify under the funder\'s scope', null, null, 'of linked responses'),
                self::kpi('Survey credits revoked', $scRevoked, null, null, 'survey credits an officer later took back'),
            ),
            'charts' => array(
                self::chart('rfu-survey-credit-funder', 'pie', 'Survey credits by funder', $scGrantorBreak),
                self::chart('rfu-survey-credit-week', 'column', 'Survey credits granted per week (last 12 weeks)', self::fillSeries($scWeekCounts, 12, 'week'), 'Credits'),
            ),
        );
    }

    private function cardBonusCredits(): array
    {
        $p = DB_PREFIX;

        [$bcAwarded, $bcRevoked, $bcPlayers] = $this->tally("`{$p}bonus_credit`", array(
            // --- Bonus credits awarded (org-wide) ----------------------------------
            // The bonus-credit engine behind survey credit is also open to officers
            // for credits of their own, so this feature counts EVERY bonus credit and
            // splits it by origin. 'survey' categories are the ones a survey made.
            self::rows("revoked_at IS NULL"),
            self::rows("revoked_at IS NOT NULL"),
            self::distinct('mundane_id', "revoked_at IS NULL"),
        ));
        $bcValue = 0.0;
        $r = $this->select("SELECT COALESCE(SUM(credits), 0) AS v FROM `{$p}bonus_credit` WHERE revoked_at IS NULL");
        if ($r->next()) {
            $bcValue = (float)$r->v;
        }
        $bcViaSurvey = $this->scalar(
            "SELECT COUNT(*) AS c
               FROM `{$p}bonus_credit` b
               JOIN `{$p}bonus_credit_category` c ON c.category_id = b.category_id
              WHERE b.revoked_at IS NULL AND c.source_type = 'survey'"
        );
        $bcManual = $bcAwarded - $bcViaSurvey;
        [$bcCategories, $bcOrkCategories] = $this->tally("`{$p}bonus_credit_category`", array(
            self::rows("archived_at IS NULL AND source_type <> 'survey'"),
            self::rows("scope_type = 'ork' AND archived_at IS NULL AND source_type <> 'survey'"),
        ));
        $bcKingdoms = $this->scalar(
            "SELECT COUNT(DISTINCT c.scope_id) AS c
               FROM `{$p}bonus_credit_category` c
               JOIN `{$p}kingdom` k ON k.kingdom_id = c.scope_id AND k.active = 'Active'
              WHERE c.scope_type = 'kingdom' AND c.archived_at IS NULL AND c.source_type <> 'survey'"
        );
        $bcGranters = $this->scalar("SELECT COUNT(DISTINCT mundane_id) AS c FROM `{$p}bonus_credit_granter`");
        $bcAdopting = $this->scalar(
            "SELECT COUNT(DISTINCT a.kingdom_id) AS c
               FROM `{$p}bonus_credit_adoption` a
               JOIN `{$p}kingdom` k ON k.kingdom_id = a.kingdom_id AND k.active = 'Active'
              WHERE a.withdrawn_at IS NULL"
        );
        $bcAcceptOutside = $this->scalar(
            "SELECT COUNT(*) AS c
               FROM `{$p}bonus_credit_kingdom_setting` s
               JOIN `{$p}kingdom` k ON k.kingdom_id = s.kingdom_id AND k.active = 'Active'
              WHERE s.accepts_outside = 1"
        );
        $bcOriginBreak = array(
            array('k' => 'Through a survey', 'c' => $bcViaSurvey),
            array('k' => 'Granted by an officer', 'c' => $bcManual),
        );
        $bcMonthBreak = $this->breakdown(
            "SELECT DATE_FORMAT(MIN(granted_at), '%b %Y') AS k, COUNT(*) AS c
               FROM `{$p}bonus_credit`
              WHERE revoked_at IS NULL AND granted_at >= DATE_SUB(CURDATE(), INTERVAL 12 MONTH)
              GROUP BY DATE_FORMAT(granted_at, '%Y-%m') ORDER BY MIN(granted_at) ASC"
        );
        $bcClassBreak = $this->breakdown(
            "SELECT cl.name AS k, COUNT(*) AS c
               FROM `{$p}bonus_credit` b
               JOIN `{$p}class` cl ON cl.class_id = b.class_id
              WHERE b.revoked_at IS NULL
              GROUP BY cl.class_id, cl.name ORDER BY c DESC, cl.name ASC LIMIT 10"
        );
        return array(
            'kpis' => array(
                self::kpi('Bonus credits awarded', $bcAwarded, null, null, 'credits on player records, not counting any revoked'),
                self::kpi('Class credit awarded', $bcValue, null, null, 'total credit value of those awards — a single award may be worth more or less than 1', null, null, null, null, 2),
                self::kpi('Players with bonus credit', $bcPlayers, null, null, 'distinct players holding at least one bonus credit'),
                self::kpi('Awarded through a survey', $bcViaSurvey, $bcAwarded, self::share($bcViaSurvey, $bcAwarded), 'credits whose category was created by a survey', null, null, 'of credits awarded'),
                self::kpi('Granted by an officer', $bcManual, $bcAwarded, self::share($bcManual, $bcAwarded), 'credits awarded by hand from a kingdom\'s own or an Amtgard-wide category', null, null, 'of credits awarded'),
                self::kpi('Credits revoked', $bcRevoked, null, null, 'credits an officer took back — kept on record, no longer counted'),
                self::kpi('Credit categories created', $bcCategories, null, null, 'live, non-archived categories an officer can grant from (categories a survey creates for itself are not counted here)'),
                self::kpi('Kingdoms with a credit category', $bcKingdoms, $this->activeKingdoms(), $this->pctOfKingdoms($bcKingdoms), 'active kingdoms that have defined at least one category of their own', null, null, 'of active kingdoms'),
                self::kpi('Amtgard-wide categories', $bcOrkCategories, null, null, 'categories defined by ORK admins for any kingdom to adopt'),
                self::kpi('Kingdoms adopting an Amtgard-wide credit', $bcAdopting, $this->activeKingdoms(), $this->pctOfKingdoms($bcAdopting), 'active kingdoms with at least one adoption in force (not withdrawn)', null, null, 'of active kingdoms'),
                self::kpi('Kingdoms accepting outside credit', $bcAcceptOutside, $this->activeKingdoms(), $this->pctOfKingdoms($bcAcceptOutside), 'kingdoms that let other kingdoms\' credits reach their players', null, null, 'of active kingdoms'),
                self::kpi('Officers appointed to grant credit', $bcGranters, null, null, 'distinct players added as a credit granter by a kingdom'),
            ),
            'charts' => array(
                self::chart('rfu-bonus-origin', 'pie', 'Bonus credits by origin', $bcOriginBreak),
                self::chart('rfu-bonus-month', 'column', 'Bonus credits granted per month (last 12 months)', $bcMonthBreak, 'Credits'),
                self::chart('rfu-bonus-class', 'bar', 'Bonus credits by class (top 10)', $bcClassBreak, 'Credits'),
            ),
        );
    }

    private function cardSurveyDiscovery(): array
    {
        $p = DB_PREFIX;

        [$dsBanner, $dsResume] = $this->tally("`{$p}survey`", array(
            // --- Finding surveys ----------------------------------------------------
            self::rows("status = 'open' AND show_banner = 1"),
            self::rows("allow_resume = 1"),
        ));
        $dsBannerShare = self::share($dsBanner, $this->openSurveys());
        [$dsDismissals, $dsDismissers] = $this->tally("`{$p}survey_dismissal`", array(
            self::rows(),
            self::distinct('mundane_id'),
        ));
        return array(
            'kpis' => array(
                self::kpi('Open surveys with the banner on', $dsBanner, $this->openSurveys(), $dsBannerShare, 'surveys that promote themselves in the site-wide banner (on by default, switched off under Promotion in the builder)', null, null, 'of open surveys'),
                self::kpi('Banner dismissals', $dsDismissals, null, null, 'times a player dismissed a survey from the banner — a dismissal never closes the survey for them'),
                self::kpi('Players who dismissed a survey', $dsDismissers, null, null, 'distinct players who have dismissed at least one survey banner'),
                self::kpi('Surveys that let players resume', $dsResume, $this->surveys(), self::share($dsResume, $this->surveys()), 'surveys saving a player\'s progress so they can finish later', null, null, 'of surveys created'),
            ),
            'charts' => array(),
        );
    }

    private function cardEventSchedule(): array
    {
        $p = DB_PREFIX;

        // Every Rose table/column below is new this release, so these are pure
        // post-launch adoption counts. A before/after activity-impact pass (like
        // Dragon's) is intentionally deferred: Rose ships 2026-07-01, so an
        // "after" window of ~0 days would be noise, not signal. Add it once the
        // release has accrued a meaningful post-launch window.

        [$schedItems, $schedEvents, $schedSecondary] = $this->tally("`{$p}event_schedule`", array(
            // --- Event schedule & activity leads --------------------------------
            self::rows(),
            self::distinct('event_calendardetail_id'),
            self::rows("secondary_category IS NOT NULL AND secondary_category <> ''"),
        ));
        $schedAvg        = ($schedEvents > 0) ? round($schedItems / $schedEvents, 1) : 0;
        [$leadItems, $leadPeople] = $this->tally("`{$p}event_schedule_lead`", array(
            self::distinct('event_schedule_id'),
            self::distinct('mundane_id'),
        ));
        $schedCatBreak   = $this->breakdown(
            "SELECT category AS k, COUNT(*) AS c FROM `{$p}event_schedule`
             WHERE category IS NOT NULL AND category <> ''
             GROUP BY category ORDER BY c DESC, category ASC"
        );
        return array(
            'kpis' => array(
                self::kpi('Events with a schedule', $schedEvents, null, null, 'distinct event occurrences with >=1 schedule item'),
                self::kpi('Schedule items', $schedItems, null, null, 'rows in event schedule'),
                self::kpi('Avg items per planned event', $schedAvg, null, null, 'schedule items / event that has a schedule', decimals: 1),
                self::kpi('Items with a secondary tag', $schedSecondary, null, null, 'schedule items using a secondary category'),
                self::kpi('Items with an activity lead', $leadItems, null, null, 'distinct schedule items naming a lead'),
                self::kpi('Distinct activity leads', $leadPeople, null, null, 'distinct members leading an activity'),
            ),
            'charts' => array(
                self::chart('rfu-sched-cat', 'bar', 'Schedule items by category', $schedCatBreak, 'Items'),
            ),
            'links' => array(
                $this->eventLinkTile('Example Events with a Schedule', 'event_schedule'),
            ),
        );
    }

    private function cardEventStaff(): array
    {
        $p = DB_PREFIX;

        [$staffTotal, $staffEvents, $staffPeople, $capManage, $capAttend, $capSchedule, $capFeast] = $this->tally("`{$p}event_staff`", array(
            // --- event staff & delegated capabilities ---------------------------
            self::rows(),
            self::distinct('event_calendardetail_id'),
            self::distinct('mundane_id'),
            self::rows("can_manage = 1"),
            self::rows("can_attendance = 1"),
            self::rows("can_schedule = 1"),
            self::rows("can_feast = 1"),
        ));
        $capChart = array(
            'id'         => 'rfu-staff-caps',
            'type'       => 'bar',
            'title'      => 'Delegated capabilities in use',
            'categories' => array('Manage', 'Attendance', 'Schedule', 'Feast'),
            'series'     => array(array('name' => 'Staff with capability', 'data' => array($capManage, $capAttend, $capSchedule, $capFeast))),
        );
        return array(
            'kpis' => array(
                self::kpi('Events with staff', $staffEvents, null, null, 'distinct event occurrences with >=1 staffer'),
                self::kpi('Staff assignments', $staffTotal, null, null, 'rows in event staff'),
                self::kpi('Distinct staffers', $staffPeople, null, null, 'distinct members given an event-staff role'),
                self::kpi('Can manage', $capManage, null, null, 'staffers granted full event management'),
                self::kpi('Can take attendance', $capAttend, null, null, 'staffers granted attendance / sign-in'),
                self::kpi('Can edit schedule', $capSchedule, null, null, 'staffers granted schedule editing'),
                self::kpi('Can edit feast', $capFeast, null, null, 'staffers granted feast editing'),
            ),
            'charts' => array($capChart),
            'links' => array(
                $this->eventLinkTile('Example Events with Staff', 'event_staff'),
            ),
        );
    }

    private function cardEventFees(): array
    {
        $p = DB_PREFIX;

        [$feeTiers, $feeEvents, $feePaid, $feeFree] = $this->tally("`{$p}event_fees`", array(
            // --- admission, fees & ticket links ---------------------------------
            // Ticket links are stored as ork_event_links rows with the ticket icon.
            self::rows(),
            self::distinct('event_calendardetail_id'),
            self::rows("cost > 0"),
            self::rows("cost = 0"),
        ));
        $ticketEvents = $this->scalar("SELECT COUNT(DISTINCT event_calendardetail_id) AS c FROM `{$p}event_links` WHERE icon = 'fas fa-ticket-alt'");
        // admission_type is free text ('Bronze', 'Mammoth', 'general admission', ...),
        // so grouping by it says nothing useful. Bucket the numeric cost instead and
        // keep the buckets in natural price order (ORDER BY MIN(cost)), not by count.
        // Buckets with no rows simply don't come back from GROUP BY — that's fine.
        $feeCostBreak = $this->breakdown(
            "SELECT CASE
                        WHEN cost <= 0  THEN 'Free'
                        WHEN cost <= 10 THEN '1-10'
                        WHEN cost <= 20 THEN '11-20'
                        WHEN cost <= 30 THEN '21-30'
                        WHEN cost <= 40 THEN '31-40'
                        WHEN cost <= 50 THEN '41-50'
                        WHEN cost <= 60 THEN '51-60'
                        ELSE '60+'
                    END AS k, COUNT(*) AS c
               FROM `{$p}event_fees`
              GROUP BY k ORDER BY MIN(cost)"
        );
        return array(
            'kpis' => array(
                self::kpi('Events with fee tiers', $feeEvents, null, null, 'distinct events listing admission tiers'),
                self::kpi('Total fee tiers', $feeTiers, null, null, 'rows in event fees'),
                self::kpi('Paid tiers', $feePaid, null, null, 'fee tiers with a cost above 0'),
                self::kpi('Free tiers', $feeFree, null, null, 'fee tiers listed at no cost'),
                self::kpi('Events with a ticket link', $ticketEvents, null, null, 'events linking out to ticket sales'),
            ),
            'charts' => array(
                self::chart('rfu-fee-cost', 'bar', 'Admission tiers by cost', $feeCostBreak, 'Tiers'),
            ),
            'links' => array(
                $this->eventLinkTile('Example Events with Admission & Fees', 'event_fees'),
            ),
        );
    }

    private function cardFeast(): array
    {
        $p = DB_PREFIX;

        [$feastItems, $feastEvents, $feastMenu, $feastDietInfo] = $this->tally("`{$p}event_schedule`", array(
            // --- feast planning & dietary needs ---------------------------------
            // Post-unify, feast rows live in ork_event_schedule (category 'Feast and Food').
            self::rows("category = 'Feast and Food'"),
            self::distinct('event_calendardetail_id', "category = 'Feast and Food'"),
            self::rows("category = 'Feast and Food' AND menu IS NOT NULL AND menu <> ''"),
            self::rows("category = 'Feast and Food' AND ((dietary IS NOT NULL AND dietary <> '') OR (allergens IS NOT NULL AND allergens <> ''))"),
        ));
        $dietPlayers   = $this->scalar("SELECT COUNT(DISTINCT mundane_id) AS c FROM `{$p}mundane_dietary`");
        // Aggregate (anonymized) dietary-need counts across the most common flags.
        $dietBreak = array();
        $dietRow = $this->select(
            "SELECT
                SUM(diet_vegetarian)                  AS vegetarian,
                SUM(diet_vegan)                        AS vegan,
                SUM(diet_halal + diet_kosher)          AS faith_based,
                SUM(restrict_dairy + allergen_milk)    AS dairy,
                SUM(allergen_wheat)                    AS gluten_wheat,
                SUM(allergen_peanuts + allergen_treenuts) AS nuts,
                SUM(restrict_shellfish + allergen_shellfish) AS shellfish
             FROM `{$p}mundane_dietary`"
        );
        if ($dietRow->next()) {
            $dietBreak = array(
                array('k' => 'Vegetarian',       'c' => (int)$dietRow->vegetarian),
                array('k' => 'Vegan',            'c' => (int)$dietRow->vegan),
                array('k' => 'Halal / Kosher',   'c' => (int)$dietRow->faith_based),
                array('k' => 'Dairy-free',       'c' => (int)$dietRow->dairy),
                array('k' => 'Gluten / wheat',   'c' => (int)$dietRow->gluten_wheat),
                array('k' => 'Tree nut / peanut', 'c' => (int)$dietRow->nuts),
                array('k' => 'Shellfish',        'c' => (int)$dietRow->shellfish),
            );
            // This breakdown is hand-built rather than GROUP BY'd, so it needs the
            // same ordering the other bar charts get from SQL `ORDER BY c DESC` —
            // biggest first — to render consistently with them.
            usort($dietBreak, function ($a, $b) {
                return $b['c'] - $a['c'];
            });
        }
        return array(
            'kpis' => array(
                self::kpi('Events with a feast', $feastEvents, null, null, "events with a 'Feast and Food' schedule item"),
                self::kpi('Feast items', $feastItems, null, null, 'feast / food schedule rows'),
                self::kpi('Feast items with a menu', $feastMenu, null, null, 'feast items that list a menu'),
                self::kpi('Feast items noting diet / allergens', $feastDietInfo, null, null, 'feast items recording dietary or allergen info'),
                self::kpi('Players with dietary preferences', $dietPlayers, $this->activePlayers(), $this->pctOfPlayers($dietPlayers), 'players who saved dietary preferences'),
            ),
            'charts' => array(
                self::chart('rfu-diet', 'bar', 'Dietary needs across players (aggregate)', $dietBreak, 'Players'),
            ),
            'links' => array(
                $this->eventLinkTile(
                    'Example Events with a Feast',
                    'event_schedule',
                    "src.category = 'Feast and Food'"
                ),
            ),
        );
    }

    private function cardSigninSelfreg(): array
    {
        $p = DB_PREFIX;

        [$signinLinks, $signinCreators, $signinEventTied] = $this->tally("`{$p}attendance_link`", array(
            // --- day-of sign-in & self-registration -----------------------------
            self::rows(),
            self::distinct('by_whom_id'),
            self::rows("event_id > 0"),
        ));
        [$selfregLinks, $selfregUsed] = $this->tally("`{$p}selfreg_link`", array(
            self::rows(),
            self::rows("used_by IS NOT NULL"),
        ));
        $selfregConv    = ($selfregLinks > 0) ? round(100.0 * $selfregUsed / $selfregLinks, 1) : null;
        // Attendance entry-method metrics are scoped to the last 30 days. The
        // entry_method column is unindexed on a 3.5M-row table, so an all-time
        // count is a full table scan (x3 here); the `date` index turns each into
        // a ~1.4k-row range scan. It is also more meaningful: sign-in links and
        // self-reg launched with 3.5.3, so an all-time entry-method mix is ~100%
        // legacy 'manual' — a recent window shows how players are checking in now.
        [$attnSignin, $attnSelfreg, $attnOnline] = $this->tally("`{$p}attendance` a WHERE a.`date` >= DATE_SUB(CURDATE(), INTERVAL 30 DAY)", array(
            self::rows("a.entry_method = 'signin_link'"),
            self::rows("a.entry_method = 'self_reg'"),
            self::rows('1 = 1' . Attendance::TypeClause('online', 'a')),
        ));
        $entryBreak     = $this->breakdown(
            "SELECT entry_method AS k, COUNT(*) AS c FROM `{$p}attendance`
             WHERE `date` >= DATE_SUB(CURDATE(), INTERVAL 30 DAY) AND entry_method IS NOT NULL AND entry_method <> ''
             GROUP BY entry_method ORDER BY c DESC, entry_method ASC"
        );
        return array(
            'kpis' => array(
                self::kpi('Sign-in links created', $signinLinks, null, null, 'rows in attendance link'),
                self::kpi('Officers issuing links', $signinCreators, null, null, 'distinct members who created a sign-in link'),
                self::kpi('Links tied to an event', $signinEventTied, null, null, 'sign-in links scoped to a specific event'),
                self::kpi('Check-ins via sign-in link (30d)', $attnSignin, null, null, "attendance in the last 30 days with entry_method 'signin_link'"),
                self::kpi('Self-reg links created', $selfregLinks, null, null, 'rows in self-registration link'),
                self::kpi('Self-reg links redeemed', $selfregUsed, $selfregLinks, $selfregConv, 'self-reg links that created a new player', null, null, 'of self-reg links were used'),
                self::kpi('Self-reg check-ins recorded (30d)', $attnSelfreg, null, null, "attendance in the last 30 days with entry_method 'self_reg'"),
                self::kpi('Online check-ins recorded (30d)', $attnOnline, null, null, 'attendance in the last 30 days marked Online'),
            ),
            'charts' => array(
                self::chart('rfu-entry-method', 'pie', 'Attendance by entry method (last 30 days)', $entryBreak, 'Sign-ins'),
            ),
        );
    }

    private function cardHeroBanners(): array
    {
        $p = DB_PREFIX;

        // --- custom hero banners (all profile types) ------------------------
        // Nothing records when a banner was added, so there is no recency to sort by:
        // each tile shows a random three. One pass gives both the count and the three.
        [$bannerPlayers, $bannerRows]         = $this->bannerSample("`{$p}mundane`", 'mundane_id', 'persona', 'Player/profile/');
        [$bannerParks, $bannerParkRows]       = $this->bannerSample("`{$p}park`", 'park_id', 'name', 'Park/index/');
        [$bannerKingdoms, $bannerKingdomRows] = $this->bannerSample("`{$p}kingdom`", 'kingdom_id', 'name', 'Kingdom/index/');
        [$bannerUnits, $bannerUnitRows]       = $this->bannerSample("`{$p}unit`", 'unit_id', 'name', 'Unit/index/');
        $bannerEvents    = $this->scalar("SELECT COUNT(*) AS c FROM `{$p}event` WHERE has_banner = 1");
        $bannerEventRows = array();
        $beR = $this->select(
            "SELECT e.event_id, e.name, MIN(cd.event_calendardetail_id) AS cdid
               FROM `{$p}event` e
               JOIN `{$p}event_calendardetail` cd ON cd.event_id = e.event_id
              WHERE e.has_banner = 1 AND e.name IS NOT NULL AND e.name <> ''
              GROUP BY e.event_id, e.name
              ORDER BY RAND() LIMIT 3"
        );
        while ($beR->next()) {
            $bannerEventRows[] = array('label' => $beR->name, 'route' => 'Event/detail/' . (int)$beR->event_id . '/' . (int)$beR->cdid);
        }
        $bannerChart = array(
            'id'         => 'rfu-banners',
            'type'       => 'bar',
            'title'      => 'Custom banners by profile type',
            'categories' => array('Players', 'Parks', 'Kingdoms', 'Units', 'Events'),
            'series'     => array(array('name' => 'With a custom banner', 'data' => array($bannerPlayers, $bannerParks, $bannerKingdoms, $bannerUnits, $bannerEvents))),
        );
        return array(
            'kpis' => array(
                self::kpi('Players with a banner', $bannerPlayers, $this->activePlayers(), $this->pctOfPlayers($bannerPlayers), 'players with has_banner on'),
                self::kpi('Parks with a banner', $bannerParks, null, null, 'parks with has_banner on'),
                self::kpi('Kingdoms with a banner', $bannerKingdoms, null, null, 'kingdoms with has_banner on'),
                self::kpi('Units with a banner', $bannerUnits, null, null, 'units with has_banner on'),
                self::kpi('Events with a banner', $bannerEvents, null, null, 'events with has_banner on'),
            ),
            'charts' => array($bannerChart),
            'links' => array(
                self::linkTile('Example Players with a Hero Banner', $bannerRows),
                self::linkTile('Example Parks with a Hero Banner', $bannerParkRows),
                self::linkTile('Example Kingdoms with a Hero Banner', $bannerKingdomRows),
                self::linkTile('Example Units with a Hero Banner', $bannerUnitRows),
                self::linkTile('Example Events with a Hero Banner', $bannerEventRows),
            ),
        );
    }

    private function cardCalendarItems(): array
    {
        $p = DB_PREFIX;

        [$calItems, $calCreators, $calKingdomWide, $calOfficerOnly, $calLocalsOnly, $calAllDay] = $this->tally("`{$p}calendar_item`", array(
            // --- calendar items & smarter calendar ------------------------------
            self::rows(),
            self::distinct('created_by', "created_by > 0"),
            self::rows("park_id = 0 AND kingdom_id > 0"),
            self::rows("is_officer_only = 1"),
            self::rows("is_locals_only = 1"),
            self::rows("all_day = 1"),
        ));
        // Calendar items have no deep-link route of their own (they render as a JS
        // overlay), so each links to its owning park — or its kingdom when the item
        // is kingdom-wide (park_id = 0) — and names that owner in the subtitle.
        $calRows = array();
        $calR = $this->select(
            "SELECT ci.calendar_item_id, ci.name, ci.park_id, ci.kingdom_id,
                    pk.name AS park_name, kd.name AS kingdom_name
               FROM `{$p}calendar_item` ci
               LEFT JOIN `{$p}park` pk ON pk.park_id = ci.park_id
               LEFT JOIN `{$p}kingdom` kd ON kd.kingdom_id = ci.kingdom_id
              WHERE ci.name IS NOT NULL AND ci.name <> ''
              ORDER BY RAND() LIMIT 3"
        );
        while ($calR->next()) {
            $isPark = ((int)$calR->park_id > 0);
            $calRows[] = array(
                'label' => $calR->name,
                'route' => $isPark
                    ? 'Park/index/' . (int)$calR->park_id
                    : 'Kingdom/index/' . (int)$calR->kingdom_id,
                'sub'   => $isPark ? $calR->park_name : $calR->kingdom_name,
            );
        }
        // Flags can co-occur, so show them as independent bars (not a partition).
        $calFlagsChart = array(
            'id'         => 'rfu-cal-flags',
            'type'       => 'bar',
            'title'      => 'Calendar item options in use',
            'categories' => array('Kingdom-wide', 'Officer-only', 'Locals-only', 'All-day'),
            'series'     => array(array('name' => 'Items', 'data' => array($calKingdomWide, $calOfficerOnly, $calLocalsOnly, $calAllDay))),
        );
        return array(
            'kpis' => array(
                self::kpi('Calendar items', $calItems, null, null, 'rows in calendar item'),
                self::kpi('Distinct creators', $calCreators, null, null, 'members who created a calendar item'),
                self::kpi('Kingdom-wide items', $calKingdomWide, null, null, 'items scoped to a whole kingdom'),
                self::kpi('Officer-only items', $calOfficerOnly, null, null, 'items visible to officers only'),
                self::kpi('Locals-only items', $calLocalsOnly, null, null, 'items visible to local members only'),
            ),
            'charts' => array($calFlagsChart),
            'links' => array(
                self::linkTile('Example Calendar Items', $calRows),
            ),
        );
    }

    private function cardEventType(): array
    {
        $p = DB_PREFIX;

        // --- event types ----------------------------------------------------
        $typedOcc  = $this->scalar("SELECT COUNT(*) AS c FROM `{$p}event_calendardetail` WHERE event_type IS NOT NULL AND event_type <> ''");
        $typeBreak = $this->breakdown(
            "SELECT event_type AS k, COUNT(*) AS c FROM `{$p}event_calendardetail`
             WHERE event_type IS NOT NULL AND event_type <> ''
             GROUP BY event_type ORDER BY c DESC, event_type ASC LIMIT 15"
        );
        return array(
            'kpis' => array(
                self::kpi('Typed occurrences', $typedOcc, null, null, 'event occurrences with an event type set'),
            ),
            'charts' => array(
                self::chart('rfu-event-type', 'bar', 'Occurrences by event type', $typeBreak, 'Occurrences'),
            ),
        );
    }

    private function cardEventLinks(): array
    {
        $p = DB_PREFIX;

        [$linkRows, $linkEvents] = $this->tally("`{$p}event_links`", array(
            // --- event external links -------------------------------------------
            self::rows(),
            self::distinct('event_calendardetail_id'),
        ));
        $linkIconBreak = $this->breakdown(
            "SELECT icon AS k, COUNT(*) AS c FROM `{$p}event_links`
             WHERE icon IS NOT NULL AND icon <> ''
             GROUP BY icon ORDER BY c DESC, icon ASC"
        );
        // Map raw FontAwesome classes to friendly link-type labels for the chart.
        $linkIconLabels = array(
            'fab fa-facebook'  => 'Facebook',
            'fab fa-discord'   => 'Discord',
            'fas fa-globe'     => 'Website',
            'far fa-clipboard' => 'Form / doc',
            'fas fa-link'      => 'Generic link',
            'fas fa-ticket-alt' => 'Ticket sales',
        );
        foreach ($linkIconBreak as &$linkRow) {
            if (isset($linkIconLabels[$linkRow['k']])) {
                $linkRow['k'] = $linkIconLabels[$linkRow['k']];
            }
        }
        unset($linkRow);
        return array(
            'kpis' => array(
                self::kpi('Events with links', $linkEvents, null, null, 'distinct events with >=1 external link'),
                self::kpi('Total links', $linkRows, null, null, 'rows in event links'),
            ),
            'charts' => array(
                self::chart('rfu-link-types', 'pie', 'External links by type', $linkIconBreak, 'Links'),
            ),
        );
    }

    private function cardParkdayRecurrence(): array
    {
        $p = DB_PREFIX;

        // --- flexible park-day recurrence -----------------------------------
        $pdEveryX     = $this->scalar("SELECT COUNT(*) AS c FROM `{$p}parkday` WHERE recurrence = 'every-x-weeks'");
        $pdRecurBreak = $this->breakdown(
            "SELECT recurrence AS k, COUNT(*) AS c FROM `{$p}parkday`
             WHERE recurrence IS NOT NULL AND recurrence <> ''
             GROUP BY recurrence ORDER BY c DESC, recurrence ASC"
        );
        return array(
            'kpis' => array(
                self::kpi("Park days on 'every X weeks'", $pdEveryX, null, null, 'parkday rows using the every-x-weeks cadence'),
            ),
            'charts' => array(
                self::chart('rfu-parkday-recur', 'pie', 'Park-day recurrence modes', $pdRecurBreak, 'Park days'),
            ),
        );
    }

    private function cardNameplate(): array
    {
        $p = DB_PREFIX;


        [$dColorPrimary, $dPrefix, $dSuffix, $dGradient, $dFont, $dPronunciation, $dAbout] = $this->tally("`{$p}mundane_design`", array(
            // --- nameplate KPIs (all from ork_mundane_design) --------------------
            self::rows("color_primary IS NOT NULL AND color_primary <> ''"),
            self::rows("name_prefix IS NOT NULL AND name_prefix <> ''"),
            self::rows("name_suffix IS NOT NULL AND name_suffix <> ''"),
            self::rows("hero_gradient IS NOT NULL AND hero_gradient <> ''"),
            self::rows("name_font IS NOT NULL AND name_font <> ''"),
            self::rows("pronunciation_guide IS NOT NULL AND pronunciation_guide <> ''"),
            self::rows("(about_persona IS NOT NULL AND about_persona <> '') OR (about_story IS NOT NULL AND about_story <> '')"),
        ));

        // nameplate breakdowns
        $fontBreak = $this->breakdown(
            "SELECT name_font AS k, COUNT(*) AS c FROM `{$p}mundane_design`
             WHERE name_font IS NOT NULL AND name_font <> ''
             GROUP BY name_font ORDER BY c DESC, name_font ASC"
        );
        $beltBreak = $this->breakdown(
            "SELECT belt_display AS k, COUNT(*) AS c FROM `{$p}mundane_design`
             WHERE belt_display IS NOT NULL AND belt_display <> ''
             GROUP BY belt_display ORDER BY c DESC, belt_display ASC"
        );
        $gradientBreak = $this->breakdown(
            "SELECT hero_gradient AS k, COUNT(*) AS c FROM `{$p}mundane_design`
             WHERE hero_gradient IS NOT NULL AND hero_gradient <> ''
             GROUP BY hero_gradient ORDER BY c DESC, hero_gradient ASC"
        );

        return array(
            'kpis' => array(
                self::kpi('Custom nameplate color', $dColorPrimary, $this->activePlayers(), $this->pctOfPlayers($dColorPrimary), 'players with color_primary set'),
                self::kpi('Name prefix', $dPrefix, $this->activePlayers(), $this->pctOfPlayers($dPrefix), 'players with name_prefix set'),
                self::kpi('Name suffix', $dSuffix, $this->activePlayers(), $this->pctOfPlayers($dSuffix), 'players with name_suffix set'),
                self::kpi('Pride gradient', $dGradient, $this->activePlayers(), $this->pctOfPlayers($dGradient), 'players with hero_gradient set'),
                self::kpi('Custom font', $dFont, $this->activePlayers(), $this->pctOfPlayers($dFont), 'players with name_font set'),
                self::kpi('Pronunciation guide', $dPronunciation, $this->activePlayers(), $this->pctOfPlayers($dPronunciation), 'players with pronunciation_guide set'),
                self::kpi('Custom About text', $dAbout, $this->activePlayers(), $this->pctOfPlayers($dAbout), 'players with about_persona or about_story set'),
                self::kpi('Any design row', $this->playersWithDesign(), $this->activePlayers(), $this->pctOfPlayers($this->playersWithDesign()), 'players with a profile design record'),
            ),
            'charts' => array(
                self::chart('rfu-font', 'bar', 'Nameplate font adoption', $fontBreak, 'Players'),
                self::chart('rfu-belt', 'pie', 'Belt display choice', $beltBreak, 'Players'),
                self::chart('rfu-gradient', 'bar', 'Pride gradient adoption', $gradientBreak, 'Players'),
            ),
        );
    }

    private function cardViewerFonts(): array
    {
        $p = DB_PREFIX;

        [$basicFonts, $dyslexiaFonts] = $this->tally("`{$p}mundane`", array(
            // --- accessibility fonts (ork_mundane) -------------------------------
            self::rows("basic_fonts = 1"),
            self::rows("dyslexia_fonts = 1"),
        ));
        return array(
            'kpis' => array(
                self::kpi('Basic fonts enabled', $basicFonts, $this->activePlayers(), $this->pctOfPlayers($basicFonts), 'players with basic_fonts on'),
                self::kpi('Dyslexia fonts enabled', $dyslexiaFonts, $this->activePlayers(), $this->pctOfPlayers($dyslexiaFonts), 'players with dyslexia_fonts on'),
            ),
            'charts' => array(),
        );
    }

    private function cardMilestones(): array
    {
        $p = DB_PREFIX;

        [$milestoneTotal, $milestoneUsers] = $this->tally("`{$p}player_milestones`", array(
            // --- personal milestones (ork_player_milestones) ---------------------
            self::rows(),
            self::distinct('mundane_id'),
        ));
        $milestoneAvg = ($milestoneUsers > 0) ? round($milestoneTotal / $milestoneUsers, 1) : 0;
        return array(
            'kpis' => array(
                self::kpi('Total milestones', $milestoneTotal, null, null, 'rows in player milestones'),
                self::kpi('Players using milestones', $milestoneUsers, $this->activePlayers(), $this->pctOfPlayers($milestoneUsers), 'distinct players with a milestone'),
                self::kpi('Avg per adopting player', $milestoneAvg, null, null, 'milestones / adopting player'),
            ),
            'charts' => array(),
        );
    }

    private function cardRecSeconds(): array
    {
        $p = DB_PREFIX;

        [$secTotal, $secRecs, $secSupporters, $secNotes] = $this->tally("`{$p}recommendation_seconds`", array(
            // --- recommendation seconds (ork_recommendation_seconds) -------------
            self::rows("deleted_at IS NULL"),
            self::distinct('recommendations_id', "deleted_at IS NULL"),
            self::distinct('supporter_mundane_id', "deleted_at IS NULL"),
            self::rows("deleted_at IS NULL AND notes IS NOT NULL AND notes <> ''"),
        ));
        $secPctOfRecs = ($this->openRecommendations() > 0)
            ? round(($secRecs / $this->openRecommendations()) * 100, 1)
            : null;
        return array(
            'kpis' => array(
                self::kpi('Active seconds', $secTotal, null, null, 'non-deleted seconds'),
                self::kpi('Recommendations seconded', $secRecs, null, null, 'distinct recommendations with a second'),
                self::kpi('Unique seconders', $secSupporters, null, null, 'distinct supporting members'),
                self::kpi('Seconds with a note', $secNotes, null, null, 'seconds carrying a written note'),
                self::kpi('Recs with >=1 second', $secRecs, $this->openRecommendations(), $secPctOfRecs, 'share of active recommendations seconded'),
            ),
            'charts' => array(),
        );
    }

    private function cardRecActivity(): array
    {
        $p = DB_PREFIX;

        // --- recommendation activity: before vs after Mask -------------------
        // ork_recommendations.date_recommended (active rows only). Window math per
        // recon (see impact()); Mask released 2026-05-13.
        $maskDate  = '2026-05-13';
        $recImpact = $this->impact('recommendations', 'date_recommended', $maskDate, 'deleted_at IS NULL');

        return array(
            'kpis' => array(
                self::kpi(
                    'Award recs / month',
                    round($recImpact['afterPerMonth'], 1),
                    null,
                    null,
                    'avg award recommendations per month since 3.5.2 (was ' . $recImpact['beforePerMonth'] . '/mo)',
                    $recImpact['delta'],
                    $recImpact['deltaDir']
                ),
            ),
            'charts' => array(
                array(
                    'id'         => 'rfu-impact-mask',
                    'type'       => 'column',
                    'title'      => 'Award recommendations / month: before vs after 3.5.2',
                    'categories' => array('Award recommendations'),
                    'series'     => array(
                        array(
                            'name' => 'Avg/mo before (180d)',
                            'data' => array(round($recImpact['beforePerMonth'], 1)),
                        ),
                        array(
                            'name' => 'Avg/mo after',
                            'data' => array(round($recImpact['afterPerMonth'], 1)),
                        ),
                    ),
                ),
            ),
        );
    }

    private function cardEventRsvp(): array
    {
        $p = DB_PREFIX;


        [$rsvpTotal, $rsvpUsers, $rsvpGoing, $rsvpInterested] = $this->tally("`{$p}event_rsvp`", array(
            // --- event RSVP (ork_event_rsvp) -------------------------------------
            self::rows(),
            self::distinct('mundane_id'),
            self::rows("status = 'going'"),
            self::rows("status = 'interested'"),
        ));
        $rsvpBreak = $this->breakdown(
            "SELECT status AS k, COUNT(*) AS c FROM `{$p}event_rsvp`
             WHERE status IS NOT NULL AND status <> ''
             GROUP BY status ORDER BY c DESC, status ASC"
        );

        // Show rate: 'going' RSVPs to past dates, and how many of those players signed in
        // at that same date. An event that was cancelled or postponed did not happen, so
        // nobody who said they were going counts as a no-show.
        $nowStr = date('Y-m-d H:i:s');
        [$showGoingPast, $showAttended] = $this->tally(
            "`{$p}event_rsvp` rsvp
             JOIN `{$p}event_calendardetail` cd ON cd.event_calendardetail_id = rsvp.event_calendardetail_id
             WHERE rsvp.status = 'going' AND cd.event_start <= '{$nowStr}' AND cd.occurrence_status = 'scheduled'",
            array(
                self::rows(),
                self::rows("EXISTS (SELECT 1 FROM `{$p}attendance` att WHERE att.mundane_id = rsvp.mundane_id AND att.event_calendardetail_id = cd.event_calendardetail_id)"),
            )
        );
        $showNoShow   = max(0, $showGoingPast - $showAttended);
        $showRatePct  = ($showGoingPast > 0)
            ? round(100.0 * $showAttended / $showGoingPast, 2)
            : null;

        return array(
            'kpis' => array(
                self::kpi('Total RSVPs', $rsvpTotal, null, null, 'rows in event RSVP'),
                self::kpi('Unique RSVPers', $rsvpUsers, $this->activePlayers(), $this->pctOfPlayers($rsvpUsers), 'distinct players who RSVPed'),
                self::kpi("RSVP'd Going", $rsvpGoing, null, null, "RSVPs with status 'going'"),
                self::kpi("RSVP'd Interested", $rsvpInterested, null, null, "RSVPs with status 'interested'"),
                self::kpi(
                    'RSVP show rate',
                    $showAttended,
                    $showGoingPast,
                    $showRatePct,
                    "players who said they were going and signed in at that event date; cancelled and postponed events are left out",
                    null,
                    null,
                    "of 'going' RSVPs showed up"
                ),
            ),
            'charts' => array(
                self::chart('rfu-rsvp', 'pie', 'RSVP status', $rsvpBreak, 'RSVPs'),
                array(
                    'id'         => 'rfu-rsvp-show',
                    'type'       => 'pie',
                    'title'      => "Attended vs no-show ('going' RSVPs)",
                    'categories' => array('Attended', 'No-show'),
                    'data'       => array($showAttended, $showNoShow),
                ),
            ),
        );
    }

    private function cardHeraldry(): array
    {
        $p = DB_PREFIX;


        // --- heraldry adoption -----------------------------------------------
        $playerHeraldry = $this->scalar(
            "SELECT COUNT(*) AS c FROM `{$p}mundane` WHERE has_heraldry = 1"
        );
        [$eventHeraldry, $eventBanner] = $this->tally("`{$p}event`", array(
            self::rows("has_heraldry = 1"),
            self::rows("has_banner = 1"),
        ));
        return array(
            'kpis' => array(
                self::kpi('Players with heraldry', $playerHeraldry, $this->activePlayers(), $this->pctOfPlayers($playerHeraldry), 'players with has_heraldry on'),
                self::kpi('Events with heraldry', $eventHeraldry, null, null, 'events with has_heraldry on'),
                self::kpi('Events with a banner', $eventBanner, null, null, 'events with has_banner on'),
            ),
            'charts' => array(),
        );
    }

    private function cardWeeklyRecap(): array
    {
        $p = DB_PREFIX;

        // --- weekly recap ----------------------------------------------------
        $recapWeeks = $this->scalar(
            "SELECT COUNT(*) AS c FROM `{$p}weekly_recap`"
        );
        return array(
            'kpis' => array(
                self::kpi('Weeks computed', $recapWeeks, null, null, 'rows in weekly recap'),
            ),
            'charts' => array(),
        );
    }

    private function cardAwareness(): array
    {
        $p = DB_PREFIX;

        // --- feature awareness (What's New) ----------------------------------
        $awarenessBreak = $this->breakdown(
            "SELECT version AS k, COUNT(DISTINCT mundane_id) AS c FROM `{$p}whats_new_seen`
             WHERE version IS NOT NULL AND version <> ''
             GROUP BY version ORDER BY version DESC"
        );
        // latest version = max version string; its distinct-player count.
        $latestVersion = '';
        $latestSeen = 0;
        foreach ($awarenessBreak as $row) {
            if ($latestVersion === '' || strcmp($row['k'], $latestVersion) > 0) {
                $latestVersion = $row['k'];
                $latestSeen = (int)$row['c'];
            }
        }
        return array(
            'kpis' => array(
                self::kpi(
                    'Saw latest (' . ($latestVersion !== '' ? $latestVersion : 'n/a') . ')',
                    $latestSeen,
                    $this->activePlayers(),
                    $this->pctOfPlayers($latestSeen),
                    'distinct players who saw the newest What\'s New'
                ),
            ),
            'charts' => array(
                self::chart('rfu-awareness', 'bar', 'Players who viewed each What\'s-New version', $awarenessBreak, 'Players'),
            ),
        );
    }

    private function cardActivityImpact(): array
    {
        $p = DB_PREFIX;

        // --- activity impact: before vs after the Dragon redesign ------------
        // Events use ork_event_calendardetail.event_start (the scheduled date);
        // RSVPs use ork_event_rsvp.modified. Window math per recon (see impact()).
        $dragonDate = '2026-04-02';
        $evtImpact  = $this->impact('event_calendardetail', 'event_start', $dragonDate);
        $rsvpImpact = $this->impact('event_rsvp', 'modified', $dragonDate);

        return array(
            'kpis' => array(
                self::kpi(
                    'Events scheduled / month',
                    round($evtImpact['afterPerMonth'], 1),
                    null,
                    null,
                    'avg events scheduled per month since 3.5.0 (was ' . $evtImpact['beforePerMonth'] . '/mo)',
                    $evtImpact['delta'],
                    $evtImpact['deltaDir']
                ),
                self::kpi(
                    'Event RSVPs / month',
                    round($rsvpImpact['afterPerMonth'], 1),
                    null,
                    null,
                    'avg RSVPs per month since 3.5.0 (was ' . $rsvpImpact['beforePerMonth'] . '/mo)',
                    $rsvpImpact['delta'],
                    $rsvpImpact['deltaDir']
                ),
            ),
            'charts' => array(
                array(
                    'id'         => 'rfu-impact-dragon',
                    'type'       => 'column',
                    'title'      => 'Monthly activity: before vs after 3.5.0',
                    'categories' => array('Events scheduled', 'Event RSVPs'),
                    'series'     => array(
                        array(
                            'name' => 'Avg/mo before (180d)',
                            'data' => array(
                                round($evtImpact['beforePerMonth'], 1),
                                round($rsvpImpact['beforePerMonth'], 1),
                            ),
                        ),
                        array(
                            'name' => 'Avg/mo after',
                            'data' => array(
                                round($evtImpact['afterPerMonth'], 1),
                                round($rsvpImpact['afterPerMonth'], 1),
                            ),
                        ),
                    ),
                ),
            ),
        );
    }

    private function cardScrolleryPrints(): array
    {
        $p = DB_PREFIX;

        [$prints, $recipients, $selfServe, $officers, $awardsPrinted, $awardPrints] = $this->tally("`{$p}scroll_print`", array(
            // --- Certificates printed ---------------------------------------------
            self::rows(),
            self::distinct('mundane_id', "mundane_id > 0"),
            self::distinct('printed_by_id', "awards_id IS NOT NULL AND printed_by_id = mundane_id"),
            self::distinct('printed_by_id', "printed_by_id <> mundane_id"),
            self::distinct('awards_id', "awards_id IS NOT NULL"),
            self::rows("awards_id IS NOT NULL"),
        ));
        // scope_id is a PARK id on park rows, so the kingdom resolves through the park.
        $issuingKingdomFrom = "`{$p}scroll_print` sp
               LEFT JOIN `{$p}park` pk ON sp.scope_type = 'park' AND pk.park_id = sp.scope_id
               JOIN `{$p}kingdom` k ON k.active = 'Active'
                AND k.kingdom_id = IF(sp.scope_type = 'park', pk.kingdom_id, sp.scope_id)
              WHERE sp.scope_type IN ('park', 'kingdom')";
        $kingdoms = $this->scalar("SELECT COUNT(DISTINCT k.kingdom_id) AS c FROM {$issuingKingdomFrom}");
        $parks    = $this->scalar(
            "SELECT COUNT(DISTINCT pk.park_id) AS c
               FROM `{$p}scroll_print` sp
               JOIN `{$p}park` pk ON pk.park_id = sp.scope_id AND pk.active = 'Active'
              WHERE sp.scope_type = 'park'"
        );
        $routeBreak = $this->breakdown(
            "SELECT CASE
                        WHEN court_award_id > 0 THEN 'A court run'
                        WHEN awards_id IS NULL THEN 'The composer'
                        WHEN printed_by_id = mundane_id THEN 'A player''s own record'
                        ELSE 'An officer, from the award record'
                    END AS k, COUNT(*) AS c
               FROM `{$p}scroll_print`
              GROUP BY k ORDER BY c DESC"
        );
        // Named as the Scrollery names them, not by their art folder.
        $orderBreak = $this->breakdown(
            "SELECT CASE order_id
                        WHEN 'hunter'  THEN 'Archery'
                        WHEN 'griffon' THEN 'Griffin'
                        WHEN 'jovious' THEN 'Jovius'
                        WHEN 'custom'  THEN 'Custom scroll'
                        ELSE CONCAT(UPPER(LEFT(order_id, 1)), SUBSTRING(order_id, 2))
                    END AS k, COUNT(*) AS c
               FROM `{$p}scroll_print`
              WHERE order_id <> ''
              GROUP BY k ORDER BY c DESC"
        );
        $monthBreak = $this->breakdown(
            "SELECT DATE_FORMAT(MIN(printed_at), '%b %Y') AS k, COUNT(*) AS c
               FROM `{$p}scroll_print`
              WHERE printed_at >= DATE_SUB(CURDATE(), INTERVAL 12 MONTH)
              GROUP BY DATE_FORMAT(printed_at, '%Y-%m') ORDER BY MIN(printed_at) ASC"
        );
        return array(
            'kpis' => array(
                self::kpi('Certificates sent to print', $prints, null, null, 'counted when the print page opens, so a cancelled print dialog still counts'),
                self::kpi('Players with a certificate', $recipients, null, null, 'distinct recipients of at least one printed certificate'),
                self::kpi('Players printing their own', $selfServe, $this->activePlayers(), $this->pctOfPlayers($selfServe), 'distinct players who printed a certificate from their own record'),
                self::kpi('Officers printing for others', $officers, null, null, 'distinct people who printed a certificate for someone else'),
                self::kpi('Award records printed', $awardsPrinted, null, null, number_format($awardPrints - $awardsPrinted) . ' further prints were repeats of an award already printed'),
                self::kpi('Kingdoms issuing scrolls', $kingdoms, $this->activeKingdoms(), $this->pctOfKingdoms($kingdoms), 'active kingdoms named as the issuer, directly or through one of their parks', null, null, 'of active kingdoms'),
                self::kpi('Parks issuing scrolls', $parks, $this->activeParks(), self::share($parks, $this->activeParks()), 'active parks named as the issuer', null, null, 'of active parks'),
            ),
            'charts' => array(
                self::chart('rfu-scroll-month', 'column', 'Certificates by month (last 12 months)', $monthBreak, 'Certificates'),
                self::chart('rfu-scroll-route', 'pie', 'Where certificates were printed from', $routeBreak, 'Certificates'),
                self::chart('rfu-scroll-order', 'bar', 'Certificates by order', $orderBreak, 'Certificates'),
            ),
            'links' => array(
                $this->kingdomTile(
                    'Kingdoms issuing scrolls',
                    "SELECT k.kingdom_id, k.name, COUNT(*) AS c
                       FROM {$issuingKingdomFrom}
                      GROUP BY k.kingdom_id, k.name ORDER BY c DESC, k.name ASC",
                    'certificate',
                    'certificates'
                ),
            ),
        );
    }

    private function cardScrolleryCourts(): array
    {
        $p = DB_PREFIX;

        // --- Scrollery at court -----------------------------------------------
        // A printed line usually moves on to Complete, so scroll_status alone would
        // lose every court that finished the job. The log is what keeps it counted.
        $marked      = (int)Court::SCROLL_SCROLLERY;
        $printedLine = "SELECT DISTINCT court_award_id FROM `{$p}scroll_print` WHERE court_award_id > 0";
        $linesLive   = "`{$p}court_award` ca
               JOIN `{$p}court` c ON c.court_id = ca.court_id
               LEFT JOIN ({$printedLine}) pl ON pl.court_award_id = ca.court_award_id
              WHERE ca.status <> 'cancelled'";
        $linesPrinted = $this->scalar("SELECT COUNT(*) AS c FROM ({$printedLine}) lines_printed");
        // Lines with a decided scroll: Pending is the default, so counting it would
        // measure courts that do not track scrolls at all, and Not Needed needs none.
        $decided = implode(',', array_map('intval', array(Court::SCROLL_ASSIGNED, Court::SCROLL_COMPLETE, Court::SCROLL_SCROLLERY, Court::SCROLL_IN_PROGRESS)));
        [$courtsUsing, $courtsPrinted, $linesWaiting, $linesDecided, $linesScrollery] = $this->tally($linesLive, array(
            self::distinct('ca.court_id', "ca.scroll_status = {$marked} OR pl.court_award_id IS NOT NULL"),
            self::distinct('ca.court_id', 'pl.court_award_id IS NOT NULL'),
            self::rows("ca.scroll_status = {$marked}"),
            self::rows("ca.scroll_status IN ({$decided}) OR pl.court_award_id IS NOT NULL"),
            self::rows("ca.scroll_status = {$marked} OR pl.court_award_id IS NOT NULL"),
        ));
        [$parkHosted, $kingdomAtPark] = $this->tally("`{$p}court`", array(
            self::rows("park_id > 0"),
            self::rows("park_id > 0 AND issued_by = 'kingdom'"),
        ));

        // Labels and order come from the one definition the planner itself draws from.
        $statusCounts = array();
        foreach ($this->breakdown(
            "SELECT ca.scroll_status AS k, COUNT(*) AS c
               FROM `{$p}court_award` ca
               JOIN `{$p}court` c ON c.court_id = ca.court_id
              WHERE ca.status <> 'cancelled'
              GROUP BY ca.scroll_status"
        ) as $row) {
            $statusCounts[(int)$row['k']] = $row['c'];
        }
        $statusBreak = array();
        foreach (Court::trackingStatusDefinitions()['scroll'] as $status) {
            $statusBreak[] = array('k' => $status['label'], 'c' => $statusCounts[$status['value']] ?? 0);
        }

        return array(
            'kpis' => array(
                self::kpi('Courts using Scrollery Print', $courtsUsing, $this->courts(), self::share($courtsUsing, $this->courts()), 'courts with a line set to Scrollery Print now, or one printed from the planner', null, null, 'of courts planned'),
                self::kpi('Courts that printed from the planner', $courtsPrinted, $courtsUsing, self::share($courtsPrinted, $courtsUsing), 'courts with at least one line printed in a court run', null, null, 'of courts using Scrollery Print'),
                self::kpi('Court lines printed', $linesPrinted, null, null, 'distinct court lines printed, however many times each was reprinted'),
                self::kpi('Court lines waiting at Scrollery Print', $linesWaiting, null, null, 'lines still set to Scrollery Print; a line leaves this count once marked Complete'),
                self::kpi('Court scrolls going through Scrollery', $linesScrollery, $linesDecided, self::share($linesScrollery, $linesDecided), 'of lines with a decided scroll, leaving out Pending and Not Needed', null, null, 'of decided court scrolls'),
                self::kpi('Kingdom Courts held at a park', $kingdomAtPark, $parkHosted, self::share($kingdomAtPark, $parkHosted), 'park-hosted courts given from the kingdom', null, null, 'of courts held at a park'),
            ),
            'charts' => array(
                self::chart('rfu-scroll-status', 'bar', 'Court scrolls by status', $statusBreak, 'Court lines'),
            ),
        );
    }

    private function cardScrolleryDesign(): array
    {
        $p = DB_PREFIX;

        [$prints, $customScrolls, $composed] = $this->tally("`{$p}scroll_print`", array(
            self::rows(),
            // --- Custom scrolls and design ----------------------------------------
            // recipe_json holds a 'design' key only when the design differs from the default.
            // Booleans go through JSON_EXTRACT: JSON_VALUE gives 1 for true on current MariaDB.
            self::rows("order_id = 'custom'"),
            self::rows("awards_id IS NULL AND court_award_id IS NULL"),
        ));
        $hasDesign = "recipe_json <> '' AND JSON_EXISTS(recipe_json, '$.design')";
        $designed  = $this->scalar("SELECT COUNT(*) AS c FROM `{$p}scroll_print` WHERE {$hasDesign}");
        $choices   = array(
            'Custom border'    => "JSON_EXTRACT(recipe_json, '$.design.customBorder') = 'true'",
            'Custom ribbon'    => "JSON_EXTRACT(recipe_json, '$.design.customRibbon') = 'true'",
            'Heraldry layout'  => "JSON_VALUE(recipe_json, '$.design.heraldryLayout') IN ('overlap', 'flank', 'seals')",
            'Signature stamp'  => "JSON_EXTRACT(recipe_json, '$.design.heraldryStamp') = 'true'",
            'Draw In Heraldry' => "JSON_VALUE(recipe_json, '$.design.drawIn') IN ('heater', 'circle')",
        );
        $choiceSql = array();
        foreach ($choices as $label => $test) {
            $choiceSql[] = "SELECT '{$label}' AS k, COUNT(*) AS c FROM `{$p}scroll_print` WHERE {$hasDesign} AND {$test}";
        }
        $choiceBreak = $this->breakdown(implode(' UNION ALL ', $choiceSql) . ' ORDER BY c DESC');
        $sourceBreak = $this->breakdown(
            "SELECT CASE JSON_VALUE(recipe_json, '$.design.heraldrySource')
                        WHEN 'kingdom' THEN 'Kingdom arms'
                        WHEN 'park'    THEN 'Park arms'
                        ELSE 'Recipient\'s arms'
                    END AS k, COUNT(*) AS c
               FROM `{$p}scroll_print`
              WHERE {$hasDesign}
                AND JSON_VALUE(recipe_json, '$.design.heraldrySource') IN ('kingdom', 'park', 'persona')
              GROUP BY k ORDER BY c DESC"
        );
        return array(
            'kpis' => array(
                self::kpi('Custom scrolls printed', $customScrolls, $prints, self::share($customScrolls, $prints), 'Custom Award and Custom Title scrolls', null, null, 'of certificates'),
                self::kpi('New scrolls composed', $composed, $prints, self::share($composed, $prints), 'printed from the composer rather than from an award or court line', null, null, 'of certificates'),
                self::kpi('Prints with a customized design', $designed, $prints, self::share($designed, $prints), 'changed the heraldry source, border, ribbon or layout', null, null, 'of certificates'),
            ),
            'charts' => array(
                self::chart('rfu-scroll-design', 'bar', 'Design choices used', $choiceBreak, 'Certificates'),
                self::chart('rfu-scroll-heraldry', 'pie', 'Heraldry source, when one was chosen', $sourceBreak, 'Certificates'),
            ),
        );
    }

    private function cardAccountHelper(): array
    {
        $p = DB_PREFIX;

        [$acrIssued, $acrOpen, $acrExpired, $acrIssuers] = $this->tally("`{$p}account_recovery`", array(
            // --- Account Helper (in-person QR account recovery, 2026-12-16) ----------
            // Codes live in ork_account_recovery, which prunes itself: issuing a new
            // code deletes the player's open one, and their spent or expired codes go a
            // day later. Redeems are permanent in ork_danger_audit, so every "recovered"
            // figure reads from there and only the code counts are a floor.
            self::rows(),
            self::rows("used_at IS NULL AND expires_at > NOW()"),
            self::rows("used_at IS NULL AND expires_at <= NOW()"),
            self::distinct('created_by'),
        ));
        $acrAudit   = "`{$p}danger_audit` da WHERE da.method_call = 'AccountRecovery::Redeem'";
        [$acrRedeems, $acrPlayers, $acrOfficers, $acrGainedEmail, $acrNewUsername, $acrSignedIn] = $this->tally($acrAudit, array(
            self::rows(),
            self::distinct('da.entity_id'),
            self::distinct('da.by_whom_id', 'da.by_whom_id > 0'),
            self::rows("JSON_VALUE(da.parameters, '$.EmailChanged') = '1' AND COALESCE(JSON_VALUE(da.prior_state, '$.Email'), '') = ''"),
            self::rows("JSON_VALUE(da.parameters, '$.UsernameChanged') = '1'"),
            self::rows("JSON_VALUE(da.parameters, '$.LoggedIn') = '1'"),
        ));
        $acrKingdoms = $this->scalar(
            "SELECT COUNT(DISTINCT m.kingdom_id) AS c
               FROM `{$p}danger_audit` da
               JOIN `{$p}mundane` m ON m.mundane_id = da.entity_id
               JOIN `{$p}kingdom` k ON k.kingdom_id = m.kingdom_id AND k.active = 'Active'
              WHERE da.method_call = 'AccountRecovery::Redeem'"
        );
        $acrMonthBreak = $this->breakdown(
            "SELECT DATE_FORMAT(MIN(da.modified_at), '%b %Y') AS k, COUNT(*) AS c
               FROM {$acrAudit}
                AND da.modified_at >= DATE_SUB(CURDATE(), INTERVAL 12 MONTH)
              GROUP BY DATE_FORMAT(da.modified_at, '%Y-%m') ORDER BY MIN(da.modified_at) ASC"
        );
        return array(
            'kpis' => array(
                self::kpi('Accounts recovered', $acrRedeems, null, null, 'codes scanned and saved, from the permanent audit log'),
                self::kpi('Players recovered', $acrPlayers, $this->activePlayers(), $this->pctOfPlayers($acrPlayers), 'distinct players who got back into the ORK this way'),
                self::kpi('Gained an email address', $acrGainedEmail, $acrRedeems, self::share($acrGainedEmail, $acrRedeems), 'recoveries where the account had no email before, so the forgot-password email could not have reached them', null, null, 'of recoveries'),
                self::kpi('Picked a new username', $acrNewUsername, $acrRedeems, self::share($acrNewUsername, $acrRedeems), 'recoveries where the player changed their username as well', null, null, 'of recoveries'),
                self::kpi('Signed in on the spot', $acrSignedIn, $acrRedeems, self::share($acrSignedIn, $acrRedeems), 'recoveries that ended with the phone signed in; the rest were suspended or penalty-box players who got credentials only', null, null, 'of recoveries'),
                self::kpi('Officers who have recovered someone', $acrOfficers, null, null, 'distinct officers credited with a completed recovery'),
                self::kpi('Kingdoms where it has been used', $acrKingdoms, $this->activeKingdoms(), $this->pctOfKingdoms($acrKingdoms), 'by the recovered player\'s current kingdom', null, null, 'of active kingdoms'),
                self::kpi('Codes issued', $acrIssued, null, null, 'a floor: a replaced code is deleted at once and a spent or expired one a day after that player\'s next code'),
                self::kpi('Codes that expired unscanned', $acrExpired, null, null, 'issued but never used within 15 minutes, as far as the table still shows; ' . number_format($acrOpen) . ' open right now'),
                self::kpi('Officers who have issued a code', $acrIssuers, null, null, 'distinct officers with a code still on record, including tries that were never scanned'),
            ),
            'charts' => array(
                self::chart('rfu-acr-month', 'column', 'Accounts recovered by month (last 12 months)', $acrMonthBreak, 'Recoveries'),
            ),
            'links' => array(
                $this->kingdomTile(
                    'Kingdoms using Account Helper',
                    "SELECT k.kingdom_id, k.name, COUNT(*) AS c
                       FROM `{$p}danger_audit` da
                       JOIN `{$p}mundane` m ON m.mundane_id = da.entity_id
                       JOIN `{$p}kingdom` k ON k.kingdom_id = m.kingdom_id AND k.active = 'Active'
                      WHERE da.method_call = 'AccountRecovery::Redeem'
                      GROUP BY k.kingdom_id, k.name ORDER BY c DESC, k.name ASC",
                    'recovery',
                    'recoveries'
                ),
            ),
        );
    }
}

/** A card's query did not run: a missing table or column, or a database error. */
class ReleaseUtilizationQueryFailed extends RuntimeException
{
}
