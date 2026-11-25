<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Plugins\CoreVisualizations\Visualizations\Graph;

use Piwik\ViewDataTable\Config as VisualizationConfig;

/**
 * Display properties of the Graph visualizations.
 *
 * Set them via `$view->config` in Report::configureView().
 *
 * @api
 */
class Config extends VisualizationConfig
{
    /**
     * Whether the series picker should allow picking more than one series or not.
     *
     * Default value: true (false for pie graphs)
     *
     * @var bool
     */
    public $allow_multi_select_series_picker = true;

    /**
     * The maximum number of rows to render. All other rows will be aggregated in an 'Others' row.
     *
     * Default value: false (no limit); bar and pie graphs default to 6.
     *
     * @var int|false
     */
    public $max_graph_elements = false;

    /**
     * Array property that contains the names of columns that can be selected in the Series Picker.
     *
     * Default value: false
     *
     * @var array|false
     */
    public $selectable_columns = false;

    /**
     * Contains the column or metadata (if any) of the values used in the Row Picker.
     * The defined column or metadata will be used as identifier for the row, the label column will always be used as value
     *
     * @see $rows_to_display
     *
     * Default value: false
     *
     * @var string|false
     */
    public $row_picker_match_rows_by = false;

    /**
     * Contains the list of values identifying rows that should be displayed as separate series.
     * The values are of a specific column determined by the row_picker_match_rows_by column.
     *
     * @see $row_picker_match_rows_by
     *
     * Default value: false
     *
     * @var array|false
     */
    public $rows_to_display = false;

    /**
     * Contains the list of values available for the Row Picker. Currently set to be all visible
     * rows, if the row_picker_match_rows_by property is set.
     *
     * @see $row_picker_match_rows_by
     *
     * @var array
     * @internal
     */
    public $selectable_rows = [];

    /**
     * Controls whether all ticks & labels are shown on a graph's x-axis or just some.
     *
     * Default value: false. Pie graphs always show all ticks.
     *
     * @var bool
     */
    public $show_all_ticks = false;

    /**
     * If true, a row with totals of each DataTable column is added.
     *
     * Default value: false
     *
     * @var bool
     */
    public $add_total_row = false;

    /**
     * Controls whether the Series Picker is shown or not. The Series Picker allows users to
     * choose between displaying data of different columns.
     *
     * Default value: true
     *
     * @var bool
     */
    public $show_series_picker = true;

    /**
     * Controls whether the percentage of the total is displayed as a tooltip when hovering over
     * data points.
     *
     * NOTE: Sometimes this percentage is meaningless (when the total of the column values is
     * not the total number of elements in the set). In this case the tooltip should not be
     * displayed.
     *
     * Default value: true
     *
     * @var bool
     */
    public $display_percentage_in_tooltip = true;

    /**
     * @internal
     */
    public function __construct()
    {
        parent::__construct();

        $this->show_limit_control = false;

        $this->addPropertiesThatShouldBeAvailableClientSide(array(
            'show_series_picker',
            'allow_multi_select_series_picker',
            'selectable_columns',
            'selectable_rows',
            'display_percentage_in_tooltip',
        ));

        $this->addPropertiesThatCanBeOverwrittenByQueryParams(array(
            'show_all_ticks',
            'show_series_picker',
        ));
    }
}
