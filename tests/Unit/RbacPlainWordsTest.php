<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/** Every permission has its own "Can ..." line, so no screen has to show a key or a catalog name. */
final class RbacPlainWordsTest extends TestCase
{
    public function testEveryPermissionHasItsOwnPlainWords(): void
    {
        $words = [];
        foreach (array_keys(PermissionRegistry::GetAll()) as $key) {
            $words[$key] = PermissionRegistry::PlainWords($key);
            self::assertStringStartsWith('Can ', $words[$key], $key . ' needs a line in PermissionRegistry::PLAIN_WORDS');
        }
        self::assertSame([], array_diff_key($words, array_unique($words)), 'two permissions read the same');
        self::assertSame('Can create new players', $words['player.create']);
        $listed = (new ReflectionClassConstant(PermissionRegistry::class, 'PLAIN_WORDS'))->getValue();
        self::assertSame([], array_diff_key($listed, $words), 'a line for a permission that no longer exists');
    }

    public function testARefusalNamesWhatIsMissing(): void
    {
        self::assertSame(
            "You can't give this role because it includes things you can't do yourself: create new players; change, publish, cancel and delete events, and set fees.",
            PermissionRegistry::Refusal('give this role', ['player.create', 'event.edit'])
        );
        self::assertStringEndsWith('; and 2 more.', PermissionRegistry::Refusal('give this role', array_slice(array_keys(PermissionRegistry::GetAll()), 0, 6)));
    }
}
