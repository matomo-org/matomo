<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Plugins\Dashboard;

use Piwik\API\Request;
use Piwik\Common;
use Piwik\Container\StaticContainer;
use Piwik\Piwik;
use Piwik\Category\Subcategory;
use Piwik\Widget\WidgetConfig;
use Piwik\Widget\WidgetContainerConfig;
use Piwik\Widget\WidgetsList;
use Piwik\Plugin;

class Dashboard extends \Piwik\Plugin
{
    /**
     * Widget unique ids that collide with JavaScript object member names. A client consumer keys
     * per-widget state by unique id, and these names are never produced for real widgets by
     * {@see \Piwik\Widget\WidgetsList::getWidgetUniqueId()}, so any stored id reducing to one of them
     * is dropped rather than persisted and handed to the browser. Stored and compared in lower case
     * so the match is case-insensitive.
     */
    private const RESERVED_WIDGET_UNIQUE_IDS = [
        '__proto__',
        'constructor',
        'prototype',
        '__definegetter__',
        '__definesetter__',
        '__lookupgetter__',
        '__lookupsetter__',
        'hasownproperty',
        'isprototypeof',
        'propertyisenumerable',
        'tolocalestring',
        'tostring',
        'valueof',
    ];

    /**
     * @see \Piwik\Plugin::registerEvents
     */
    public function registerEvents()
    {
        return array(
            'AssetManager.getJavaScriptFiles'        => 'getJsFiles',
            'AssetManager.getStylesheetFiles'        => 'getStylesheetFiles',
            'UsersManager.deleteUser'                => 'deleteDashboardLayout',
            'Translate.getClientSideTranslationKeys' => 'getClientSideTranslationKeys',
            'Widget.addWidgetConfigs'                => 'addWidgetConfigs',
            'Category.addSubcategories'              => 'addSubcategories',
            'Widgetize.shouldEmbedIframeEmpty'       => 'shouldEmbedIframeEmpty',
            'Db.getTablesInstalled'                  => 'getTablesInstalled',
        );
    }

    /**
     * Register the new tables, so Matomo knows about them.
     *
     * @param array $allTablesInstalled
     */
    public function getTablesInstalled(&$allTablesInstalled)
    {
        $allTablesInstalled[] = Common::prefixTable('user_dashboard');
    }

    public function shouldEmbedIframeEmpty(&$shouldEmbedEmpty, $controllerName, $actionName)
    {
        if ($controllerName == 'Dashboard' && $actionName == 'index') {
            $shouldEmbedEmpty = true;
        }
    }

    public function addWidgetConfigs(&$widgets)
    {
        if (Piwik::isUserIsAnonymous()) {
            $this->addDefaultDashboard($widgets);
        } else {
            $dashboards = $this->getDashboards();

            if (empty($dashboards)) {
                $this->addDefaultDashboard($widgets);
            } else {
                foreach ($dashboards as $dashboard) {
                    $config = new WidgetConfig();
                    $config->setIsNotWidgetizable();
                    $config->setModule('Dashboard');
                    $config->setAction('embeddedIndex');
                    $config->setCategoryId('Dashboard_Dashboard');
                    $config->setSubcategoryId($dashboard['id']);
                    $config->setParameters(array('idDashboard' => $dashboard['id']));
                    $widgets[] = $config;
                }
            }
        }
    }

    private function getDashboards()
    {
        return Request::processRequest(
            'Dashboard.getDashboards',
            ['filter_limit' => '-1', 'filter_offset' => 0],
            []
        );
    }

    private function addDefaultDashboard(&$widgets)
    {
        $config = new WidgetConfig();
        $config->setIsNotWidgetizable();
        $config->setModule('Dashboard');
        $config->setAction('embeddedIndex');
        $config->setCategoryId('Dashboard_Dashboard');
        $config->setSubcategoryId('1');
        $config->setParameters(array('idDashboard' => 1));
        $widgets[] = $config;
    }

