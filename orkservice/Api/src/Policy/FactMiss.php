<?php

declare(strict_types=1);

namespace Ork\Api\Policy;

/** Internal: a fact reference named an unknown row or a row outside its path parent (answered as 404). */
final class FactMiss extends \RuntimeException
{
}
