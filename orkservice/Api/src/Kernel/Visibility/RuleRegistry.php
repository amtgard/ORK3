<?php

declare(strict_types=1);

namespace Ork\Api\Kernel\Visibility;

use Ork\Api\Kernel\Visibility\Rules\PlayerEmail;
use Ork\Api\Kernel\Visibility\Rules\PlayerRealName;
use Ork\Api\Kernel\Visibility\Rules\PlayerSelfOrOfficer;

/** Named visibility rules (the x-ork-visibility values that are not tier names). */
final class RuleRegistry
{
    /** @var array<string,callable(array,array):bool> */
    private array $rules;

    /** @param array<string,callable(array,array):bool> $extra additional rules, for tests */
    public function __construct(array $extra = [])
    {
        $this->rules = [
            PlayerRealName::GIVEN => [PlayerRealName::class, 'given'],
            PlayerRealName::SURNAME => [PlayerRealName::class, 'surname'],
            PlayerSelfOrOfficer::NAME => [PlayerSelfOrOfficer::class, 'allows'],
            PlayerEmail::NAME => [PlayerEmail::class, 'allows'],
        ] + $extra;
    }

    public function has(string $name): bool
    {
        return isset($this->rules[$name]);
    }

    /** An unknown rule fails closed (false). */
    public function allows(string $name, array $viewerTiers, array $ruleFacts): bool
    {
        if (!isset($this->rules[$name])) {
            return false;
        }
        return ($this->rules[$name])($viewerTiers, $ruleFacts) === true;
    }
}
