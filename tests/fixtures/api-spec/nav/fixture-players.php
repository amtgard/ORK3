<?php

declare(strict_types=1);

return [
    'name' => 'Fixture players',
    'description' => 'Fixture players for the compiler tests. [List players](op:listFixturePlayers), then [get one](op:getFixturePlayer).',
    'operations' => ['listFixturePlayers', 'getFixturePlayerMe', 'getFixturePlayer', 'createFixturePlayerNote', 'deleteFixturePlayerNote'],
];
