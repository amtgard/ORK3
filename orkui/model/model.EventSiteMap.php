<?php

require_once DIR_MODEL . 'model.EventPlanning.php';

class Model_EventSiteMap extends Model
{
    public function __construct()
    {
        parent::__construct();
    }

    /** The most bytes an uploaded picture may have. */
    public function image_max_bytes(): int
    {
        return EventSiteMap::IMAGE_MAX_BYTES;
    }

    public function set_image(array $r): array
    {
        return (new EventSiteMap())->SetImage($r);
    }

    public function remove_map(array $r): array
    {
        return (new EventSiteMap())->RemoveMap($r);
    }

    public function save_poi(array $r): array
    {
        return (new EventSiteMap())->SavePoi($r);
    }

    public function remove_poi(array $r): array
    {
        return (new EventSiteMap())->RemovePoi($r);
    }

    public function list_copy_sources(array $r): array
    {
        return (new EventSiteMap())->ListMapCopySources($r);
    }

    public function copy_map_from(array $r): array
    {
        return (new EventSiteMap())->CopyMapFrom($r);
    }

    /** The site-map shape of an occurrence with no map. */
    public function empty_site_map(): array
    {
        return EventSiteMap::emptySiteMap();
    }

    public function client_data(array $siteMap, bool $canEdit): array
    {
        return EventSiteMap::clientData($siteMap, $canEdit);
    }

    public function client_poi(array $poi): array
    {
        return EventSiteMap::clientPoi($poi);
    }

    public function json_error(array $response): ?array
    {
        return (new Model_EventPlanning())->json_error($response);
    }
}
