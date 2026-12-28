/*!
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

var fs = require('fs');
var path = require('path');

(function () {
    describe('JqplotStackedBarEvolutionGraphDataTable', function () {

        var exports = {};

        beforeAll(function () {
            var originalRequire = window.require;

            // the stacked bar graph extends the class jqplot.js defines on top of DataTable
            exports.DataTable = function () {};
            exports.DataTable.prototype = {};
            exports.DataTable.registerFooterIconHandler = function () {};

            window.require = function () { return exports; };

            try {
                window.eval(fs.readFileSync(path.join(__dirname, '../../../libs/jqplot/jqplot-custom.min.js'), 'utf8'));
                window.eval(fs.readFileSync(path.join(__dirname, '../../CoreVisualizations/javascripts/jqplot.js'), 'utf8'));
                window.eval(fs.readFileSync(path.join(__dirname, 'jqplotStackedBarEvolutionGraph.js'), 'utf8'));
            } finally {
                window.require = originalRequire;
            }
        });

        /**
         * Returns the y-axis ticks for two stacked series, given as one array of values per series.
         */
        function getTicksForSeries(firstSeries, secondSeries) {
            var graph = Object.create(exports.JqplotStackedBarEvolutionGraphDataTable.prototype);
            graph.jqplotParams = { series: [{ yaxis: 'yaxis' }, { yaxis: 'yaxis' }] };
            graph.data = [firstSeries, secondSeries];

            var axis = {};
            graph.setYTicksForAxis('yaxis', axis);

            return axis.ticks;
        }

        it('should scale the axis to stacked totals below 1 instead of using whole-number ticks', function () {
            expect(getTicksForSeries([0.1, 0.2], [0.05, 0.15])).toEqual([0, 0.2, 0.4]);
        });

        it('should use a decimal step that fits small totals without rounding artefacts', function () {
            expect(getTicksForSeries([0.03, 0.05], [0.01, 0.03])).toEqual([0, 0.05, 0.1]);
        });

        it('should not use a step below 0.01', function () {
            expect(getTicksForSeries([0.001, 0.002], [0.001, 0.001])).toEqual([0, 0.01, 0.02]);
        });

        it('should keep whole-number ticks for stacked totals of 1 and above', function () {
            expect(getTicksForSeries([1.2, 0.9], [1.1, 1.4])).toEqual([0, 2, 4]);
        });

        it('should keep whole-number ticks when every value is zero', function () {
            expect(getTicksForSeries([0, 0], [0, 0])).toEqual([0, 1, 2]);
        });
    });
}());
