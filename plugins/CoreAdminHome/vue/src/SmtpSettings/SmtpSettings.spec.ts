/*!
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

import { flushPromises, mount } from '@vue/test-utils';

const mockPost = jest.fn(
  // eslint-disable-next-line @typescript-eslint/no-unused-vars
  (..._args: unknown[]): Promise<Record<string, unknown>> => Promise.resolve(
    { hasClientSecret: true },
  ),
);
const mockRemoveNotification = jest.fn();

jest.mock('CoreHome', () => ({
  AjaxHelper: { post: (...args: unknown[]) => mockPost(...args) },
  AutoClearPassword: {},
  ContentBlock: { template: '<div><slot></slot></div>' },
  Matomo: { helper: { htmlEntities: (value: string) => value } },
  NotificationsStore: {
    show: jest.fn(),
    scrollToNotification: jest.fn(),
    remove: (...args: unknown[]) => mockRemoveNotification(...args),
  },
  translate: (key: string) => key,
}), { virtual: true });

jest.mock('CorePluginsAdmin', () => ({
  Field: {
    props: ['name', 'modelValue', 'inlineHelp', 'disabled'],
    emits: ['update:modelValue'],
    template: '<input :name="name" :value="modelValue" :data-help="inlineHelp" :disabled="disabled"'
      + ' @input="$emit(\'update:modelValue\', $event.target.value)" />',
  },
  Form: {},
  PasswordConfirmation: {
    emits: ['confirmed'],
    template: '<button class="confirm" @click="$emit(\'confirmed\', \'my-password\')"></button>',
  },
  SaveButton: { template: '<button></button>' },
}), { virtual: true });

import SmtpSettings from './SmtpSettings.vue';

function mountWithStoredOAuthSettings(type = 'Xoauth2', storedMail: Record<string, string> = {}) {
  return mount(SmtpSettings, {
    props: {
      mail: {
        transport: 'smtp',
        host: 'smtp.example.test',
        port: 587,
        type,
        username: 'sender@example.test',
        password: '',
        oauth_token_url: 'https://login.example.test/token',
        oauth_client_id: 'the-client-id',
        oauth_client_secret: '*****',
        oauth_scope: 'https://mail.example.test/.default',
        noreply_email_address: 'noreply@example.test',
        noreply_email_name: 'Matomo',
        encryption: 'tls',
        ...storedMail,
      },
      mailTypes: {},
      mailEncryptions: {},
    },
    global: { config: { globalProperties: { translate: (key: string) => key } as never } },
  });
}

async function save(wrapper: ReturnType<typeof mountWithStoredOAuthSettings>) {
  await wrapper.find('.confirm').trigger('click');

  return mockPost.mock.calls[mockPost.mock.calls.length - 1][1] as Record<string, unknown>;
}

describe('CoreAdminHome/SmtpSettings.vue', () => {
  beforeEach(() => {
    mockPost.mockClear();
    mockRemoveNotification.mockClear();
  });

  it('removes the Microsoft 365 password login warning once the saved settings no longer use a password', async () => {
    mockPost.mockResolvedValueOnce({
      hasClientSecret: true,
      smtpPasswordLoginWarningApplies: false,
    });
    await save(mountWithStoredOAuthSettings());
    await flushPromises();

    expect(mockRemoveNotification).toHaveBeenCalledWith('SmtpBasicAuthRetirementMicrosoft');
  });

  it('keeps the Microsoft 365 password login warning while the saved settings still use a password', async () => {
    mockPost.mockResolvedValueOnce({
      hasClientSecret: true,
      smtpPasswordLoginWarningApplies: true,
    });
    await save(mountWithStoredOAuthSettings());
    await flushPromises();

    expect(mockRemoveNotification).not.toHaveBeenCalled();
  });

  it('does not send the stored client secret back when it was not changed', async () => {
    const posted = await save(mountWithStoredOAuthSettings());

    expect(posted.mailOAuthTokenUrl).toBe('https://login.example.test/token');
    expect(posted).not.toHaveProperty('mailOAuthClientSecret');
  });

  it('sends the client secret once it was entered', async () => {
    const wrapper = mountWithStoredOAuthSettings();

    await wrapper.find('[name="mailOAuthClientSecret"]').setValue('a-new-secret');

    expect((await save(wrapper)).mailOAuthClientSecret).toBe('a-new-secret');
  });

  it('does not send a client secret entered before switching to the certificate', async () => {
    const wrapper = mountWithStoredOAuthSettings();

    await wrapper.find('[name="mailOAuthClientSecret"]').setValue('a-new-secret');
    await wrapper.find('[name="mailOAuthCredentialType"]').setValue('certificate');
    const posted = await save(wrapper);

    expect(posted.mailOAuthCredentialType).toBe('certificate');
    expect(posted).not.toHaveProperty('mailOAuthClientSecret');
  });

  it('drops the stored client secret when the SMTP server changes', async () => {
    const wrapper = mountWithStoredOAuthSettings();

    await wrapper.find('[name="mailHost"]').setValue('another.example.test');

    expect((await save(wrapper)).mailOAuthClientSecret).toBe('');
  });

  it.each([
    ['mailHost', 'another.example.test'],
    ['mailOAuthTokenUrl', 'https://another.example.test/token'],
    ['mailOAuthClientId', 'another-client-id'],
    ['mailOAuthScope', 'https://another.example.test/.default'],
  ])('does not send a saved client secret again after %s changed', async (field, value) => {
    const wrapper = mountWithStoredOAuthSettings();

    await wrapper.find('[name="mailOAuthClientSecret"]').setValue('a-new-secret');
    await save(wrapper);
    await flushPromises();
    await wrapper.find(`[name="${field}"]`).setValue(value);

    expect((await save(wrapper)).mailOAuthClientSecret).toBe('');
  });

  it('shows a client secret as stored once it was saved', async () => {
    const wrapper = mountWithStoredOAuthSettings('Xoauth2', { oauth_client_secret: '' });

    await wrapper.find('[name="mailOAuthClientSecret"]').setValue('a-new-secret');
    await save(wrapper);
    await flushPromises();

    expect((wrapper.find('[name="mailOAuthClientSecret"]').element as HTMLInputElement).value).toBe('******');
    expect(await save(wrapper)).not.toHaveProperty('mailOAuthClientSecret');
  });

  it('does not show a client secret as stored once the server removed it', async () => {
    const wrapper = mountWithStoredOAuthSettings();

    mockPost.mockResolvedValueOnce({ hasClientSecret: false });
    await save(wrapper);
    await flushPromises();

    expect((wrapper.find('[name="mailOAuthClientSecret"]').element as HTMLInputElement).value).toBe('');
  });

  it('does not send a client secret entered before switching to another login method', async () => {
    const wrapper = mountWithStoredOAuthSettings();

    await wrapper.find('[name="mailOAuthClientSecret"]').setValue('a-new-secret');
    await wrapper.find('[name="mailType"]').setValue('Login');

    expect(await save(wrapper)).not.toHaveProperty('mailOAuthClientSecret');
  });

  it('does not show a password as stored after a save with OAuth 2.0', async () => {
    const wrapper = mountWithStoredOAuthSettings('Login', { password: '*****' });

    await wrapper.find('[name="mailType"]').setValue('Xoauth2');
    await save(wrapper);
    await flushPromises();
    await wrapper.find('[name="mailType"]').setValue('Login');

    expect((wrapper.find('[name="mailPassword"]').element as HTMLInputElement).value).toBe('');
    expect(await save(wrapper)).not.toHaveProperty('mailPassword');
  });

  it('still shows the stored certificate after a save that changed the scope', async () => {
    const wrapper = mountWithStoredOAuthSettings('Xoauth2', { oauth_certificate_path: '/etc/matomo/cert.pem' });

    await wrapper.find('[name="mailOAuthScope"]').setValue('https://other.example.test/.default');
    await wrapper.find('[name="mailOAuthClientSecret"]').setValue('a-new-secret');
    await save(wrapper);
    await flushPromises();
    await wrapper.find('[name="mailOAuthCredentialType"]').setValue('certificate');

    expect(wrapper.find('[name="mailOAuthCredentialType"]').attributes('data-help'))
      .toBe('CoreAdminHome_SmtpOAuthCertificateConfigured');
  });

  it.each(['Login', 'Xoauth2'])('locks the SMTP server for %s when a certificate is set up', (type) => {
    const mailHost = mountWithStoredOAuthSettings(type, { oauth_certificate_path: '/etc/matomo/cert.pem' })
      .find('[name="mailHost"]');

    expect(mailHost.attributes('disabled')).toBeDefined();
    expect(mailHost.attributes('data-help')).toBe('CoreAdminHome_SmtpOAuthCertificateServerLocked');
  });

  it('does not lock the SMTP server without a certificate', () => {
    const mailHost = mountWithStoredOAuthSettings().find('[name="mailHost"]');

    expect(mailHost.attributes('disabled')).toBeUndefined();
    expect(mailHost.attributes('data-help')).toBeUndefined();
  });

  it.each([
    ['secret', {}],
    ['secret', { oauth_credential_type: 'secret' }],
    ['certificate', { oauth_credential_type: ' Certificate ' }],
  ])('posts the credential type %s stored as %j', async (expected, storedMail) => {
    const posted = await save(mountWithStoredOAuthSettings('Xoauth2', storedMail));

    expect(posted.mailOAuthCredentialType).toBe(expected);
  });

  it('only shows what applies to the selected authentication method', () => {
    const oauthFields = [
      'mailOAuthTokenUrl',
      'mailOAuthClientId',
      'mailOAuthCredentialType',
      'mailOAuthClientSecret',
      'mailOAuthScope',
    ];
    const password = mountWithStoredOAuthSettings('Login');
    const oauth = mountWithStoredOAuthSettings('Xoauth2');
    const fields = (wrapper: typeof oauth) => wrapper
      .findAll('[name="mailPassword"], [name^="mailOAuth"]').map((field) => field.attributes('name'));

    expect(fields(password)).toEqual(['mailPassword']);
    expect(fields(oauth)).toEqual(oauthFields);
    // FormField does not restore an inline help that was removed, so every method needs a help text
    expect(password.find('[name="mailType"]').attributes('data-help')).toBe('General_OnlyUsedIfUserPwdIsSet');
    expect(oauth.find('[name="mailType"]').attributes('data-help')).toBe('CoreAdminHome_SmtpOAuthAuthenticationHelp');
  });
});
