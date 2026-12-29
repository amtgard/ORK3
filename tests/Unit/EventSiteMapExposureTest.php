<?php

declare(strict_types=1);

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The JSON gateway dispatches every public method of a registered class whose first parameter is
 * $request. The site map's four mutators must stay reachable (they check the token themselves);
 * every helper must stay out of reach.
 */
final class EventSiteMapExposureTest extends TestCase
{
    /** @return array<string, array{0: string}> */
    public static function mutators(): array
    {
        return [
            'SetImage' => ['SetImage'],
            'RemoveMap' => ['RemoveMap'],
            'SavePoi' => ['SavePoi'],
            'RemovePoi' => ['RemovePoi'],
            'ListMapCopySources' => ['ListMapCopySources'],
            'CopyMapFrom' => ['CopyMapFrom'],
        ];
    }

    /** @return array<string, array{0: string}> */
    public static function helpers(): array
    {
        $names = [
            'forOccurrence', 'emptySiteMap', 'placeKey', 'markerCatalogue', 'iconFor', 'isIconKey', 'isColorKey', 'colorHex',
            'buildPlaces', 'normalizePoiFields', 'exifOps', 'limits', 'clientPoi', 'clientData',
            'unlinkFilesForDetails', 'authorizeWrite', 'writeMapRow', 'relabel', 'imageDir', 'copyToOccurrence',
        ];

        return array_combine($names, array_map(fn (string $n): array => [$n], $names));
    }

    #[DataProvider('mutators')]
    public function testMutatorsAreExposed(string $method): void
    {
        $this->assertTrue(JsonServer::IsExposed('EventSiteMap', $method), "EventSiteMap::$method must be a gateway service method");
    }

    #[DataProvider('helpers')]
    public function testHelpersAreNotExposed(string $method): void
    {
        $this->assertFalse(JsonServer::IsExposed('EventSiteMap', $method), "EventSiteMap::$method must not be reachable through the gateway");
    }

    #[DataProvider('mutators')]
    public function testMutatorsCheckTheToken(string $method): void
    {
        $map = new EventSiteMap();
        $r = $map->$method(['Token' => 'not-a-real-token', 'EventId' => 1, 'EventCalendarDetailId' => 1]);
        $code = (int) (is_array($r['Status']) ? $r['Status']['Status'] : $r['Status']);
        $this->assertSame(ServiceErrorIds::SecureTokenFailure, $code, "$method must refuse an unknown token with the bad-token error");
    }

    /** The class is reached only through the orkui AJAX controller; it is not in the JSON gateway's class list. */
    public function testClassIsNotRegisteredInTheJsonGateway(): void
    {
        $index = (string) file_get_contents(__DIR__ . '/../../orkservice/Json/index.php');
        $this->assertStringNotContainsString("'EventSiteMap'", $index);
    }
}
