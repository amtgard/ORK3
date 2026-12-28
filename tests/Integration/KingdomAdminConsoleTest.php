<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * The Kingdom admin console -- the surface Admin::kingdom() and
 * Admin::resetwaivers() both render.
 *
 * Source-text assertions, the same shape as ParkAdminConsoleTest: the console is
 * a template plus inline page script with no PHP surface to call, so short of a
 * browser the only thing checkable is that the right data is assembled, the right
 * things are gated, and the shared partials are consumed rather than re-inlined.
 *
 * Everything pinned here is something the park console already got right and the
 * kingdom console did not, or something a plausible "tidy-up" would put back:
 *   - a second route that assembles the console's data by hand and misses half
 *     of it;
 *   - a destructive tile rendered to people the server will refuse.
 */
final class KingdomAdminConsoleTest extends TestCase
{
    use ReadsSourceFiles;

    private const PAGE       = 'orkui/template/revised-frontend/Admin_kingdom.tpl';
    private const MODALS     = 'orkui/template/revised-frontend/partials/_kingdom_admin_modals.tpl';
    private const EVMODAL    = 'orkui/template/revised-frontend/partials/_event_create_modal.tpl';
    private const CONTROLLER = 'orkui/controller/controller.Admin.php';

    /** The body of one method of controller.Admin.php, comments stripped. */
    private static function method(string $name): string
    {
        $src = self::code(self::CONTROLLER);
        $at  = strpos($src, 'public function ' . $name . '(');
        self::assertNotFalse($at, 'Admin::' . $name . '() not found');

        $open = strpos($src, '{', $at);
        self::assertNotFalse($open, 'Admin::' . $name . '() has no body');

        $depth = 0;
        for ($i = $open, $n = strlen($src); $i < $n; $i++) {
            if ($src[$i] === '{') {
                $depth++;
            } elseif ($src[$i] === '}') {
                $depth--;
                if ($depth === 0) {
                    return substr($src, $open, $i - $open + 1);
                }
            }
        }
        self::fail('Admin::' . $name . '() body is unbalanced');
    }

    /* ─────────────── resetwaivers renders a WHOLE console ───────────── */

    /**
     * Admin::resetwaivers() must DELEGATE the render, never re-assemble it.
     *
     * It used to hand-roll a subset -- kingdom_route + get_kingdom_details +
     * get_park_summary + the auth flags -- and then point $this->template at the
     * revised console. That was right while the template was the small legacy
     * page. Once the route was re-pointed at revised-frontend/Admin_kingdom.tpl it
     * became a half-built page: AdminDashboard, ActiveParkCount, ActivePlayers,
     * TotalAttendance, AdminInfo, CanManageKingdom, IsOrkAdmin and every
     * qualification-test flag are set only by load_kingdom_admin_data(), which
     * this route never called. Every read is ??-guarded, so it rendered rather
     * than fataled -- silently, with a zeroed hero and five modals that open
     * blank. The park arm had the identical shape.
     *
     * Delegating leaves exactly one assembler per console, so the next key added
     * to either cannot be missed here.
     */
    public function testResetWaiversDelegatesTheRender(): void
    {
        $body = self::method('resetwaivers');

        self::assertStringContainsString(
            '$this->kingdom($id);',
            $body,
            'the kingdom arm must delegate to Admin::kingdom(), the one method that '
                . 'assembles that console'
        );
        self::assertStringContainsString(
            '$this->park($id);',
            $body,
            'the park arm must delegate to Admin::park(), the one method that '
                . 'assembles that console'
        );
    }

    /** Corollary: if it delegates, it must not also pick the template itself --
     *  that is the tell that a hand-rolled render has come back. */
    public function testResetWaiversDoesNotPickTheTemplateItself(): void
    {
        $body = self::method('resetwaivers');

        foreach (['Admin_kingdom.tpl', 'Admin_park.tpl'] as $tpl) {
            self::assertStringNotContainsString(
                $tpl,
                $body,
                'Admin::resetwaivers() assigns ' . $tpl . ' directly. The delegate owns '
                    . 'the template; assigning it here means the data assembly has been '
                    . 'duplicated again'
            );
        }
        self::assertStringNotContainsString(
            'get_kingdom_details',
            $body,
            'Admin::resetwaivers() is loading console data again instead of delegating'
        );
        self::assertStringNotContainsString(
            'get_park_summary',
            $body,
            'Admin::resetwaivers() is loading console data again instead of delegating'
        );
    }

