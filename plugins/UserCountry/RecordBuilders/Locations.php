<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Plugins\UserCountry\RecordBuilders;

use Piwik\ArchiveProcessor;
use Piwik\ArchiveProcessor\Record;
use Piwik\ArchiveProcessor\RecordBuilder;
use Piwik\Config as PiwikConfig;
use Piwik\DataTable;
use Piwik\DataAccess\LogAggregator;
use Piwik\Metrics;
use Piwik\Plugins\UserCountry\Archiver;
use Piwik\Plugins\UserCountry\LocationProvider;

class Locations extends RecordBuilder
{
    protected $dimensions = [
        Archiver::COUNTRY_RECORD_NAME => Archiver::COUNTRY_FIELD,
        Archiver::REGION_RECORD_NAME => Archiver::REGION_FIELD,
        Archiver::CITY_RECORD_NAME => Archiver::CITY_FIELD,
    ];

    private $latLongForCities = [];

    /**
     * Per record, the label of each visits row, keyed by the collation sort key of that label
     *
     * @var array<string, array<string, string>>
     */
    private $visitLabelsByKey = [];

    public function __construct()
    {
        parent::__construct();

        $this->columnToSortByBeforeTruncation = Metrics::INDEX_NB_VISITS;
    }

    public function getRecordMetadata(ArchiveProcessor $archiveProcessor): array
    {
        $maxRowsInTable = PiwikConfig::getInstance()->General['datatable_archiving_maximum_rows_standard'];

        return [
            Record::make(Record::TYPE_BLOB, Archiver::COUNTRY_RECORD_NAME),
            Record::make(Record::TYPE_BLOB, Archiver::REGION_RECORD_NAME)
                ->setMaxRowsInTable($maxRowsInTable),
            Record::make(Record::TYPE_BLOB, Archiver::CITY_RECORD_NAME)
                ->setMaxRowsInTable($maxRowsInTable),

            Record::make(Record::TYPE_NUMERIC, Archiver::DISTINCT_COUNTRIES_METRIC)
                ->setIsCountOfBlobRecordRows(Archiver::COUNTRY_RECORD_NAME),
        ];
    }

    protected function aggregate(ArchiveProcessor $archiveProcessor): array
    {
        try {
            /** @var DataTable[] $records */
            $records = [];
            foreach ($this->dimensions as $recordName => $dimension) {
                $records[$recordName] = new DataTable();
            }

            $logAggregator = $archiveProcessor->getLogAggregator();

            $this->aggregateFromVisits($records, $logAggregator);
            $this->aggregateFromConversions($records, $logAggregator);

            $this->setLatitudeLongitude($records[Archiver::CITY_RECORD_NAME]);

            $records[Archiver::DISTINCT_COUNTRIES_METRIC] = $records[Archiver::COUNTRY_RECORD_NAME]->getRowsCount();

            return $records;
        } finally {
            unset($this->latLongForCities);
            $this->visitLabelsByKey = [];
        }
    }

    /**
     * Runs one query per record, grouped by that record's own label. Distinct counts such as unique
     * visitors and users can't be summed: a visitor with visits from two cities of a country is one
     * unique visitor of that country.
     *
     * @param DataTable[] $records
     */
    protected function aggregateFromVisits(array $records, LogAggregator $logAggregator): void
    {
        foreach ($this->getLabelExpressions('log_visit') as $recordName => $labelExpression) {
            $isCityRecord = $recordName === Archiver::CITY_RECORD_NAME;
            $additionalSelects = [$this->getLabelKeySelect($labelExpression)];
            if ($isCityRecord) {
                $additionalSelects[] = 'MAX(log_visit.location_latitude) as location_latitude';
                $additionalSelects[] = 'MAX(log_visit.location_longitude) as location_longitude';
            }

            $query = $logAggregator->queryVisitsByDimension(['label' => $labelExpression], $where = false, $additionalSelects);

            while ($row = $query->fetch()) {
                $this->visitLabelsByKey[$recordName][$row['label_key']] = $row['label'];

                if ($isCityRecord) {
                    // rememberCityLatLong() reads the city label from the city field
                    $row[Archiver::CITY_FIELD] = $row['label'];
                    $this->rememberCityLatLong($row);
                }

                $records[$recordName]->sumRowWithLabel($row['label'], [
                    Metrics::INDEX_NB_UNIQ_VISITORS => $row[Metrics::INDEX_NB_UNIQ_VISITORS],
                    Metrics::INDEX_NB_VISITS => $row[Metrics::INDEX_NB_VISITS],
                    Metrics::INDEX_NB_ACTIONS => $row[Metrics::INDEX_NB_ACTIONS],
                    Metrics::INDEX_NB_USERS => $row[Metrics::INDEX_NB_USERS],
                    Metrics::INDEX_MAX_ACTIONS => $row[Metrics::INDEX_MAX_ACTIONS],
                    Metrics::INDEX_SUM_VISIT_LENGTH => $row[Metrics::INDEX_SUM_VISIT_LENGTH],
                    Metrics::INDEX_BOUNCE_COUNT => $row[Metrics::INDEX_BOUNCE_COUNT],
                    Metrics::INDEX_NB_VISITS_CONVERTED => $row[Metrics::INDEX_NB_VISITS_CONVERTED],
                ]);
            }
        }
    }

