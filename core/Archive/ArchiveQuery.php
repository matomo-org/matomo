<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Archive;

use Piwik\DataTable;

/**
 * Query interface for reading archived data, as returned by {@link \Piwik\Archive::build()}. Use it as a type; it is
 * not meant to be implemented by plugins.
 *
 * Results are indexed by site ID when the query is for several sites or for `'all'` sites, and by period when it is
 * for several periods or for a multiple-period date such as `last7` with a period other than `range`.
 *
 * @api
 */
interface ArchiveQuery
{
    /**
     * Returns archived numeric records.
     *
     * @param string|string[] $names One or more record names.
     * @return float|array An array indexed by site ID and period (each only when the result is indexed by it),
     *                     then record name; a row with data also holds a `_metadata` entry. Only when one name is
     *                     queried, the result is not indexed and there is no data, `0.0` is returned instead.
     */
    public function getNumeric($names);

    /**
     * Returns archived numeric records as a DataTable with at most one row, holding one column per record name.
     * When the result is indexed by site or period, returns a DataTable\Map indexed by site ID, then period.
     *
     * @param string|string[] $names One or more record names.
     * @return DataTable|DataTable\Map A DataTable, or a DataTable\Map when the result is indexed by site or period.
     */
    public function getDataTableFromNumeric($names);

    /**
     * Returns archived numeric records like {@link getDataTableFromNumeric()}, but as a single table with one row
     * per site instead of one table per site. A result indexed by period is still a DataTable\Map by period.
     *
     * @param string|string[] $names One or more record names.
     * @return DataTable|DataTable\Map
     * @internal
     */
    public function getDataTableFromNumericAndMergeChildren($names);

    /**
     * Returns an archived blob record as a DataTable.
     *
     * @param string $name The record name.
     * @param int|string|null $idSubtable The ID of the subtable to return, or `null` for the root table.
     * @return DataTable|DataTable\Map A DataTable, or a DataTable\Map when the result is indexed by site or period.
     */
    public function getDataTable($name, $idSubtable = null);

    /**
     * Returns an archived blob record as a DataTable with its subtables loaded and attached to their rows.
     *
     * @param string $name The record name.
     * @param int|string|null $idSubtable The ID of the subtable to start from, or `null` for the root table.
     * @param int|null $depth The maximum depth of subtables to load, or `null` for all.
     * @param bool $addMetadataSubtableId Whether to add the subtable ID to the row metadata.
     * @return DataTable|DataTable\Map A DataTable, or a DataTable\Map when the result is indexed by site or period.
     */
    public function getDataTableExpanded($name, $idSubtable = null, $depth = null, $addMetadataSubtableId = true);
}