    /**
     * The reset's outcome must survive the delegation.
     *
     * Both delegates splat get_kingdom_details() / get_park_info() straight into
     * $this->data, so setting Message before them risks a future payload key of
     * the same name eating the notice. Capture first, re-apply after.
     */
    public function testResetWaiversCarriesItsOutcomeThroughTheDelegate(): void
    {
        $body = self::method('resetwaivers');

        $delegate = strpos($body, '$this->kingdom($id);');
        $restore  = strpos($body, "\$this->data['Message'] = \$_notice;");

        self::assertNotFalse($restore, 'the reset outcome is not re-applied after the delegate');
        self::assertNotFalse($delegate);
        self::assertGreaterThan(
            $delegate,
            $restore,
            'Message must be re-applied AFTER the delegate runs, or the delegate can '
                . 'overwrite it and the officer sees no outcome at all'
        );
        self::assertStringContainsString(
            "\$this->data['Error'] = \$_noticeError;",
            $body,
            'the failure branch of the reset is not carried through the delegate'
        );
    }

    /** ...and the kingdom console must actually RENDER it. The park console has
     *  always had this block; the kingdom one did not, so a message carried
     *  through the delegate would still have been invisible. */
    public function testKingdomConsoleRendersTheOutcomeBanner(): void
    {
        $page = self::code(self::PAGE);

        self::assertStringContainsString(
            '<div class="success-message">',
            $page,
            'the kingdom console never renders $Message, so Admin::resetwaivers() '
                . 'reports its outcome to nobody'
        );
        self::assertStringContainsString(
            '<div class="error-message">',
            $page,
            'the kingdom console never renders $Error'
        );
    }

    /* ──────────────── the destructive tile is gated ─────────────────── */

    /**
     * Reset Waivers is destructive and kingdom-wide, and the server refuses it for
     * anyone without AUTH_KINGDOM/AUTH_EDIT (or global admin). The legacy page
     * gated its equivalent link on $CanResetWaivers; the rebuild dropped the gate,
     * so a viewer admitted by the front door on a qualification-test capability
     * alone was shown a red destructive tile the server would then refuse.
     *
     * set_admin_kingdom_auth_flags() already computes the correctly-scoped flag.
     */
    public function testResetWaiversTileIsGated(): void
    {
        $page = self::code(self::PAGE);

        self::assertMatchesRegularExpression(
            '/if \(!empty\(\$CanResetWaivers\)\).{0,400}?kaOpenModal\(\'ka-ops-overlay\'\)/s',
            $page,
            'the Reset Waivers tile is not gated on $CanResetWaivers'
        );
    }

    /** The kingdom flag is derived at kingdom scope. Sharing the park expression
     *  would authorize the wrong entity entirely. */
    public function testKingdomResetWaiversFlagIsKingdomScoped(): void
    {
        $src = self::code(self::CONTROLLER);

        self::assertStringContainsString(
            "\$this->data['CanResetWaivers'] = \$this->admin_can_reset_waivers(\$uid, 'kingdom', \$kingdomId);",
            $src,
            'the kingdom Reset Waivers flag is no longer derived at kingdom scope'
        );
    }

    /* ─────────── the console can schedule an event / see tournaments ─── */

    /**
     * The legacy kingdom console offered "Schedule an Event"; the rebuild offered
     * nothing, even though partials/_event_create_modal.tpl was written to be
     * shared and the park console already used it.
     */
    public function testScheduleEventTileOpensTheSharedModal(): void
    {
        $page = self::code(self::PAGE);

        self::assertMatchesRegularExpression(
            '/<button class="ka-action-card" onclick="pkOpenEventModal\(\)">/',
            $page,
            'the kingdom console has no Schedule an Event tile'
        );
        self::assertStringNotContainsString(
            'Admin/createevent',
            $page,
            'the tile must open the shared modal, not link to the legacy full-page form'
        );
        self::assertStringNotContainsString(
            'id="pk-event-modal"',
            $page,
            'the console inlines its own copy of the modal instead of including the partial'
        );
    }

