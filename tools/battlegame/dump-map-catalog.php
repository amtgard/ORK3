<?php

/**
 * Prints BattleGameCatalog::mapCatalog() as JSON. Regenerate the committed test copy with:
 *   php tools/battlegame/dump-map-catalog.php > tests/fixtures/battlegame-maps/catalog-map.json
 */
declare(strict_types=1);

putenv('ENVIRONMENT=TEST');
$_SERVER['HTTP_HOST'] ??= 'localhost';
require dirname(__DIR__, 2) . '/tests/bootstrap.php';
echo json_encode(BattleGameCatalog::mapCatalog(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), "\n";
