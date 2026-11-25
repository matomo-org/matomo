<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Plugins\CoreVisualizations\Visualizations\HtmlTable;

use Piwik\ViewDataTable\Config as VisualizationConfig;

/**
 * Display properties of the HtmlTable visualization.
 *
 * Set them via `$view->config` in Report::configureView().
 *
 * @api
 */
class Config extends VisualizationConfig
{
    /**
     * If this property is set to true, subtables will be shown as embedded in the original table.
     * If false, subtables will be shown as whole tables between rows.
     *
     * Default value: false
     *
     * @var bool
     */
    public $show_embedded_subtable = false;

    /**
     * Controls whether the entire DataTable should be rendered (including subtables) or just one
     * specific table in the tree.
     *
     * Default value: false
     *
     * @var bool
     */
    public $show_expanded = false;

    /**
     * When showing an expanded datatable, this property controls whether rows with subtables are
     * replaced with their subtables, or if they are shown alongside their subtables.
     *
     * Default value: false
     *
     * @var bool
     */
    public $replace_row_with_subtable = false;

    /**
     * Controls whether any DataTable Row Action icons are shown. If true, no icons are shown.
     *
     * Default value: false
     *
     * @var bool
     */
    public $disable_row_actions = false;

    /**
     * Controls whether the row evolution DataTable Row Action icon is shown or not.
     *
     * Default value: false
     *
     * @var bool
     */
    public $disable_row_evolution = false;

    /**
     * Has no effect: core only reads `keep_summary_row` from the request config. To show the summary row on every
     * page of the datatable view, set `$view->requestConfig->keep_summary_row` instead.
     *
     * Default value: false
     *
     * @var bool
     */
    public $keep_summary_row = false;

    /**
     * Set to true by the AllColumns visualization, which chooses the extra columns itself. Core does not
     * read it otherwise, so setting it on another table has no effect.
     *
     * Default value: false
     *
     * @var bool
     */
    public $show_extra_columns = false;

    /**
     * Set to true by the Goals visualization, which adds the goal columns itself. Core only reads it to
     * disable subtables together with $disable_subtable_when_show_goals.
     *
     * Default value: false
     *
     * @var bool
     */
    public $show_goals_columns = false;

    /**
     * If true, subtables will not be loaded when rows are clicked, but only if the
     * 'show_goals_columns' property is also true. In the Goals visualization it also disables flattening.
     *
     * Default value: false
     *
     * @var bool
     */
    public $disable_subtable_when_show_goals = false;

    /**
     * If true, the summary row will be colored differently than all other DataTable rows.
     *
     * Default value: false
     *
     * @var bool
     */
    public $highlight_summary_row = false;

    /**
     * If true, the totals row can be shown and the option to toggle it is offered. The row only appears
     * when the request keeps the totals row (`keep_totals_row`), and never for subtables. The Goals visualization
     * always sets it to false.
     *
     * Default value: true
     *
     * @var bool
     */
    public $show_totals_row = true;

    /**
     * A list of columns that support showing the ratio percentage on hover.
     *
     * @var array<int, string>
     * @internal
     */
    public $report_ratio_columns = array();

    /**
     * Whether this report displays at least one column that has a meaningful percentage value,
     * ie. whether the setting to show percentage values should be offered for this report.
     *
     * Derived from columns_to_display, so it is only accurate once those are final. A visualization
     * that rewrites the columns after HtmlTable::beforeRender() has run must set this again.
     * @var bool
     * @internal
     */
    public $report_supports_percentage_values = false;

    /**
     * The minimum width for the label column in table visualizations.
     *
     * @var null|int
     */
    public $min_label_width = 125;

    /**
     * The maximum allowed width for the label column in table visualizations.
     *
     * @var null|int
     */
    public $max_label_width = 440;

    /**
     * @internal
     */
    public function __construct()
    {
        parent::__construct();

        $this->enable_sort       = true;
        $this->datatable_js_type = 'DataTable';

        $this->addPropertiesThatShouldBeAvailableClientSide(array(
            'show_extra_columns',
            'show_goals_columns',
            'disable_row_evolution',
            'disable_row_actions',
            'enable_sort',
            'keep_summary_row',
            'subtable_controller_action',
            'row_identifier',
            'min_label_width',
            'max_label_width',
        ));

        $this->addPropertiesThatCanBeOverwrittenByQueryParams(array(
            'show_expanded',
            'disable_row_actions',
            'disable_row_evolution',
            'show_extra_columns',
            'show_goals_columns',
            'disable_subtable_when_show_goals',
            'keep_summary_row',
            'highlight_summary_row',
        ));
    }
}
