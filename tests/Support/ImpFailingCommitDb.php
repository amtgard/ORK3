<?php

declare(strict_types=1);

/**
 * The real database handle, except that the outermost commit fails: the work
 * is rolled back and CommitTrans() answers false, as it does when the
 * connection is lost at that moment. on() puts it into an Imp lib's $db.
 */
final class ImpFailingCommitDb
{
    private function __construct(private object $inner)
    {
    }

    public static function on(object $lib): void
    {
        $db = new ReflectionProperty($lib, 'db');
        $db->setValue($lib, new self($db->getValue($lib)));
    }

    public function CommitTrans(): bool
    {
        $this->inner->RollbackTrans();
        return false;
    }

    public function __call(string $name, array $args): mixed
    {
        return $this->inner->$name(...$args);
    }

    public function __set(string $name, mixed $value): void
    {
        $this->inner->$name = $value;
    }

    public function __get(string $name): mixed
    {
        return $this->inner->$name;
    }
}
