<?php

require_once __DIR__ . '/imp_page.php';

/**
 * Controller_ImpPrint — Print Studio page routes (IMP suite module 'print').
 *
 * Route=ImpPrint[/index]            no scope: the viewer's first Print page, else the Marketing landing
 * Route=ImpPrint/index/{scope}      the studio (page 'make')
 * Route=ImpPrint/designs/{scope}    the scope's saved designs (page 'designs') and the
 *                                   templates from above ($Templates)
 *
 * {scope} is one route segment: 'a' (Amtgard), 'k{id}' or 'p{id}'. Every
 * other input is a query parameter (spec §7.1), read here only for its shape:
 *
 *   design, template, event, detail, photo, occ   integers (0 = absent)
 *   job                                          an ImpPrint::JOBS key, else ''
 *   format, then product                         an ImpPrint::PRODUCTS key, else '' (Plan Ruling P14:
 *                                                a non-empty format wins even when it is not a key)
 *   from                                         'studio' (an Image Studio handoff is waiting), else ''
 *   plan, photo                                  also drive the shell's context chip (impContext)
 *   plan, replace                                the Planner handoff ($PlanHandoff, Model_ImpPrint::print_plan)
 *
 * Both pages go through the shared ImpPage::impGate(). The controller holds
 * no rules: designs, events and photos are read by the page's script through
 * Controller_ImpPrintAjax. Mutations live there too.
 */
class Controller_ImpPrint extends Controller
{
    use ImpPage;

    private const FROM = ['studio'];

    public function __construct($call = null, $id = null)
    {
        parent::__construct($call, $id); // loads Model_ImpPrint into $this->ImpPrint
        $this->impBoot();
    }

    // -----------------------------------------------------------------------
    // index — the studio. No token: the module's landing.
    // -----------------------------------------------------------------------
    public function index($token = null)
    {
        if (trim((string) $token, '/') === '') {
            $this->impLanding('print');
            return;
        }
        $scope = $this->impGate('ImpPrint/index', $token, 'print', 'make');
        if ($scope === null) {
            return;
        }
        $this->impContext($scope, 'print');
        $this->template = '../revised-frontend/ImpPrint_index.tpl';
        $k = (int) $scope['kingdom_id'];
        $p = (int) $scope['park_id'];

        $format = $this->queryStr('format');
        $this->data['Print'] = [
            'Token'    => (string) $scope['token'],
            'Level'    => $p > 0 ? 'park' : ($k > 0 ? 'kingdom' : 'amtgard'),
            'Wordmark' => $this->Imp->access_wordmark($k, $p),
            'QrEnv'    => $this->ImpPrint->print_qr_env(),
            'Open'     => [
                'design'   => $this->queryInt('design'),
                'template' => $this->queryInt('template'),
                'job'      => self::member($this->queryStr('job'), ImpPrint::JOBS),
                'event'    => $this->queryInt('event'),
                'detail'   => $this->queryInt('detail'),
                'photo'    => $this->queryInt('photo'),
                'product'  => self::member($format !== '' ? $format : $this->queryStr('product'), ImpPrint::PRODUCTS),
                'occ'      => $this->queryInt('occ'),
                'from'     => self::member($this->queryStr('from'), self::FROM),
            ],
            'Jobs'     => ImpPrint::JOBS,
            'Products' => ImpPrint::PRODUCTS,
            'Layouts'  => ImpPrint::LAYOUTS,
        ];
        // The chooser's "Start from a template" row: the lib's order (enabled
        // ancestors' templates first, nearest first, then the scope's own).
        $this->data['Templates'] = self::templates($this->ImpPrint->design_templates($k, $p));
        // The Planner's handoff object (spec §7.4 item 3): prefill and the
        // attach buttons. The shell's chip above is for display only.
        $planId = $this->queryInt('plan');
        $this->data['PlanHandoff'] = $planId > 0 ? $this->ImpPrint->print_plan($planId, $k, $p, $this->queryInt('replace')) : null;
    }

    // -----------------------------------------------------------------------
    // designs — the scope's saved designs. No token: the module's landing.
    // -----------------------------------------------------------------------
    public function designs($token = null)
    {
        if (trim((string) $token, '/') === '') {
            $this->impLanding('print');
            return;
        }
        $scope = $this->impGate('ImpPrint/designs', $token, 'print', 'designs');
        if ($scope === null) {
            return;
        }
        $this->template = '../revised-frontend/ImpPrint_designs.tpl';
        $r = $this->ImpPrint->design_list((int) $scope['kingdom_id'], (int) $scope['park_id']);
        if ((int) $r['Status'] !== 0) {
            $this->impDeny('ImpPrint/designs/' . $scope['token'], (string) $r['Error']);
            return;
        }
        $this->data['Designs'] = $r['Designs'];
        $this->data['Templates'] = self::templates($this->ImpPrint->design_templates((int) $scope['kingdom_id'], (int) $scope['park_id']));
    }

    // -----------------------------------------------------------------------
    // Query parameter shapes (private: never a route)
    // -----------------------------------------------------------------------

    private function queryInt(string $key): int
    {
        $v = $_GET[$key] ?? null;
        if (!is_scalar($v) || !preg_match('/^[0-9]{1,10}$/', trim((string) $v))) {
            return 0;
        }
        return max(0, (int) $v);
    }

    private function queryStr(string $key): string
    {
        $v = $_GET[$key] ?? null;
        return is_scalar($v) ? trim((string) $v) : '';
    }

    /** The Templates of a design_templates() reply, without the docs (the pages show names only); [] on a refusal. */
    private static function templates(array $r): array
    {
        if ((int) ($r['Status'] ?? 1) !== 0 || !is_array($r['Templates'] ?? null)) {
            return [];
        }
        return array_map(static function (array $t): array {
            unset($t['Doc']);
            return $t;
        }, array_values(array_filter($r['Templates'], 'is_array')));
    }

    /** $value when it is one of $allowed, else ''. */
    private static function member(string $value, array $allowed): string
    {
        return in_array($value, $allowed, true) ? $value : '';
    }
}
