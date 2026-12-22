<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once DIR_UI . 'controller/controller.BattleGameX.php';
require_once DIR_UI . 'controller/controller.BattleGameXAjax.php';
require_once DIR_UI . 'model/model.BattleGameX.php';

/** Phase 9 Task 0: the flags, the slot table and the pinned lists of the shared controllers. */
final class BattleGameFeaturesTest extends TestCase
{
    protected function tearDown(): void
    {
        BattleGameFeatures::override(null);
    }

    public function testAnUnknownNameIsOff(): void
    {
        $this->assertFalse(BattleGameFeatures::on('nope'));
        $this->assertFalse(BattleGameFeatures::on(''));
    }

    public function testAnUndefinedConstantIsOff(): void
    {
        $sub = new class () extends BattleGameFeatures {
            protected static function flagConstant(string $name): ?string
            {
                return $name === 'card' ? 'BGL_CA_NEVER_DEFINED' : parent::flagConstant($name);
            }
        };
        $this->assertFalse($sub::on('card'));
    }

    public function testOnlyTrueSwitchesAnAdditionOn(): void
    {
        $sub = new class () extends BattleGameFeatures {
            protected static function flagConstant(string $name): ?string
            {
                return $name === 'card' ? 'BGL_CA_TEST_STRING' : parent::flagConstant($name);
            }
        };
        if (!defined('BGL_CA_TEST_STRING')) {
            define('BGL_CA_TEST_STRING', '1');   // truthy but not true
        }
        $this->assertFalse($sub::on('card'));
    }

    public function testTheOverrideWinsAndClears(): void
    {
        $before = BattleGameFeatures::on('card');
        BattleGameFeatures::override(['card' => !$before]);
        $this->assertSame(!$before, BattleGameFeatures::on('card'));
        BattleGameFeatures::override(null);
        $this->assertSame($before, BattleGameFeatures::on('card'));
        BattleGameFeatures::allOff();
        foreach (array_keys(BattleGameFeatures::FLAGS) as $n) {
            $this->assertFalse(BattleGameFeatures::on($n), $n);
        }
        $this->assertSame([], BattleGameFeatures::enabled());
    }

    public function testEveryFlagIsDefinedInTheConfigFilesWithItsLaunchValue(): void
    {
        $launch = ['card', 'random', 'runner', 'plan', 'kit'];
        $root = dirname(__DIR__, 2) . '/';
        $dist = (string) file_get_contents($root . 'config.dist.php');
        $dev  = (string) file_get_contents($root . 'config.dev.php');
        $test = (string) file_get_contents($root . 'config.test.php');
        foreach (BattleGameFeatures::FLAGS as $name => $const) {
            $on = in_array($name, $launch, true);
            $this->assertMatchesRegularExpression('/define\(\'' . $const . '\', ' . ($on ? 'true' : 'false') . '\);/', $dist, "$const in config.dist.php");
            $this->assertMatchesRegularExpression('/define\(\'' . $const . '\', ' . ($on ? '\$bglCaOn' : '\$bglCaHeld') . '\);/', $dev, "$const in config.dev.php");
            $this->assertMatchesRegularExpression('/define\(\'' . $const . '\', \$bglCaOn\);/', $test, "$const in config.test.php");
            $this->assertTrue(defined($const), $const . ' is defined in the test config');
            $this->assertIsBool(constant($const));
        }
        $this->assertStringContainsString("\$bglCaHeld = \$bglCaOn && getenv('BGL_CA_HELD') === '1';", $dev);
        $this->assertStringContainsString("getenv('BGL_CA_OFF') !== '1'", $test);
    }

    public function testNothingIsRenderedWhenEveryFlagIsOff(): void
    {
        BattleGameFeatures::allOff();
        $this->assertSame([], BattleGameFeatures::slots());
        foreach (BattleGameFeatures::SLOTS as $slot) {
            $this->assertSame('', BattleGameFeatures::render($slot, ['uid' => 1]), $slot);
        }
        foreach (BattleGameFeatures::PAGES as $page) {
            $this->assertSame([], BattleGameFeatures::clientAddons($page), $page);
            $this->assertSame('', BattleGameFeatures::addonsHtml($page), $page);
        }
    }

