<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once DIR_UI . 'controller/controller.BeltlineAjax.php';
require_once DIR_UI . 'model/model.Beltline.php';

/**
 * Structure and guards of the Beltline AJAX controller and model. The actions end
 * in exit(), so the helpers are exercised directly, constructor skipped; curl
 * against the running stack covers the rest.
 */
final class BeltlineAjaxGuardTest extends TestCase
{
    private function ctl(): object
    {
        return (new ReflectionClass(Controller_BeltlineAjax::class))->newInstanceWithoutConstructor();
    }

    private function call(string $method, array $args)
    {
        return (new ReflectionMethod(Controller_BeltlineAjax::class, $method))->invoke($this->ctl(), ...$args);
    }

    public function test_helpers_are_private(): void
    {
        foreach (['requireLogin', 'requirePost', 'sameOrigin', 'envelope', 'jsonOut', 'idArg', 'field'] as $m) {
            $this->assertTrue((new ReflectionMethod(Controller_BeltlineAjax::class, $m))->isPrivate(), $m);
        }
    }

    public function test_id_arg(): void
    {
        $this->assertSame(12, $this->call('idArg', ['12']));
        $this->assertSame(0, $this->call('idArg', ['12a']));
        $this->assertSame(0, $this->call('idArg', ['-3']));
        $this->assertSame(0, $this->call('idArg', [null]));
    }

    public function test_same_site_browser_post_passes(): void
    {
        $host = ['HTTP_HOST' => 'ork.example:8080'];
        $this->assertTrue($this->call('sameOrigin', [$host + ['HTTP_ORIGIN' => 'http://ork.example:8080', 'HTTP_REFERER' => 'http://ork.example:8080/orkui/index.php?Route=Player/profile/5']]));
        $this->assertTrue($this->call('sameOrigin', [$host + ['HTTP_ORIGIN' => 'https://ORK.example:8080']]));
        $this->assertTrue($this->call('sameOrigin', [$host + ['HTTP_REFERER' => 'http://ork.example:8080/orkui/']]));
    }

    public function test_no_header_at_all_passes(): void
    {
        $this->assertTrue($this->call('sameOrigin', [['HTTP_HOST' => 'ork.example']]));
    }

    public function test_foreign_value_in_either_header_is_refused(): void
    {
        $host = ['HTTP_HOST' => 'ork.example'];
        $this->assertFalse($this->call('sameOrigin', [$host + ['HTTP_ORIGIN' => 'https://evil.example']]));
        $this->assertFalse($this->call('sameOrigin', [$host + ['HTTP_REFERER' => 'https://evil.example/ork.example']]));
        $this->assertFalse($this->call('sameOrigin', [$host + ['HTTP_ORIGIN' => 'http://ork.example', 'HTTP_REFERER' => 'https://evil.example/']]));
        $this->assertFalse($this->call('sameOrigin', [$host + ['HTTP_ORIGIN' => 'http://ork.example:9999']]));
        $this->assertFalse($this->call('sameOrigin', [$host + ['HTTP_ORIGIN' => 'http://ork.example.evil.example']]));
    }

    public function test_opaque_origin_is_refused(): void
    {
        $this->assertFalse($this->call('sameOrigin', [['HTTP_HOST' => 'ork.example', 'HTTP_ORIGIN' => 'null']]));
    }

    public function test_public_actions_are_exactly_the_contract(): void
    {
        $rc = new ReflectionClass(Controller_BeltlineAjax::class);
        $names = [];
        foreach ($rc->getMethods(ReflectionMethod::IS_PUBLIC) as $m) {
            if ($m->getDeclaringClass()->getName() === Controller_BeltlineAjax::class && !$m->isConstructor()) {
                $names[] = $m->getName();
            }
        }
        sort($names);
        $want = ['options', 'request', 'confirm', 'decline', 'withdraw', 'end'];
        sort($want);
        $this->assertSame($want, $names);
    }

    public function test_model_surface_and_guidance(): void
    {
        $rc = new ReflectionClass(Model_Beltline::class);
        $names = [];
        foreach ($rc->getMethods(ReflectionMethod::IS_PUBLIC) as $m) {
            if ($m->getDeclaringClass()->getName() === Model_Beltline::class && !$m->isConstructor()) {
                $names[] = $m->getName();
            }
        }
        sort($names);
        $want = ['for_player', 'pending_for', 'options', 'request', 'confirm', 'decline', 'withdraw', 'end', 'holds_peerage', 'sponsor_ranks', 'rules', 'guidance', 'labels', 'peerages'];
        sort($want);
        $this->assertSame($want, $names);
        $this->assertSame(Beltline::KINGDOM_GUIDANCE, $rc->newInstanceWithoutConstructor()->guidance());
    }

    public function test_request_passes_write_in_fields_through(): void
    {
        $params = array_map(static fn (ReflectionParameter $p): string => $p->getName(), (new ReflectionMethod(Model_Beltline::class, 'request'))->getParameters());
        $this->assertSame(['uid', 'otherIs', 'otherId', 'kingdomAwardId', 'date', 'note', 'customName', 'aliasPeerage'], $params);
        $dom = array_map(static fn (ReflectionParameter $p): string => $p->getName(), (new ReflectionMethod(Beltline::class, 'request'))->getParameters());
        $this->assertSame($params, $dom);
        $src = (string) file_get_contents(DIR_UI . 'controller/controller.BeltlineAjax.php');
        $this->assertStringContainsString("\$this->field('CustomName')", $src);
        $this->assertStringContainsString("\$this->field('AliasPeerage')", $src);
        $this->assertStringContainsString("'customAlias'", $src);
    }
}