    public function addSubcategories(&$subcategories)
    {
        if (Piwik::isUserIsAnonymous()) {
            $this->addDefaultSubcategory($subcategories);
        } else {
            $dashboards = $this->getDashboards();

            if (empty($dashboards)) {
                $this->addDefaultSubcategory($subcategories);
            } else {
                $order = 0;
                foreach ($dashboards as $dashboard) {
                    $subcategory = new Subcategory();
                    $subcategory->setName($dashboard['name']);
                    $subcategory->setCategoryId('Dashboard_Dashboard');
                    $subcategory->setId($dashboard['id']);
                    $subcategory->setOrder($order++);
                    $subcategories[] = $subcategory;
                }
            }
        }
    }

    private function addDefaultSubcategory(&$subcategories)
    {
        $subcategory = new Subcategory();
        $subcategory->setName('Dashboard_Dashboard');
        $subcategory->setCategoryId('Dashboard_Dashboard');
        $subcategory->setId('1');
        $subcategory->setOrder(1);
        $subcategories[] = $subcategory;
    }

    /**
     * Returns the layout in the DB for the given user, or false if the layout has not been set yet.
     * Parameters must be checked BEFORE this function call
     *
     * @param string $login
     * @param int $idDashboard
     *
     * @return bool|string
     */
    public function getLayoutForUser($login, $idDashboard)
    {
        $return = $this->getModel()->getLayoutForUser($login, $idDashboard);

        if (count($return) == 0) {
            return false;
        }

        return $return[0]['layout'];
    }

    private function getModel()
    {
        return new Model();
    }

    public function getDefaultLayout()
    {
        $defaultLayout = $this->getLayoutForUser('', 1);

        if (empty($defaultLayout)) {
            $pluginManager = Plugin\Manager::getInstance();

            $advertisingWidget = '';
            $advertising = StaticContainer::get('Piwik\ProfessionalServices\Advertising');
            if ($advertising->areAdsForProfessionalServicesEnabled() && $pluginManager->isPluginActivated('ProfessionalServices')) {
                $advertisingWidget = '{"uniqueId":"widgetProfessionalServicespromoServices","parameters":{"module":"ProfessionalServices","action":"promoServices"}},';
            }
            $piwikPromoWidget = '{"uniqueId":"widgetCoreHomegetPromoVideo","parameters":{"module":"CoreHome","action":"getPromoVideo"}}';
            $insightsWidget = '';
            if ($pluginManager->isPluginActivated('Insights')) {
                $insightsWidget = '{"uniqueId":"widgetInsightsgetOverallMoversAndShakers","parameters":{"module":"Insights","action":"getOverallMoversAndShakers"}},';
            }
            $defaultLayout = '[
                [
                    {"uniqueId":"widgetLivewidget","parameters":{"module":"Live","action":"widget"}},
                    ' . $piwikPromoWidget . '
                ],
                [
                    {"uniqueId":"widgetVisitsSummarygetEvolutionGraphforceView1viewDataTablegraphEvolution","parameters":{"forceView":"1","viewDataTable":"graphEvolution","module":"VisitsSummary","action":"getEvolutionGraph"}},
                    ' . $advertisingWidget . '
                    ' . $insightsWidget . '
                    {"uniqueId":"widgetVisitsSummarygetforceView1viewDataTablesparklines","parameters":{"forceView":"1","viewDataTable":"sparklines","module":"VisitsSummary","action":"get"}}
                ],
                [
                    {"uniqueId":"widgetUserCountryMapvisitorMap","parameters":{"module":"UserCountryMap","action":"visitorMap"}},
                    {"uniqueId":"widgetReferrersgetReferrerType","parameters":{"module":"Referrers","action":"getReferrerType"}},
                    {"uniqueId":"widgetRssWidgetrssPiwik","parameters":{"module":"RssWidget","action":"rssPiwik"}}
                ]
            ]';
        }

        /**
         * Allows other plugins to modify the default dashboard layout.
         *
         * @param string &$defaultLayout JSON encoded string of the default dashboard layout. Contains an
         *                               array of columns where each column is an array of widgets. Each
         *                               widget is an associative array w/ the following elements:
         *
         *                               * **uniqueId**: The widget's unique ID.
         *                               * **parameters**: The array of query parameters that should be used to get this widget's report.
         */
        Piwik::postEvent("Dashboard.changeDefaultDashboardLayout", array(&$defaultLayout));