    /** The tile is gated on the capability its own endpoint checks. EventAjax/create
     *  with ParkId 0 lands in Event::CreateEvent()'s kingdom branch, which requires
     *  park.event.create at KINGDOM scope with AUTH_CREATE. */
    public function testScheduleEventTileIsGatedOnItsEndpointsCapability(): void
    {
        self::assertMatchesRegularExpression(
            '/if \(!empty\(\$CanCreateEvent\)\).{0,900}?pkOpenEventModal\(\)/s',
            self::code(self::PAGE),
            'the Schedule an Event tile is not gated on $CanCreateEvent'
        );

        self::assertStringContainsString(
            "\$this->data['CanCreateEvent']   = \$uid > 0 && \$this->Authorization->has_permission_or_authority(\$uid, 'park.event.create', 'kingdom', (int)\$id, AUTH_CREATE);",
            self::code(self::CONTROLLER),
            'CanCreateEvent must be park.event.create at KINGDOM scope with AUTH_CREATE -- '
                . 'exactly what Event::CreateEvent() checks for a kingdom-level event'
        );
    }

    /** The console hosts the SAME partial the park console and park profile use,
     *  at kingdom scope (parkId 0). Re-inlining the markup here is how the three
     *  surfaces would drift. */
    public function testTheConsoleHostsTheSharedEventModalAtKingdomScope(): void
    {
        $modals = self::read(self::MODALS);

        self::assertStringContainsString(
            "include __DIR__ . '/_event_create_modal.tpl'",
            $modals,
            'the kingdom console does not include the shared create-event partial'
        );
        self::assertStringContainsString(
            '$evParkId    = 0;',
            $modals,
            'the kingdom console must include the partial with parkId 0, which is what '
                . 'makes EventAjax/create take its kingdom branch'
        );
        self::assertStringContainsString(
            '$evCanCreate = !empty($CanCreateEvent);',
            $modals,
            'the modal markup must be gated on the same flag as the tile that opens it'
        );
    }

    /**
     * The partial's park-only pieces must gate on the SAME thing their script
     * does. "Copy from past event" fetches a park-scoped source list, so its whole
     * script block returns early when EvCreateConfig.parkId is 0 -- leaving, if
     * the markup is not gated too, an expander whose onclick handler was never
     * defined. One click, one ReferenceError.
     */
    public function testCopyFromPastEventIsParkScopeOnly(): void
    {
        $src = self::read(self::EVMODAL);

        self::assertMatchesRegularExpression(
            '/<\?php if \(\$_evParkId > 0\) : \?>\s*\n\s*<div class="pk-cfe-wrap/',
            $src,
            'the copy-from-past-event markup is not gated on park scope, but the script '
                . 'that defines its handlers is (EvCreateConfig.parkId) -- clicking the '
                . 'expander at kingdom scope would throw'
        );
        self::assertStringContainsString(
            'EvCreateConfig.parkId) return;',
            $src,
            'the copy-from-past-event script no longer guards on parkId; the markup gate '
                . 'above is mirroring a guard that has moved'
        );
    }

    /** The "assigned to" hint must name whatever the event is actually assigned
     *  to. At kingdom scope $evParkName is empty, so reading it printed
     *  "assigned to <strong></strong>". */
    public function testAssignmentHintNamesTheActualScope(): void
    {
        $src = self::read(self::EVMODAL);

        self::assertStringContainsString(
            'This event will be assigned to <strong><?= htmlspecialchars($_evScopeName) ?></strong>',
            $src,
            'the assignment hint must read the scope name, not the park name -- at '
                . 'kingdom scope the park name is empty'
        );
        self::assertStringContainsString(
            '$_evScopeName = $_evParkId > 0 ? $_evParkName : (string)($evOrgName ?? \'\');',
            $src,
            '$_evScopeName is not derived from the include scope'
        );
    }

    /** A tile nobody here can use is noise: the retired tournament builder and the two
     *  park actions reserved to the ORK team are not shown to officers at all. */
    public function testTilesNoOfficerCanUseAreNotShown(): void
    {
        $page = self::code(self::PAGE);

        self::assertStringNotContainsString('Create Tournament', $page);
        self::assertStringNotContainsString('Tournament/create', $page);
        self::assertStringNotContainsString('aria-disabled="true"', $page);
        foreach (['CanAddPark' => 'Create Park', 'CanClaimPark' => 'Claim Park'] as $flag => $label) {
            self::assertMatchesRegularExpression(
                '/if \(!empty\(\$' . $flag . '\)\): \?>.{0,400}?' . $label . '/s',
                $page,
                "$label must be gated on \$$flag"
            );
        }
    }

