/*!
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

import { DirectiveBinding } from 'vue';
import ReportExport, { ReportExportArgs } from './ReportExport';

const { $ } = window;

// Only whether the popover opens, and what it is opened with, is under test here; the real one
// resolves export URLs against a live report and reports its own render errors.
type Attrs = Record<string, unknown>;
const popoverAttrs = vi.hoisted(() => [] as Attrs[]);
vi.mock('./ReportExportPopover.vue', () => ({
  default: {
    name: 'ReportExportPopoverStub',
    setup(_: unknown, { attrs }: { attrs: Attrs }) {
      popoverAttrs.push({ ...attrs });
      return () => null;
    },
  },
}));

describe('ReportExport directive', () => {
  let showLoading: ReturnType<typeof vi.fn>;

  const args: ReportExportArgs = {
    reportTitle: 'Device type',
    requestParams: {},
    reportFormats: { CSV: 'CSV' },
    apiMethod: 'DevicesDetection.getType',
    maxFilterLimit: 100,
  };

  beforeEach(() => {
    popoverAttrs.length = 0;
    showLoading = vi.fn();
    (window as unknown as { Piwik_Popover: unknown }).Piwik_Popover = {
      showLoading,
      setTitle: vi.fn(),
      setContent: vi.fn(),
      onClose: vi.fn(),
      close: vi.fn(),
    };
  });

  afterEach(() => {
    document.body.innerHTML = '';
  });

  function mountIconIn(html: string): HTMLElement {
    document.body.innerHTML = html;
    const icon = document.querySelector('#icon') as HTMLElement;
    ReportExport.mounted(icon, { value: args } as DirectiveBinding<ReportExportArgs>);
    return icon;
  }

  // The popover has no close button while loading, so opening it before the report is resolved
  // strands it on screen for good when there is nothing to describe.
  it('should not open the popover when the icon belongs to no single report', () => {
    const icon = mountIconIn(`
      <div class="col">
        <div class="widget">
          <div class="widgetTop"><div vue-entry="CoreHome.ReportHeader"><a id="icon"></a></div></div>
          <div class="widgetContent"></div>
        </div>
        <div class="widget">
          <div class="widgetContent"><div class="dataTable" id="neighbour"></div></div>
        </div>
      </div>`);
    $('#neighbour').data('uiControlObject', { param: { filter_limit: 25 }, numberOfSubtables: 0 });

    icon.click();

    expect(showLoading).not.toHaveBeenCalled();
  });

  // Positive control: proves the click handler runs at all, so the assertion above is about the
  // guard rather than about a listener that never fired.
  it('should open the popover for an icon inside its report', () => {
    const icon = mountIconIn(`
      <div class="card-content">
        <div class="dataTable" id="report"><a id="icon"></a></div>
      </div>`);
    $('#report').data('uiControlObject', { param: { filter_limit: 25 }, numberOfSubtables: 0 });

    icon.click();

    expect(showLoading).toHaveBeenCalledWith('Export');
  });

  // Vue passes a new binding on every render, so a handler holding the mounted one exports the
  // report the icon described before, e.g. Product Name after switching to Product SKU.
  it('should export the report the icon was last rendered for', () => {
    const icon = mountIconIn(`
      <div class="card-content">
        <div class="dataTable" id="report"><a id="icon"></a></div>
      </div>`);
    $('#report').data('uiControlObject', { param: { filter_limit: 25 }, numberOfSubtables: 0 });

    ReportExport.updated(icon, {
      value: { ...args, reportTitle: 'Product SKU', apiMethod: 'Goals.getItemsSku' },
    } as DirectiveBinding<ReportExportArgs>);
    icon.click();

    const { setTitle } = (window as unknown as { Piwik_Popover: { setTitle: ReturnType<typeof vi.fn> } })
      .Piwik_Popover;
    expect(setTitle).toHaveBeenCalledWith(expect.stringContaining('Product SKU'));
  });

  // The export should match the report on screen: an unflattened report with subtables must not
  // open the popover with "flat" ticked, or the export silently differs from what the user sees.
  it('should open the popover unflattened when the report is shown hierarchical', () => {
    const icon = mountIconIn(`
      <div class="card-content">
        <div class="dataTable" id="report"><a id="icon"></a></div>
      </div>`);
    $('#report').data('uiControlObject', {
      param: { filter_limit: 25, flat: 0 },
      numberOfSubtables: 3,
    });
    ReportExport.updated(icon, {
      value: { ...args, canExportFlat: true },
    } as DirectiveBinding<ReportExportArgs>);

    icon.click();

    expect(popoverAttrs).toHaveLength(1);
    expect(popoverAttrs[0].canExportFlat).toBe(true);
    expect(popoverAttrs[0].initialOptionFlat).toBe(false);
  });

  it('should open the popover flattened when the report is shown flat', () => {
    const icon = mountIconIn(`
      <div class="card-content">
        <div class="dataTable" id="report"><a id="icon"></a></div>
      </div>`);
    $('#report').data('uiControlObject', {
      param: { filter_limit: 25, flat: 1 },
      numberOfSubtables: 0,
    });
    ReportExport.updated(icon, {
      value: { ...args, canExportFlat: true },
    } as DirectiveBinding<ReportExportArgs>);

    icon.click();

    expect(popoverAttrs).toHaveLength(1);
    expect(popoverAttrs[0].initialOptionFlat).toBe(true);
  });
});
