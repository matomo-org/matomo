/*!
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

import Matomo from './Matomo';

type TestWindow = Window & {
  CoreHome?: Record<string, unknown>;
};

describe('CoreHome/Matomo', () => {
  describe('updateTitle', () => {
    const testWindow = window as TestWindow;
    let originalSiteName: string;
    let originalCurrentSiteName: string;

    beforeEach(() => {
      originalSiteName = Matomo.siteName;
      originalCurrentSiteName = Matomo.currentSiteName;

      testWindow.CoreHome = {
        ReportingMenuStore: {
          findSubcategory: () => ({
            category: { name: 'Visitors' },
            subcategory: { name: 'Overview' },
          }),
          fetchMenuItems: () => Promise.resolve(),
        },
      };

      // the segment label comes from the comparisons store, so the test does not depend on the DOM
      testWindow.CoreHome.ComparisonStoreInstance = {
        getSegmentComparisons: () => [],
      };

      document.title = '';
    });

    afterEach(() => {
      Matomo.siteName = originalSiteName;
      Matomo.currentSiteName = originalCurrentSiteName;
      delete testWindow.CoreHome;
    });

    it('uses the decoded site name so that apostrophes are not shown as HTML entities', async () => {
      Matomo.siteName = 'John&#039;s Website';
      Matomo.currentSiteName = 'John\'s Website';

      await Matomo.updateTitle('', '', 'General_Visitors', 'General_Overview');

      expect(document.title).toMatch(/^John's Website - Visitors > Overview - /);
      expect(document.title).not.toContain('&#039;');
    });

    it('decodes the site name when the decoded site name is not available', async () => {
      Matomo.siteName = 'John&#039;s &amp; Jane&#039;s Website';
      delete (Matomo as Partial<typeof Matomo>).currentSiteName;

      await Matomo.updateTitle('', '', 'General_Visitors', 'General_Overview');

      expect(document.title).toMatch(/^John's & Jane's Website - Visitors > Overview - /);
      expect(document.title).not.toContain('&#039;');
      expect(document.title).not.toContain('&amp;');
    });

    it('leaves the site name out of the title when no site name is available', async () => {
      delete (Matomo as Partial<typeof Matomo>).siteName;
      delete (Matomo as Partial<typeof Matomo>).currentSiteName;

      await Matomo.updateTitle('', '', 'General_Visitors', 'General_Overview');

      expect(document.title).toMatch(/^Visitors > Overview - /);
    });
  });
});
