<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once DIR_UI . 'model/model.Imp.php';
require_once DIR_UI . 'model/model.ImpBrand.php';
require_once DIR_UI . 'controller/controller.ImpBrand.php';

/**
 * Brand's go-live (Task 21): ImpBrand declares SUITE_MODULE and SUITE_PAGES,
 * so Brand is shipped through the real class lookup (no provider seam for
 * 'brand' here), its one nav row is its landing page, the header's quick
 * brand reaches every member through Model_Imp::suite_brand, and a member
 * opens the brand page through the shared gate and gets it rendered.
 * The other providers are forced off so a module built later cannot change
 * the nav.
 *
 * Org tree: kingdom K (IMP on) with park Y. memberY is a member at (K,Y),
 * yOfficer manages Y, stranger has no role.
 */
final class ImpBrandSuiteTest extends TestCase
{
    use ImpBrandFixture;
    use ImpTplRender;

    private const OTHERS_OFF = ['planner' => null, 'print' => null, 'press' => null];

    private int $K = 0;

    private int $Y = 0;

    private int $yOfficer = 0;

    private int $memberY = 0;

    private int $stranger = 0;

    private array $getBackup = [];

    protected function setUp(): void
    {
        $this->setUpFixture();
        $this->getBackup = $_GET;
        $_GET = [];
        ImpSuite::setProviders(self::OTHERS_OFF);

        $this->K = $this->kingdom('brSuK');
        $this->Y = $this->park($this->K, 'brSuY');
        $this->impEnable($this->K);
        $this->yOfficer = $this->player('brSuYO', $this->Y, $this->K);
        $this->officer($this->yOfficer, AUTH_PARK, $this->Y, AUTH_CREATE);
        $this->memberY = $this->player('brSuMY', $this->Y, $this->K);
        $this->stranger = $this->player('brSuS', $this->Y, $this->K);
        $this->pdo->prepare('INSERT INTO ' . DB_PREFIX . "imp_member (kingdom_id, park_id, mundane_id, role, granted_by, granted_at)
                             VALUES (?, ?, ?, 'member', 0, NOW())")->execute([$this->K, $this->Y, $this->memberY]);
    }

    protected function tearDown(): void
    {
        ImpSuite::setProviders(null);
        $_GET = $this->getBackup;
        $this->impBrandCleanup();
        $this->tearDownFixture();
    }

    private function impModelAs(int $uid): Model_Imp
    {
        $m = new Model_Imp();
        $m->session = (object) ['user_id' => $uid];
        return $m;
    }

    private function brandPageAs(int $uid): Controller_ImpBrand
    {
        $c = (new ReflectionClass(Controller_ImpBrand::class))->newInstanceWithoutConstructor();
        $c->session = (object) ['user_id' => $uid];
        $c->Imp = $this->impModelAs($uid);
        $b = new Model_ImpBrand();
        $b->session = (object) ['user_id' => $uid];
        $c->ImpBrand = $b;
        $c->data = ['ImpCsrf' => 'csrf-token-x'];
        return $c;
    }

    // -----------------------------------------------------------------------

    public function testTheProviderConstants(): void
    {
        $this->assertSame('brand', ImpBrand::SUITE_MODULE);
        $this->assertSame(['main' => ['label' => 'Brand', 'icon' => 'fa-palette', 'route' => 'ImpBrand/index']], ImpBrand::SUITE_PAGES);
    }

    public function testBrandIsShippedAndItsNavRouteIsItsLandingPage(): void
    {
        $this->assertTrue(ImpSuite::shipped('brand'));
        $this->assertContains('brand', ImpSuite::shippedKeys());
        $this->assertSame('ImpBrand/index/p7', ImpSuite::route('brand', 'p7'));
        $nav = ImpSuite::buildNav(['token' => 'p7', 'enabled' => true], 'member', false, ImpSuite::shippedKeys(), [], 'brand', 'main');
        $this->assertContains('brand', array_column($nav['Nav'], 'key'));
        $this->assertSame([], $nav['Subnav']);
        $row = $nav['Nav'][array_search('brand', array_column($nav['Nav'], 'key'), true)];
        $this->assertSame(['Brand', 'fa-palette', 'ImpBrand/index/p7', true], [$row['label'], $row['icon'], $row['route'], $row['current']]);

        // Turned off: no Brand row, as for every module but Team.
        $off = ImpSuite::buildNav(['token' => 'p7', 'enabled' => false], 'member', false, ImpSuite::shippedKeys(), [], 'brand', 'main');
        $this->assertNotContains('brand', array_column($off['Nav'], 'key'));
    }

    public function testSuiteBrandReachesTheHeaderThroughTheGate(): void
    {
        $brand = $this->impModelAs($this->memberY)->suite_brand($this->K, $this->Y);
        $this->assertIsArray($brand);
        $this->assertSame(1, $brand['v']);
        $this->assertSame('p' . $this->Y, $brand['scope']['token']);

        $this->assertNull($this->impModelAs($this->stranger)->suite_brand($this->K, $this->Y));
    }

    public function testEveryMembersShellListsBrand(): void
    {
        $suite = new ImpSuite();
        $suite->setActor($this->memberY);
        $a = new ImpAccess();
        $scope = $a->resolveScope(ImpAccess::scopeToken($this->K, $this->Y)) + ['enabled' => true];
        $page = $suite->page($scope, 'member', false, 'home', 'home');
        $this->assertSame('ImpBrand/index/p' . $this->Y, $page['Urls']['brand'] ?? null);
    }

    public function testAMemberOpensTheBrandPageAndItRenders(): void
    {
        $c = $this->brandPageAs($this->memberY);
        $c->index('p' . $this->Y);
        $this->assertStringEndsWith('ImpBrand_index.tpl', (string) $c->template, (string) ($c->data['Error'] ?? ''));
        $this->assertIsArray($c->data['ImpBrand']);

        $html = $this->impRender('ImpBrand_index.tpl', $c->data);
        $this->assertStringContainsString('aria-current="page"', $html);
        $this->assertMatchesRegularExpression('/href="[^"]*ImpBrand\/index\/p' . $this->Y . '"[^>]*aria-current="page"/', $html);
        $this->assertStringContainsString('id="imp-brand-btn"', $html);   // the quick panel is in the header
        $this->assertSame(1, preg_match('/window\.ImpBrandPage = (.*?);<\/script>/s', $html, $m));
        $cfg = json_decode($m[1], true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame(['member', 'p' . $this->Y, 'member'], [$cfg['audience'], $cfg['scope'], $cfg['role']]);
        $this->assertNull($cfg['own']);
        $this->assertStringNotContainsString('Photos may never show anyone under 18.', $html);
    }

    public function testAStrangerIsStillRefused(): void
    {
        $c = $this->brandPageAs($this->stranger);
        $c->index('p' . $this->Y);
        $this->assertStringEndsWith('Imp_denied.tpl', (string) $c->template);
    }
}