    public function testAnUnknownSlotOrPageIsEmpty(): void
    {
        $this->assertSame('', BattleGameFeatures::render('no_such_slot', []));
        $this->assertSame([], BattleGameFeatures::clientAddons('no_such_page'));
    }

    public function testSlotsNeverNameAnUnknownSlotWithEverythingOn(): void
    {
        BattleGameFeatures::override(array_fill_keys(array_keys(BattleGameFeatures::FLAGS), true));
        $this->assertIsArray(BattleGameFeatures::slots());
        foreach (array_keys(BattleGameFeatures::slots()) as $slot) {
            $this->assertContains($slot, BattleGameFeatures::SLOTS, "slot $slot is not in SLOTS");
        }
        foreach (BattleGameFeatures::slots() as $slot => $list) {
            foreach ($list as $fn) {
                $this->assertTrue(is_callable($fn), "a renderer of $slot is not callable");
            }
        }
        foreach (BattleGameFeatures::PAGES as $page) {
            foreach (BattleGameFeatures::clientAddons($page) as $a) {
                $this->assertSame(['name', 'src'], array_slice(array_keys($a), 0, 2));
                $this->assertMatchesRegularExpression('#/default/script/battlegame-x-[a-z-]+\.js\?v=\d+$#', $a['src']);
                $this->assertStringStartsNotWith('javascript:', $a['src']);
            }
        }
    }

    public function testTheSuggestionPanelLoadsTheCardAndRunRowLinksOnlyWhileTheirAdditionsAreOn(): void
    {
        $srcs = static fn () => implode(' ', array_column(BattleGameFeatures::clientAddons('suggest'), 'src'));
        BattleGameFeatures::override(['card' => true, 'runner' => true]);
        $this->assertStringContainsString('/default/script/battlegame-x-card-row.js?v=', $srcs());
        $this->assertStringContainsString('/default/script/battlegame-x-runner-row.js?v=', $srcs());
        BattleGameFeatures::override(['card' => false, 'runner' => true]);
        $this->assertStringNotContainsString('battlegame-x-card-row.js', $srcs());
        $this->assertStringContainsString('battlegame-x-runner-row.js', $srcs());
        BattleGameFeatures::override(['card' => true, 'runner' => false]);
        $this->assertStringContainsString('battlegame-x-card-row.js', $srcs());
        $this->assertStringNotContainsString('battlegame-x-runner-row.js', $srcs());
        foreach (['game_view', 'game_edit', 'library'] as $page) {
            BattleGameFeatures::override(['card' => true, 'runner' => true]);
            $this->assertDoesNotMatchRegularExpression('/-row\.js/', implode(' ', array_column(BattleGameFeatures::clientAddons($page), 'src')), $page);
        }
    }

    public function testAnAdditionHtmlWithAddonsLoadsTheRegistryFirst(): void
    {
        $html = BattleGameFeatures::addonsHtml('game_view');
        if ($html === '') {
            $this->assertSame('', $html);
            return;
        }
        $this->assertStringStartsWith('<script>window.BglAddons = ', $html);
        $this->assertStringContainsString('battlegame-x-slots.js', $html);
        $this->assertStringNotContainsString('</script></script>', $html);
    }

    public function testTheSharedControllersListOnlyKnownFeatures(): void
    {
        $this->assertIsArray(Controller_BattleGameX::ROUTES);
        $this->assertIsArray(Controller_BattleGameXAjax::ACTIONS);
        foreach (Controller_BattleGameXAjax::ACTIONS as $action => $feature) {
            $this->assertMatchesRegularExpression('/^[a-z_]+$/', $action);
            $this->assertArrayHasKey($feature, BattleGameFeatures::FLAGS, "$action -> $feature");
        }
        foreach (Controller_BattleGameX::ROUTES as $route => $feature) {
            $this->assertMatchesRegularExpression('/^[a-z]+$/', $route);
            $this->assertNotSame('view', $route, 'a route called view overrides Controller::view()');
            $this->assertArrayHasKey($feature, BattleGameFeatures::FLAGS, "$route -> $feature");
            $this->assertTrue(method_exists(Controller_BattleGameX::class, $route), "route $route has a method");
        }
        foreach (Controller_BattleGameXAjax::CSRF_EXEMPT as $action) {
            $this->assertArrayHasKey($action, Controller_BattleGameXAjax::ACTIONS, "exempt $action is an action");
        }
    }
}