    /** Every form the console offers is filled: its tile and its data share one flag. */
    public function testEachSettingsTileSharesItsGateWithItsData(): void
    {
        $page = self::code(self::PAGE);
        $src  = self::code(self::CONTROLLER);

        foreach (
            [
                'CanEditKingdom'      => ['ka-details-overlay', 'AdminInfo'],
                'CanEditConfig'       => ['ka-config-overlay', 'AdminConfig'],
                'CanManageParkTitles' => ['ka-parktitles-overlay', 'AdminParkTitles'],
                'CanManageAwards'     => ['ka-awards-overlay', 'AdminAwards'],
            ] as $flag => [$overlay, $data]
        ) {
            self::assertMatchesRegularExpression(
                '/if \(!empty\(\$' . $flag . '\)\): \?>\s*<button class="ka-action-card" onclick="kaOpenModal\(\'' . $overlay . '\'\)/',
                $page
            );
            self::assertMatchesRegularExpression(
                '/if \(\$this->data\[\'' . $flag . '\'\][^{]*\{.*?\$this->data\[\'' . $data . '\'\]\s*=/s',
                $src
            );
        }
    }

    /* ──────────── Officer tools from the profiles, now in the console ─────────── */

    /**
     * Bonus Credits and the Court Planner / Recommendations Manager tiles gate on the
     * SAME model methods their destinations use (BonusCreditAjax::options() at kingdom
     * scope; the profile Admin tab and Recommendations::manage()). A re-derived
     * permission check here would be a split gate.
     */
    public function testCourtAndBonusFlagsComeFromTheirModelMethods(): void
    {
        $src = self::code(self::CONTROLLER);
        self::assertMatchesRegularExpression(
            "/\\\$this->data\\['CanManageCourt'\\]\\s*=\\s*\\\$uid > 0 && \\\$this->Court->can_manage\\(\\\$uid, \\(int\\)\\\$id, 0\\)/",
            $src,
            'the kingdom Court tiles must gate on Court::can_manage() at kingdom scope'
        );
        self::assertStringContainsString(
            "\$this->data['CanBonusCredits'] = \$uid > 0 && \$this->can_open_kingdom_bonus_credits(",
            $src
        );
        $base = self::code('system/lib/system/class.Controller.php');
        self::assertMatchesRegularExpression(
            '/BonusCredit->can_define\(\$uid, \'kingdom\', \$kingdomId\)\s*\|\|\s*\$this->BonusCredit->can_grant_in_kingdom\(\$uid, \$kingdomId\)/',
            $base,
            'kingdom Bonus Credits must open for a definer or a granter, as options() does'
        );
    }

    /** The front door admits court and bonus-credit holders, through the shared helper. */
    public function testKingdomStandingAdmitsCourtAndBonusHolders(): void
    {
        $base = self::code('system/lib/system/class.Controller.php');
        $at   = strpos($base, 'function has_kingdom_admin_standing(');
        self::assertNotFalse($at);
        $body = substr($base, $at, (int)strpos($base, 'function has_kingdom_officer_standing(') - $at);
        self::assertStringContainsString('$this->Court->can_manage($uid, $kingdomId, 0)', $body);
        self::assertStringContainsString('can_open_kingdom_bonus_credits($uid, $kingdomId)', $body);
        self::assertStringContainsString('can_manage_kingdom_lifecycle($uid)', $body, 'whoever may retire kingdoms must reach the controls');

        self::assertSame(
            2,
            substr_count(self::code(self::CONTROLLER), '!$this->has_kingdom_admin_standing('),
            'both front doors must ask the base helper, so the nav and the console agree'
        );
    }

    /** Status and sponsor controls ask what KingdomAjax setstatus/setparent ask. */
    public function testLifecycleControlsFollowTheirOwnPermission(): void
    {
        self::assertStringContainsString("'global.kingdom.manage', 'global', 0, AUTH_ADMIN", self::code('system/lib/system/class.Controller.php'));
        $modals = self::code('orkui/template/revised-frontend/partials/_kingdom_admin_modals.tpl');
        self::assertMatchesRegularExpression('/if \(!empty\(\$CanManageLifecycle\)\):\s*\$isActive/', $modals);
        self::assertStringContainsString("!empty(\$CanManageLifecycle) && !empty(\$AdminInfo['IsPrincipality'])", $modals);
        self::assertStringContainsString("!empty(\$CanManageLifecycle) && !empty(\$AdminInfo['IsPrincipality'])", self::code(self::PAGE));
    }

