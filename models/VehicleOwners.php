<?php

declare(strict_types=1);

namespace Osmium\Services\Vehicles\Models;

use Osmium\Core\Library\OsmiumPDO;

/**
 * Answers core's `pages.owners` hook so the admin Pages list can mark the vehicles' pages "Managed by Vehicles",
 * link them to the vehicle editor and keep them from being deleted there.
 */
class VehicleOwners
{
    /**
     * @param array{osmium: \Osmium\Core\Osmium} $payload
     * @return array<int, array{label: string, editUrl: string}> keyed by page id
     */
    public static function pages(array $payload): array
    {
        return self::owned(self::database($payload['osmium']));
    }

    /**
     * The vehicles' pages and listing page, for the `sitemap.groups` hook: one child sitemap of its own.
     *
     * @param array{dataSource: \Osmium\Core\Library\OsmiumPDO} $payload
     * @return array{key: string, label: string, pageIds: array<int, int>}
     */
    public static function sitemapGroups(array $payload): array
    {
        return ['key' => 'vehicles', 'label' => 'Vehicles', 'pageIds' => \array_keys(self::owned($payload['dataSource']))];
    }

    /**
     * @param \Osmium\Core\Library\OsmiumPDO $dataSource
     * @return array<int, array{label: string, editUrl: string}> keyed by page id
     */
    private static function owned(object $dataSource): array
    {
        $vehicles = new Vehicle($dataSource);

        $owned = [];
        foreach ($vehicles->ownedPages() as $row) {
            $owned[(int) $row['page_id']] = ['label' => 'Vehicles', 'editUrl' => 'vehicles/edit/?id=' . (int) $row['id']];
        }

        $indexPageId = $vehicles->indexPageId(VehicleSettings::get()['listingSlug']);
        if ($indexPageId !== null) $owned[$indexPageId] = ['label' => 'Vehicles', 'editUrl' => 'vehicles/'];

        return $owned;
    }

    /** @param \Osmium\Core\Osmium $osmium */
    private static function database(object $osmium): OsmiumPDO
    {
        $database = $osmium->dataSource;
        $isMissing = $database === null;
        if ($isMissing) throw new \LogicException('The database is not connected');

        return $database;
    }
}