        $defaultLayout = $this->removeDisabledPluginFromLayout($defaultLayout);

        return $defaultLayout;
    }

    public function getAllDashboards($login)
    {
        $dashboards = $this->getModel()->getAllDashboardsForUser($login);

        $nameless = 1;
        foreach ($dashboards as &$dashboard) {
            if (empty($dashboard['name'])) {
                $dashboard['name'] = Piwik::translate('Dashboard_DashboardOf', $login);
                if ($nameless > 1) {
                    $dashboard['name'] .= " ($nameless)";
                }

                $nameless++;
            }

            $dashboard['name'] = Common::unsanitizeInputValue($dashboard['name']);

            $layout = '[]';
            if (!empty($dashboard['layout'])) {
                $layout = $dashboard['layout'];
            }

            $dashboard['layout'] = $this->decodeLayout($layout);
        }

        return $dashboards;
    }

    private function isAlreadyDecodedLayout($layout)
    {
        return !is_string($layout);
    }

    public function removeDisabledPluginFromLayout($layout)
    {
        $layoutObject = $this->decodeLayout($layout);

        // if the json decoding works (ie. new Json format)
        // we will only return the widgets that are from enabled plugins

        if (is_array($layoutObject)) {
            $layoutObject = $this->layoutObjectFromColumns($layoutObject);
        }

        if (empty($layoutObject) || empty($layoutObject->columns)) {
            $layoutObject = $this->layoutObjectFromColumns(array());
        }

        $layout = $this->encodeLayout($layoutObject);
        return $layout;
    }

    /**
     * Drops every widget of a stored layout that the current user is not allowed to see.
     *
     * A layout can name widgets its owner has no access to: a superuser creating, resetting or
     * copying a dashboard for someone else builds it from their own widget list, and the result is
     * never re-checked against the user it is saved for. Serving such a widget makes the browser
     * request an API method that answers 401, which surfaces as a generic request error.
     *
     * Must not be called while the widget list is being built: {@see self::addWidgetConfigs()} runs
     * at that point and would recurse back into here through the default layout.
     *
     * @internal
     * @param string|array|object $layout
     * @return string
     */
    public function removeWidgetsNotAvailableToUser($layout)
    {
        $layoutObject = $this->decodeLayout($layout);

        if (is_array($layoutObject)) {
            $layoutObject = $this->layoutObjectFromColumns($layoutObject);
        }

        if (empty($layoutObject)) {
            $layoutObject = $this->layoutObjectFromColumns(array());
        }

        if (empty($layoutObject->columns)) {
            return $this->encodeLayout($layoutObject);
        }

        $availableWidgets = array();

        foreach (WidgetsList::get()->getWidgetConfigs() as $widgetConfig) {
            // A widget can exist only inside a container, and the widget list the browser works from
            // flattens those one level, so a layout names them directly. Flatten them the same way,
            // otherwise reports such as Event Names or Content Names would be dropped from every
            // dashboard. One level only, as {@see \Piwik\Plugins\API\WidgetMetadata::getWidgetMetadata()}
            // does.
            $widgets = array($widgetConfig);

            if ($widgetConfig instanceof WidgetContainerConfig) {
                $widgets = array_merge($widgets, $widgetConfig->getWidgetConfigs());
            }

            foreach ($widgets as $widget) {
                // The same two conditions the browser's widget list applies, so that the two agree
                // on what exists: a widget it never offers has no business surviving here either.
                // Asked of every entry on its own, which is what keeps a container that is not
                // widgetizable itself from taking the widgets inside it down with it.
                if (!$widget->isWidgetizeable() || !$widget->getName()) {
                    continue;
                }

                $availableWidgets[$widget->getModule() . '.' . $widget->getAction()] = true;
            }
        }

        $columns = (array)$layoutObject->columns;

        foreach ($columns as $index => $column) {
            $widgets = array();

            foreach ((array)$column as $widget) {
                // A layout holds widgets as objects, but a caller may hand one over already decoded
                // into arrays, so read both shapes through the same cast.
                $parameters = (array)(((array)$widget)['parameters'] ?? array());
                $module = $parameters['module'] ?? '';
                $action = $parameters['action'] ?? '';

                if ('' !== $module && isset($availableWidgets[$module . '.' . $action])) {
                    $widgets[] = $widget;
                }
            }

            $columns[$index] = $widgets;
        }

        // The dashboard JavaScript reads columns as a list, in their stored order
        $layoutObject->columns = array_values($columns);

        return $this->encodeLayout($layoutObject);
    }

    /**
     * Wraps columns into the object shape of a layout, with the default column widths.
     *
     * '33-33-33' is three columns of a third each, the same fallback the dashboard JavaScript
     * applies. {@see Controller::getAvailableLayouts()} holds the widths a user can choose from.
     *
     * @param array $columns
     * @return object
     */
    private function layoutObjectFromColumns(array $columns)
    {
        return (object)array(
            'config'  => array('layout' => '33-33-33'),
            'columns' => $columns,
        );
    }

    public function decodeLayout($layout)
    {
        if ($this->isAlreadyDecodedLayout($layout)) {
            return $layout;
        }

        $layout = html_entity_decode($layout, ENT_COMPAT | ENT_HTML401, 'UTF-8');
        $layout = str_replace("\\\"", "\"", $layout);
        $layout = str_replace("\n", "", $layout);

        $layout = json_decode($layout, $assoc = false);

        $this->sanitizeWidgetUniqueIds($layout);
        $layout = $this->removeNonWidgetModules($layout);

        return $layout;
    }

    /**
     * Restricts every widget unique id in a decoded layout to a plain-identifier character set.
     *
     * Widget unique ids are produced server side by {@see \Piwik\Widget\WidgetsList::getWidgetUniqueId()}
     * and consist of identifier characters, so legitimate widgets are left untouched. Any value that was
     * stored in a layout is reduced to that same set before consumers rely on it as a plain identifier.
     * A sanitized id that still matches a reserved name (see {@see self::RESERVED_WIDGET_UNIQUE_IDS})
     * is dropped to an empty id, as no real widget uses one.
     *
     * @param mixed $layout decoded layout as returned by json_decode()
     */
    private function sanitizeWidgetUniqueIds($layout): void
    {
        $columns = (is_object($layout) && isset($layout->columns)) ? $layout->columns : $layout;

        // Columns and widgets are normally arrays, but a stored layout may encode them as objects.
        // Iterate both shapes so the restriction cannot be sidestepped through the layout structure.
        if (!is_array($columns) && !is_object($columns)) {
            return;
        }

        foreach ($columns as $column) {
            if (!is_array($column) && !is_object($column)) {
                continue;
            }

            foreach ($column as $widget) {
                if (is_object($widget) && property_exists($widget, 'uniqueId')) {
                    $uniqueId = is_string($widget->uniqueId) ? $widget->uniqueId : '';
                    $uniqueId = preg_replace('/[^a-zA-Z0-9_.+-]/', '', $uniqueId);

                    if (in_array(strtolower($uniqueId), self::RESERVED_WIDGET_UNIQUE_IDS, true)) {
                        $uniqueId = '';
                    }

                    $widget->uniqueId = $uniqueId;
                }
            }
        }
    }

    /**
     * Drops every widget of a decoded layout that does not render a report widget.
     *
     * A dashboard widget always renders a report through its own plugin's widget or controller.
     * The {@see \Piwik\Plugins\API} module is a data endpoint, not a renderable widget, and no
     * registered widget is served from it, so a layout entry pointing at it is never a real widget
     * and is dropped. Legitimate layouts are built from plugin widgets ({@see self::getDefaultLayout()})
     * and are left untouched.
     *
     * Runs on the decoded structure only, so it never consults the widget list and cannot recurse
     * into the layout building the way {@see self::removeWidgetsNotAvailableToUser()} must guard against.
     *
     * @param mixed $layout decoded layout as returned by json_decode()
     * @return mixed the layout with non-widget entries removed
     */
    private function removeNonWidgetModules($layout)
    {
        $hasColumnsProperty = is_object($layout) && isset($layout->columns);
        $columns = $hasColumnsProperty ? $layout->columns : $layout;

        // Columns and widgets may be encoded as arrays or as objects; handle both shapes so the
        // filtering cannot be sidestepped through the layout structure.
        if (!is_array($columns) && !is_object($columns)) {
            return $layout;
        }

        foreach ($columns as $key => $column) {
            if (!is_array($column) && !is_object($column)) {
                continue;
            }

            $widgets = array();

            foreach ($column as $widget) {
                $parameters = (array) (((array) $widget)['parameters'] ?? array());
                $module = isset($parameters['module']) && is_string($parameters['module']) ? $parameters['module'] : '';

                if ('api' === strtolower($module)) {
                    continue;
                }

                $widgets[] = $widget;
            }

            if (is_object($columns)) {
                $columns->{$key} = $widgets;
            } else {
                $columns[$key] = $widgets;
            }
        }

        if ($hasColumnsProperty) {
            $layout->columns = $columns;

            return $layout;
        }

        return $columns;
    }

    public function encodeLayout($layout)
    {
        return json_encode($layout);
    }

    public function getJsFiles(&$jsFiles)
    {
        $jsFiles[] = "plugins/Dashboard/javascripts/widgetMenu.js";
        $jsFiles[] = "plugins/Dashboard/javascripts/dashboardObject.js";
        $jsFiles[] = "plugins/Dashboard/javascripts/dashboardWidget.js";
        $jsFiles[] = "plugins/Dashboard/javascripts/dashboard.js";
    }

    public function getStylesheetFiles(&$stylesheets)
    {
        $stylesheets[] = "plugins/CoreHome/stylesheets/dataTable.less";
        $stylesheets[] = "plugins/Dashboard/stylesheets/dashboard.less";
        $stylesheets[] = "plugins/Dashboard/stylesheets/widget.less";
        $stylesheets[] = "plugins/Dashboard/vue/src/AddWidgetModal/AddWidgetModal.less";
    }

    public function deleteDashboardLayout($userLogin)
    {
        $this->getModel()->deleteAllLayoutsForUser($userLogin);
    }

    public function install()
    {
        Model::install();
    }

    public function uninstall()
    {
        Model::uninstall();
    }

    public function getClientSideTranslationKeys(&$translationKeys)
    {
        $translationKeys[] = 'Dashboard_AddPreviewedWidget';
        $translationKeys[] = 'Dashboard_WidgetPreview';
        $translationKeys[] = 'Dashboard_Maximise';
        $translationKeys[] = 'Dashboard_Minimise';
        $translationKeys[] = 'Dashboard_LoadingWidget';
        $translationKeys[] = 'Dashboard_WidgetNotFound';
        $translationKeys[] = 'Dashboard_DashboardCopied';
        $translationKeys[] = 'Dashboard_Dashboard';
        $translationKeys[] = 'Dashboard_RemoveDefaultDashboardNotPossible';
        $translationKeys[] = 'General_Close';
        $translationKeys[] = 'General_HelpResources';
        $translationKeys[] = 'General_Refresh';
        $translationKeys[] = 'Dashboard_ManageDashboard';
        $translationKeys[] = 'Dashboard_ExportThisDashboard';
        $translationKeys[] = 'Dashboard_AddAWidget';
        $translationKeys[] = 'Dashboard_ResetDashboard';
        $translationKeys[] = 'Dashboard_ChangeDashboardLayout';
        $translationKeys[] = 'Dashboard_RenameDashboard';
        $translationKeys[] = 'Dashboard_RemoveDashboard';
        $translationKeys[] = 'Dashboard_SetAsDefaultWidgets';
        $translationKeys[] = 'Dashboard_CopyDashboardToUser';
        $translationKeys[] = 'Dashboard_CreateNewDashboard';
        $translationKeys[] = 'General_Add';
        $translationKeys[] = 'General_Added';
    }
}
