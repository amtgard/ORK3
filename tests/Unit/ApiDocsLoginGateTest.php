<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * Decision U9: every public action of Controller_ApiDocs needs an ORK login. Source-level guard
 * (logged-out paths exit(), so they cannot be driven in-process): each public method declared in
 * the class must begin with `if (!$this->require_login(`, so a new action cannot ship ungated.
 */
final class ApiDocsLoginGateTest extends TestCase
{
    public function testEveryPublicActionStartsWithRequireLogin(): void
    {
        require_once DIR_UI . 'controller/controller.ApiDocs.php';
        $file = DIR_UI . 'controller/controller.ApiDocs.php';
        $lines = file($file);
        $this->assertNotFalse($lines);

        $ref = new ReflectionClass(Controller_ApiDocs::class);
        $checked = [];
        foreach ($ref->getMethods(ReflectionMethod::IS_PUBLIC) as $m) {
            if ($m->getDeclaringClass()->getName() !== Controller_ApiDocs::class || $m->isConstructor()) {
                continue;
            }
            // First code line after the opening brace of the body.
            $i = $m->getStartLine() - 1;
            while ($i < count($lines) && !str_contains($lines[$i], '{')) {
                $i++;
            }
            $i++;
            while ($i < count($lines) && trim($lines[$i]) === '') {
                $i++;
            }
            $this->assertStringStartsWith('if (!$this->require_login(', trim($lines[$i]), $m->getName() . ' must start with the login gate');
            $checked[] = $m->getName();
        }
        sort($checked);
        $this->assertSame(['index', 'legacy', 'migration', 'spec'], $checked);
    }
}
