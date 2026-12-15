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
        $sub = new class extends BattleGameFeatures {
            protected static function flagConstant(string $name): ?string
            {
                return $name === 'card' ? 'BGL_CA_NEVER_DEFINED' : parent::flagConstant($name);
            }
        };
        $this->assertFalse($sub::on('card'));
    }

    public function testOnlyTrueSwitchesAnAdditionOn(): void
    {
        $sub = new class extends BattleGameFeatures {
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

    public function testEveryFlagIsDefinedInTheConfigFilesAndOnlyThereTheyShipOff(): void
    {
        $root = dirname(__DIR__, 2) . '/';
        $dist = (string) file_get_contents($root . 'config.dist.php');
        foreach (BattleGameFeatures::FLAGS as $name => $const) {
            $this->assertMatchesRegularExpression('/define\(\'' . $const . '\', false\);/', $dist, "$const ships off in config.dist.php");
            foreach (['config.dev.php', 'config.test.php'] as $f) {
                $this->assertMatchesRegularExpression('/define\(\'' . $const . '\', \$bglCaOn\);/', (string) file_get_contents($root . $f), "$const in $f");
            }
            $this->assertTrue(defined($const), $const . ' is defined in the test config');
            $this->assertIsBool(constant($const));
        }
        $this->assertStringContainsString("getenv('BGL_CA_OFF') !== '1'", (string) file_get_contents($root . 'config.test.php'));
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
