/*!
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

vi.mock('CoreHome', () => ({
  ActivityIndicator: {},
  AjaxHelper: {
    fetch: vi.fn(),
    post: vi.fn(),
  },
  NotificationsStore: {
    show: vi.fn(),
    scrollToNotification: vi.fn(),
  },
  scrollToAnchorInUrl: vi.fn(),
  translate: (key: string) => key,
}));

vi.mock('../GroupedSettings/GroupedSettings.vue', () => ({ default: {} }));
vi.mock('../PasswordConfirmation/PasswordConfirmation.vue', () => ({ default: {} }));

import PluginSettings from './PluginSettings.vue';
import SettingsForSinglePlugin from './SettingsForSinglePlugin';

interface PluginSettingsDefinition {
  methods: {
    addSectionsToTableOfContents: () => void;
  };
}

function addSectionsToTableOfContents(settingsPerPlugin: SettingsForSinglePlugin[]) {
  const { methods } = PluginSettings as unknown as PluginSettingsDefinition;
  methods.addSectionsToTableOfContents.call({ settingsPerPlugin });
}

function getTocLabels() {
  return Array.from(document.querySelectorAll('#generalSettingsTOC a'))
    .map((link) => link.textContent?.trim());
}

describe('CorePluginsAdmin/PluginSettings', () => {
  beforeEach(() => {
    document.body.innerHTML = `
      <div id="generalSettingsTOC">
        Go to:
        <a href="#/archivingSettings">Archiving</a>
        <a href="#/mailSettings">Email server</a>
        <a href="#/brandingSettings">Branding</a>
        <a href="#/deleteDataSettings">Delete data</a>
        <a href="#/eventSettings">Event plugin</a>
      </div>
    `;
  });

  it('sorts core and plugin table of contents links alphabetically with pinned core links first', () => {
    addSectionsToTableOfContents([
      { pluginName: 'ZebraPlugin', settings: [] },
      {
        pluginName: 'CoreAdminHome',
        settings: [{ name: 'usageData', value: null, introduction: 'Usage data' }],
      },
      { pluginName: 'AlphaPlugin', settings: [] },
    ]);

    expect(getTocLabels()).toEqual([
      'Archiving',
      'Branding',
      'Alpha Plugin',
      'Delete data',
      'Email server',
      'Event plugin',
      'Usage data',
      'Zebra Plugin',
    ]);
  });

  it('keeps archiving and branding first regardless of their translated labels', () => {
    document.body.innerHTML = `
      <div id="generalSettingsTOC">
        Go to:
        <a href="#/archivingSettings">Zulu archiving</a>
        <a href="#/mailSettings">Email server</a>
        <a href="#/brandingSettings">Yellow branding</a>
      </div>
    `;

    addSectionsToTableOfContents([]);

    expect(getTocLabels()).toEqual([
      'Zulu archiving',
      'Yellow branding',
      'Email server',
    ]);
  });
});
