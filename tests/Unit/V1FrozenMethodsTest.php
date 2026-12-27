<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__) . '/Support/V1Harness.php';

/**
 * Test double: a class whitelisted on the bridge for these tests. On the day
 * of its "freeze" it had GetThing and Legacy only; GetAddedLater stands for a
 * public method someone adds afterwards.
 */
final class V1FrozenFixture
{
    public function GetThing($request = [])
    {
        return ['Thing' => 'old'];
    }

    public static function Legacy($request = [])
    {
        return 'static';
    }

    public function GetAddedLater($request = [])
    {
        return ['Thing' => 'new'];
    }

    public function helper()
    {
        return 'lower-case names fail the bridge name rule';
    }

    public function Not_Callable()
    {
        return 'underscore names fail the bridge name rule';
    }

    private function Hidden()
    {
        return 'private';
    }
}

final class V1FrozenMethodsTest extends TestCase
{
    /** The fixture class's list as it was generated on its freeze day. */
    private const FROZEN = [
        'classes' => ['v1frozenfixture'],
        'methods' => ['v1frozenfixture/getthing', 'v1frozenfixture/legacy'],
    ];

    protected function setUp(): void
    {
        V1Hooks::setHooks(null);
        V1Hooks::resetContext();
        V1FrozenMethods::reset();
    }

    protected function tearDown(): void
    {
        V1Hooks::setHooks(null);
        V1Hooks::resetContext();
        V1FrozenMethods::reset();
    }

    /** One bridge call with V1FrozenFixture whitelisted and only the given hooks. */
    private static function call(string $call, array $hooks): array
    {
        V1Hooks::setHooks($hooks);
        try {
            return V1Harness::bridge(['call' => $call], ['whitelist' => [...V1Harness::whitelist(), 'V1FrozenFixture']]);
        } finally {
            V1Hooks::setHooks(null);
        }
    }

    public function testGeneratorWouldListTheAddedMethod(): void
    {
        // Proves GetAddedLater is a real endpoint by today's rules: only the freeze stops it.
        $this->assertSame(
            ['classes' => ['v1frozenfixture'], 'methods' => ['v1frozenfixture/getaddedlater', 'v1frozenfixture/getthing', 'v1frozenfixture/legacy']],
            V1FrozenMethods::compute(['V1FrozenFixture'])
        );
        $open = self::call('V1FrozenFixture/GetAddedLater', []);
        $this->assertSame(['Thing' => 'new'], $open['json']['Result'] ?? null, $open['body']);
    }

    public function testAMethodAddedAfterTheFreezeIsRefusedLikeAMissingMethod(): void
    {
        $hook = [new V1FrozenMethods(self::FROZEN)];
        foreach (['GetAddedLater', 'GetAddedLater0', 'GETADDEDLATER'] as $name) {
            $missing = 'NoSuchMethod' . (substr($name, -1) === '0' ? '0' : '');
            $refused = self::call("V1FrozenFixture/$name", $hook);
            $baseline = self::call("V1FrozenFixture/$missing", $hook);
            $this->assertNull($refused['threw'], $name);
            $this->assertSame(str_replace($missing, $name, $baseline['body']), $refused['body'], $name);
        }
        // A lower-case name never gets as far as the freeze: the bridge's own name rule refuses it.
        $lower = self::call('V1FrozenFixture/getAddedLater', $hook);
        $this->assertSame(self::call('V1FrozenFixture/getAddedLater', [])['body'], $lower['body']);
        $this->assertSame(6, $lower['json']['ClassCode']);
        $refused = self::call('V1FrozenFixture/GetAddedLater0', $hook);
        $this->assertSame(
            ['Result' => null, 'Status' => false, 'Code' => Errors::CLASS_ERROR, 'ClassCode' => 3,
             'ErrorMessage' => 'Class V1FrozenFixture or method GetAddedLater0 does not exist; ', 'Trace' => null],
            $refused['json']
        );
    }

