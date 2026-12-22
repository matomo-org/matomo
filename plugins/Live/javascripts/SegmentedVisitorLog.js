var SegmentedVisitorLog = function() {

    function getDataTableFromApiMethod(apiMethod)
    {
        var div = $(require('piwik/UI').DataTable.getDataTableByReport(apiMethod));
        if (div.length && div.data('uiControlObject')) {
            return div.data('uiControlObject');
        }
    }

    function getLabelFromTr ($tr, apiMethod) {
        var label;

        if (apiMethod && 0 === apiMethod.indexOf('Actions.')) {
            // for now only use this for Actions... I know a hack :( Otherwise in Search Engines
            // it would show "http://www.searchenginename.org" instead of "SearchEngineName"
            label = $tr.attr('data-url-label');
        }

        if (!label) {
            label = $tr.find('.label .value').text();
        }

        if (label) {
            label = $.trim(label);
        }

        return label;
    }


    function getDimensionFromApiMethod(apiMethod)
    {
        if (!apiMethod) {
            return;
        }

        var dataTable = getDataTableFromApiMethod(apiMethod);
        var metadata  = getMetadataFromDataTable(dataTable);

        if (metadata && metadata.dimension) {
            return metadata.dimension;
        }
    }

    function getMetadataFromDataTable(dataTable)
    {
        if (dataTable) {

            return dataTable.getReportMetadata();
        }
    }

    function findTitleOfRowHavingRawSegmentValue(apiMethod, rawSegmentValue)
    {
        var $tr = $('[data-report="' + apiMethod + '"] tr[data-segment-filter="' + rawSegmentValue + '"]').first();

        return getLabelFromTr($tr, apiMethod);
    }

    function setPopoverTitle(apiMethod, segment, index, rowSegment) {
        var dataTable = getDataTableFromApiMethod(apiMethod);

        if (!dataTable) {
            if (index < 15) {
                // this is needed when the popover is opened before the dataTable is there which can often
                // happen when opening the popover directly via URL (broadcast.popoverHandler)
                setTimeout(function () {
                    setPopoverTitle(apiMethod, segment, index + 1, rowSegment);
                }, 150);
            }
            return;
        }

        var segmentName = getDimensionFromApiMethod(apiMethod);
        var displayedSegment = rowSegment || segment;
        var segmentValue = findTitleOfRowHavingRawSegmentValue(apiMethod, displayedSegment);

        // Without a matching row (e.g. a popover opened from a URL) there is no label to show,
        // so name the conditions instead of showing an empty value
        if (!segmentName || (displayedSegment && (!segmentValue || displayedSegment.indexOf(';') > 0))) {
            segmentName = _pk_translate('General_Segment');
            var segmentParts = displayedSegment.split(';');
            segmentValue = segmentParts.join(' ' + _pk_translate('General_And') + ' ');
        }

        segmentName = piwikHelper.escape(segmentName);
        segmentName = piwikHelper.htmlEntities(segmentName);
        segmentValue = piwikHelper.escape(segmentValue);
        segmentValue = piwikHelper.htmlEntities(segmentValue);
        segmentName = segmentName.replace(/(&amp;)(#[0-9]{2,5};)/g, '&$2');
        segmentValue = segmentValue.replace(/(&amp;)(#[0-9]{2,5};)/g, '&$2');

        var title = _pk_translate('Live_SegmentedVisitorLogTitle', [segmentName, segmentValue]);

        Piwik_Popover.setTitle(title);
    }

    function show(apiMethod, segment, extraParams) {

        if (!piwik.visitorLogEnabled) {
            console.error('Visitor Log was disabled in website settings');
            return;
        }

        // open the popover
        var box = Piwik_Popover.showLoading('Segmented Visits Log');
        box.addClass('segmentedVisitorLogPopover');


        var callback = function (html) {
            Piwik_Popover.setContent(html);

            // remove title returned from the server. Only the heading: the report header around it
            // is what hosts the export and the actions, so dropping the whole host would take them
            // with it (same as PagePerformance.js, which shows the report in a popover too).
            var title = box.find('.enrichedHeadline').closest('h2');

            // if the enriched headline has been already parsed, there might be additional content,
            // so we prefer using the original title, which the headline renders on its own element
            // @see plugins/CoreHome/vue/src/EnrichedHeadline/EnrichedHeadline.vue
            if (title.find('.enrichedHeadline__title')) {
                var defaultTitle = title.find('.enrichedHeadline__title').text();
            } else {
                var defaultTitle = title.text();
            }

            if (title.length) {
                title.remove();
            }

            Piwik_Popover.setTitle(defaultTitle);

            setPopoverTitle(apiMethod, segment, 0, extraParams.intersectSegment);
        };

        // prepare loading the popover contents
        var requestParams = {
            segment: encodeURIComponent(segment),
            disableLink: 1,
            small: 1,
            enableAddNewSegment: 1,
        };

        $.extend(requestParams, extraParams);

        // Pin routing after the merge so it cannot be overridden.
        requestParams.module = 'Live';
        requestParams.action = 'indexVisitorLog';

        var ajaxRequest = new ajaxHelper();
        ajaxRequest.addParams(requestParams, 'get');
        ajaxRequest.withTokenInUrl();
        ajaxRequest.setCallback(callback);
        ajaxRequest.setFormat('html');
        ajaxRequest.send();
    }

    /**
     * Opens the segmented visits log through the popover URL parameter, like the row action does, so the
     * log is shown again when a popover opened from it, such as the visitor profile, is closed.
     */
    function launch(apiMethod, segment, extraParams) {
        DataTable_RowActions_Registry.getActionByName('SegmentVisitorLog')
            .createInstance(null)
            .openPopover(apiMethod, segment, extraParams || {});
    }

    return {
        show: show,
        launch: launch
    }
}();
