/*!
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

import { defineComponent } from 'vue';
import { mount } from '@vue/test-utils';

// FormField pulls in every field component, and they import from CoreHome as well, so the mock
// has to cover what they use and not only what FormField itself needs. The factory is hoisted,
// so everything it refers to has to be defined inside it.
vi.mock('CoreHome', async () => {
  // encodes like the real MatomoUrl.stringify(), which keeps a page URL value inside the link
  const { default: $ } = await import('jquery');
  const stubComponent = defineComponent({ template: '<div/>' });
  const stubDirective = {};

  // the notes get a text with the same placeholders as the real ones, so that the tests can check
  // where the link sits in the sentence. The key and the policy title lead, so that a test fails
  // when either the wrong note or the wrong policy is shown.
  const noteText = (key: string) => (key.endsWith('Config')
    ? '%1$s is enforced by the config file.'
    : '%1$s is enforced. Superusers can change it from the %2$soverview%3$s.');

  return {
    translate: (key: string, ...args: string[]) => (key.startsWith('PrivacyManager_PolicyControlledSetting')
      ? `${key}|${noteText(key).replace(/%(\d)\$s/g, (match, index) => args[Number(index) - 1])}`
      : [key, ...args].join('|')),
    MatomoUrl: {
      stringify: (params: Record<string, unknown>) => $.param(params),
      urlParsed: { value: {} },
    },
    // only the slot matters here; context and noclear fall through as attributes
    Notification: defineComponent({
      template: '<div class="notification"><slot/></div>',
    }),
    useExternalPluginComponent: () => stubComponent,
    Matomo: {
      helper: { normalize: (value: string) => value.toLowerCase() },
      hasSuperUserAccess: true,
    },
    debounce: (callback: (...args: unknown[]) => unknown) => callback,
    FocusAnywhereButHere: stubDirective,
    FocusIf: stubDirective,
    FieldArray: stubComponent,
    MultiPairField: stubComponent,
    PasswordRule: stubComponent,
    PasswordStrength: stubComponent,
    SiteRef: stubComponent,
    SiteSelector: stubComponent,
  };
});

import { Matomo, MatomoUrl } from 'CoreHome';
import FormField from './FormField.vue';
import { CompliancePolicyControl } from './compliancePolicy';

// the concrete field components reach for these on mount; the note under test does not depend on
// them, so they only have to exist
beforeAll(() => {
  (window as unknown as Record<string, unknown>).Materialize = { updateTextFields: () => {} };
  (window as unknown as Record<string, unknown>).vueSanitize = (value: string) => value;
});

function control(overrides: Partial<CompliancePolicyControl> = {}): CompliancePolicyControl {
  return {
    policyTitle: 'CNIL',
    scope: 'instance',
    constraintType: 'exact',
    ...overrides,
  };
}

function mountField(compliancePolicyControlled?: Record<string, CompliancePolicyControl>) {
  // eslint-disable-next-line @typescript-eslint/no-explicit-any
  return mount(FormField as any, {
    props: {
      modelValue: 'a value',
      formField: {
        name: 'a_setting',
        title: 'A setting',
        uiControl: 'text',
        ...(compliancePolicyControlled
          ? { extraMetadata: { compliancePolicyControlled, idSite: 1 } }
          : {}),
      },
    },
    global: {
      mocks: {
        // the templates call translate() as a global, separately from the import the note uses
        translate: (key: string, ...args: string[]) => [key, ...args].join('|'),
        $sanitize: (html: string) => html,
      },
    },
  });
}

describe('FormField compliance policy note', () => {
  it('shows no note for a field no policy controls', () => {
    expect(mountField().find('.notification').exists()).toBe(false);
  });

  it.each([
    ['config', 'PrivacyManager_PolicyControlledSettingLockedNoticeConfig'],
    ['instance', 'PrivacyManager_PolicyControlledSettingLockedNoticeInstance'],
    ['site', 'PrivacyManager_PolicyControlledSettingLockedNoticeWebsite'],
  ])('names the %s scope in the note of a locked field', (scope, expectedKey) => {
    const wrapper = mountField({
      cnil: control({ scope: scope as CompliancePolicyControl['scope'], constraintType: 'exact' }),
    });

    expect(wrapper.find('.notification').text()).toContain(`${expectedKey}|CNIL`);
  });

  it.each([
    ['config', 'PrivacyManager_PolicyControlledSettingConstrainedNoticeConfig'],
    ['instance', 'PrivacyManager_PolicyControlledSettingConstrainedNoticeInstance'],
    ['site', 'PrivacyManager_PolicyControlledSettingConstrainedNoticeWebsite'],
  ])('names the %s scope in the note of a bounded field', (scope, expectedKey) => {
    const wrapper = mountField({
      cnil: control({ scope: scope as CompliancePolicyControl['scope'], constraintType: 'min' }),
    });

    expect(wrapper.find('.notification').text()).toContain(`${expectedKey}|CNIL`);
  });

  it('describes the field as locked when any one policy leaves no alternative', () => {
    const wrapper = mountField({
      bounded: control({ constraintType: 'min' }),
      exact: control({ constraintType: 'exact' }),
    });

    expect(wrapper.find('.notification').text())
      .toContain('PrivacyManager_PolicyControlledSettingLockedNoticeInstance');
  });

  it('reports the furthest reaching scope when policies disagree', () => {
    // mirrors CompliancePolicy::getEnforcementScope(): a value pinned in the config file cannot
    // be changed from the dashboard, and an instance wide policy already covers every website
    const wrapper = mountField({
      site: control({ scope: 'site' }),
      config: control({ scope: 'config' }),
    });

    expect(wrapper.find('.notification').text())
      .toContain('PrivacyManager_PolicyControlledSettingLockedNoticeConfig');
  });

  describe('link to the compliance overview', () => {
    afterEach(() => {
      Matomo.hasSuperUserAccess = true;
      MatomoUrl.urlParsed.value = {};
    });

    it.each([
      ['instance', 'exact', 'PrivacyManager_PolicyControlledSettingLockedNoticeInstance'],
      ['site', 'min', 'PrivacyManager_PolicyControlledSettingConstrainedNoticeWebsite'],
    ])('puts the link inside the sentence of a %s/%s note for a superuser', (scope, constraintType, key) => {
      const wrapper = mountField({
        cnil: control({
          scope: scope as CompliancePolicyControl['scope'],
          constraintType: constraintType as CompliancePolicyControl['constraintType'],
        }),
      });
      const note = wrapper.find('.notification');
      const links = note.findAll('a');

      expect(note.text()).toBe(`${key}|CNIL is enforced. Superusers can change it from the overview.`);
      expect(links).toHaveLength(1);
      expect(links[0].text()).toBe('overview');
      expect(links[0].attributes('href')).toContain('module=PrivacyManager');
      expect(links[0].attributes('href')).toContain('action=compliance');
    });

    it('keeps markup from the page URL inside the link address', () => {
      // the note is rendered as HTML and the link reuses the parameters of the page URL, which
      // anyone can put in a link they send to a superuser
      MatomoUrl.urlParsed.value = { segment: '"><img src=x onerror=alert(1)>' };

      const note = mountField({ cnil: control({ scope: 'instance' }) }).find('.notification');
      const links = note.findAll('a');

      expect(note.find('img').exists()).toBe(false);
      expect(note.text()).toBe(
        'PrivacyManager_PolicyControlledSettingLockedNoticeInstance|CNIL is enforced. Superusers can change it from the overview.',
      );
      expect(links).toHaveLength(1);
      expect(links[0].attributes('href')).toContain('segment=%22%3E%3Cimg%20src%3Dx%20onerror%3Dalert(1)%3E');
    });

    it('shows the same sentence without a link to a user who is not a superuser', () => {
      Matomo.hasSuperUserAccess = false;

      const wrapper = mountField({ cnil: control({ scope: 'instance' }) });
      const note = wrapper.find('.notification');

      expect(note.text()).toBe(
        'PrivacyManager_PolicyControlledSettingLockedNoticeInstance|CNIL is enforced. Superusers can change it from the overview.',
      );
      expect(note.find('a').exists()).toBe(false);
    });

    it.each([true, false])('offers no link when the value is pinned in the config file (superuser: %s)', (isSuperUser) => {
      Matomo.hasSuperUserAccess = isSuperUser;

      const wrapper = mountField({ cnil: control({ scope: 'config' }) });
      const note = wrapper.find('.notification');

      expect(note.text()).toBe(
        'PrivacyManager_PolicyControlledSettingLockedNoticeConfig|CNIL is enforced by the config file.',
      );
      expect(note.find('a').exists()).toBe(false);
    });
  });
});