    public function testFrozenMethodsStillWorkInAnyCaseAndForm(): void
    {
        $hook = [new V1FrozenMethods(self::FROZEN)];
        foreach (['GetThing', 'GETTHING', 'GetThing0'] as $name) {
            $this->assertSame(self::call("V1FrozenFixture/$name", [])['body'], self::call("V1FrozenFixture/$name", $hook)['body'], $name);
            $this->assertSame(['Thing' => 'old'], self::call("V1FrozenFixture/$name", $hook)['json']['Result'] ?? null, $name);
        }
        $this->assertSame('static', self::call('V1FrozenFixture/Legacy', $hook)['json']['Result'] ?? null);
    }

    public function testNonPublicAndNameRuleFailuresAreLeftToTheBridge(): void
    {
        $hook = [new V1FrozenMethods(self::FROZEN)];
        foreach (['Hidden', 'helper', 'Not_Callable', 'NoSuchMethod'] as $name) {
            $this->assertSame(self::call("V1FrozenFixture/$name", []), self::call("V1FrozenFixture/$name", $hook), $name);
        }
        $this->assertNull((new V1FrozenMethods(self::FROZEN))->before_dispatch('V1FrozenFixture', 'Hidden'));
    }

    public function testClassesOutsideTheFreezeAreLeftToTheBridge(): void
    {
        // The production list does not know the fixture or a non-whitelisted class: no change.
        $this->assertSame(self::call('V1FrozenFixture/GetAddedLater', []), self::call('V1FrozenFixture/GetAddedLater', [new V1FrozenMethods()]));
        $this->assertNull((new V1FrozenMethods())->before_dispatch('Pronoun', 'GetPronounList'));
    }

    public function testProductionListCoversTheWhitelistAndKnownMethods(): void
    {
        $this->assertFileExists(V1FrozenMethods::path());
        $list = require V1FrozenMethods::path();
        $whitelist = V1FrozenMethods::parseWhitelist((string)file_get_contents(dirname(__DIR__, 2) . '/orkservice/Json/index.php'));
        $expected = array_map('strtolower', $whitelist);
        sort($expected);
        $this->assertSame($expected, $list['classes'], 'whitelist changed: the frozen class list must follow (Phase 6/7 decision)');
        foreach (['player/getplayer', 'authorization/authorize', 'searchservice/player', 'kingdom/getkingdoms', 'report/getplayerroster'] as $m) {
            $this->assertContains($m, $list['methods']);
        }
        $hook = new V1FrozenMethods();
        foreach ($list['methods'] as $entry) {
            [$class, $method] = explode('/', $entry);
            $this->assertNull($hook->before_dispatch($class, $method), $entry);
        }
    }

    public function testJsonServiceActionsAreOutOfScope(): void
    {
        $list = require V1FrozenMethods::path();
        $hook = new V1FrozenMethods();
        $actions = 0;
        foreach (V1Harness::SERVICES as $file) {
            foreach (array_keys(V1Harness::registered(dirname(__DIR__, 2) . '/' . $file)->calls) as $action) {
                [$prefix, $method] = explode('/', $action, 2) + [1 => ''];
                $this->assertNotContains(strtolower($prefix), $list['classes'], "JSONService action $action collides with a bridge class");
                $this->assertNull($hook->before_dispatch($prefix, $method), $action);
                $actions++;
            }
        }
        $this->assertGreaterThan(0, $actions);
    }

    public function testNameRuleMatchesTheBridge(): void
    {
        foreach (['GetPlayer' => true, 'X' => true, 'getPlayer' => false, 'Get_Player' => false, '__construct' => false, '_Hidden' => false, '__set' => false] as $name => $ok) {
            $this->assertSame($ok, V1FrozenMethods::nameRuleAllows($name), $name);
        }
    }

    public function testRenderIsDeterministicAndLoadable(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'v1frozen');
        file_put_contents($file, V1FrozenMethods::render(self::FROZEN));
        try {
            $this->assertSame(self::FROZEN, require $file);
        } finally {
            unlink($file);
        }
    }
}