    /**
     * SQL expressions that build each record's label: the region and city labels include the region and
     * country they belong to. Visits and conversions use the same expressions, so the database groups
     * both the same way, also when it treats differently cased or accented values as equal.
     * Country codes are lowercased and region codes uppercased, as the tracker stores them, so a group
     * spelled two ways always gets the same label: flags, continents and the region map look codes up
     * in that case. Trailing spaces are dropped, as collations that pad with spaces ignore them, and a
     * space inside the joined label would not be ignored.
     *
     * @return array<string, string>
     */
    private function getLabelExpressions(string $table): array
    {
        $separator = "'" . Archiver::LOCATION_SEPARATOR . "'";
        $country = "LOWER(RTRIM(REPLACE(IFNULL($table." . Archiver::COUNTRY_FIELD . ", ''), $separator, '')))";
        $region = "UPPER(RTRIM(REPLACE(IFNULL($table." . Archiver::REGION_FIELD . ", ''), $separator, '')))";
        $city = "RTRIM(REPLACE(IFNULL($table." . Archiver::CITY_FIELD . ", ''), $separator, ''))";

        return [
            Archiver::COUNTRY_RECORD_NAME => $country,
            // a region or city of '' (unknown) or '0' keeps its label as is, as before, without the country appended
            Archiver::REGION_RECORD_NAME => "CASE WHEN $region IN ('', '0') THEN $region ELSE CONCAT($region, $separator, $country) END",
            Archiver::CITY_RECORD_NAME => "CASE WHEN $city IN ('', '0') THEN $city ELSE CONCAT($city, $separator, $region, $separator, $country) END",
        ];
    }

    /**
     * Selects the collation sort key of a label. The database returns any one spelling of a group, and the
     * visits and conversions queries can return different ones (for example 'Zürich' and 'Zurich'), but the
     * key is the same for every spelling of the group, so conversions can be matched to their visits row.
     */
    private function getLabelKeySelect(string $labelExpression): string
    {
        return "MIN(WEIGHT_STRING($labelExpression)) AS label_key";
    }

    protected function rememberCityLatLong(array $row): void
    {
        if (
            !empty($row[Archiver::CITY_FIELD])
            && !empty($row[Archiver::LATITUDE_FIELD])
            && !empty($row[Archiver::LONGITUDE_FIELD])
            && empty($this->latLongForCities[$row[Archiver::CITY_FIELD]])
        ) {
            $this->latLongForCities[$row[Archiver::CITY_FIELD]] = array($row[Archiver::LATITUDE_FIELD], $row[Archiver::LONGITUDE_FIELD]);
        }
    }

    /**
     * @param DataTable[] $records
     */
    protected function aggregateFromConversions(array $records, LogAggregator $logAggregator): void
    {
        foreach ($this->getLabelExpressions('log_conversion') as $recordName => $labelExpression) {
            $query = $logAggregator->queryConversionsByDimension(
                ['label' => $labelExpression],
                $where = false,
                [$this->getLabelKeySelect($labelExpression)]
            );

            while ($row = $query->fetch()) {
                $idGoal = (int) $row['idgoal'];
                // a location with conversions but no visits keeps its own label
                $label = $this->visitLabelsByKey[$recordName][$row['label_key']] ?? $row['label'];
                $records[$recordName]->sumRowWithLabel($label, [
                    Metrics::INDEX_GOALS => [
                        $idGoal => Metrics::makeGoalColumnsRow($idGoal, $row),
                    ],
                ]);
            }
        }

        foreach ($records as $table) {
            $table->filter(DataTable\Filter\EnrichRecordWithGoalMetricSums::class);
        }
    }

    /**
     * Utility method, appends latitude/longitude pairs to city table labels, if that data
     * exists for the city.
     */
    private function setLatitudeLongitude(DataTable $tableCity): void
    {
        foreach ($tableCity->getRows() as $row) {
            $label = $row->getColumn('label');
            if (isset($this->latLongForCities[$label])) {
                // get lat/long for city
                list($lat, $long) = $this->latLongForCities[$label];
                $lat = round($lat, LocationProvider::GEOGRAPHIC_COORD_PRECISION);
                $long = round($long, LocationProvider::GEOGRAPHIC_COORD_PRECISION);

                // set latitude + longitude metadata
                $row->setMetadata('lat', $lat);
                $row->setMetadata('long', $long);
            }
        }
    }
}