    public function testCourtAndBonusTilesAreGatedAndWired(): void
    {
        $page = self::code(self::PAGE);
        self::assertMatchesRegularExpression(
            '/if \(\$_kaCourt\): \?>\s*<a class="ka-action-card" href="<\?= \$uir \?>Recommendations\/manage\/kingdom\//',
            $page
        );
        self::assertStringContainsString('Kingdom/profile/<?= $kid ?>&amp;tab=courts', $page);
        self::assertMatchesRegularExpression(
            '/if \(\$_kaBonus\): \?>\s*<button class="ka-action-card" onclick="bcOpen\(\)">/',
            $page
        );
        self::assertMatchesRegularExpression(
            "/if \(\\\$_kaBonus\): \?>.*scopeType: 'kingdom'.*_bonus_credit_assets\.tpl/s",
            $page,
            'the Bonus Credits modal must be hosted at kingdom scope, only when the tile is'
        );
    }

    /** Officer-only tiles must not render for someone admitted only for court/bonus. */
    public function testOfficerTilesAreGatedOnOfficerStanding(): void
    {
        $page = self::code(self::PAGE);
        self::assertMatchesRegularExpression(
            '/if \(\$_kaOfficer\): \?>\s*<button class="ka-action-card" onclick="kaOpenModal\(\'ka-createplayer-overlay\'\)">/',
            $page
        );
        self::assertMatchesRegularExpression(
            '/if \(!empty\(\$CanManageKingdomAuth\)\): \?>\s*<a class="ka-action-card" href="<\?= \$uir \?>Admin\/roles\/Kingdom\//',
            $page
        );
    }

    /**
     * The officer wizard says Vacate is immediate, points at Change officer for handing an
     * office on, and treats the viewer's own office specially (master 334f5812f's
     * meaning, carried into the wizard), reloading afterwards because the viewer may
     * have lost the console itself.
     */
    public function testOfficerWizardIsSelfAwareAboutEndingAnOffice(): void
    {
        $mo = self::code('orkui/template/revised-frontend/partials/_manage_officers.tpl');
        self::assertStringContainsString('viewerId: <?= (int)$mo_viewer_id ?>', $mo);
        self::assertStringContainsString("'Vacate your own office?'", $mo);
        self::assertStringContainsString("'Vacate my office'", $mo);
        self::assertStringContainsString('Vacating takes effect immediately', $mo);
        self::assertStringContainsString('use <strong>Change officer</strong> instead', $mo);
        self::assertMatchesRegularExpression('/function moSelfEnded\(.*?location\.reload\(\)/s', $mo);
        self::assertStringContainsString("'Retire your own office?'", $mo);

        $ot = self::code('orkui/template/revised-frontend/partials/_officer_transition.tpl');
        self::assertStringContainsString('window.moSelfEnded(officeName)', $ot);

        self::assertStringContainsString('$mo_viewer_id  = (int)($CurrentUserId ?? 0);', self::code(self::PAGE));
    }

    /* ───────────────────────── house rules ─────────────────────────────────── */

    /** @return array<string, array{0: string}> */
    public static function kingdomSurfaces(): array
    {
        return [
            'page'   => [self::PAGE],
            'modals' => [self::MODALS],
        ];
    }

    /** .tpl files here are plain PHP. Smarty syntax renders literally. */
    #[PHPUnit\Framework\Attributes\DataProvider('kingdomSurfaces')]
    public function testIsPlainPhpNotSmarty(string $rel): void
    {
        $src = self::read($rel);
        self::assertDoesNotMatchRegularExpression(
            '/\{\$[A-Za-z_]/',
            $src,
            $rel . ' uses Smarty-style {$var}; these templates are plain PHP'
        );
    }

    /** Native dialogs freeze the automation harness. */
    #[PHPUnit\Framework\Attributes\DataProvider('kingdomSurfaces')]
    public function testNoNativeDialogs(string $rel): void
    {
        self::assertDoesNotMatchRegularExpression(
            '/(?<![A-Za-z0-9_.$])(confirm|alert|prompt)\(/',
            self::code($rel),
            $rel . ' calls a native dialog'
        );
    }

    /** Templates read controller data; they never reach into the domain. */
    #[PHPUnit\Framework\Attributes\DataProvider('kingdomSurfaces')]
    public function testNoDomainSingletonInTemplates(string $rel): void
    {
        self::assertStringNotContainsString(
            'Ork3::$Lib->',
            self::read($rel),
            $rel . ' calls Ork3::$Lib-> directly'
        );
    }
}
