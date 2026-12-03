/*!
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

import { flushPromises, mount } from '@vue/test-utils';

vi.mock('CoreHome', () => ({
  Alert: { template: '<div class="alert"><slot /></div>' },
  NumberFormatter: { formatNumber: (value: number) => `${value}` },
  translate: (key: string, ...args: unknown[]) => (args.length ? `${key}|${args.join(',')}` : key),
}));
vi.mock('../ReportPicker/ReportPicker.vue', () => ({ default: { template: '<div class="picker" />' } }));
vi.mock('../api', () => ({
  errorMessage: (error: Error) => error.message,
  errorText: (error: Error) => error.message,
  fetchMentionableUsers: vi.fn(),
}));

import CommentComposer from './CommentComposer.vue';
import { fetchMentionableUsers } from '../api';
import { MentionableUser } from '../types';
import { clearDraft, draftKey, getDraft } from '../drafts';

const REFERENCE = { siteId: 1, referenceType: 'testobject', referenceId: 'a' };

function deferred<T>() {
  let resolve!: (value: T) => void;
  const promise = new Promise<T>((res) => { resolve = res; });
  return { promise, resolve };
}

function mountComposer(props: Record<string, unknown> = {}) {
  return mount(CommentComposer, {
    props: { reference: REFERENCE, submit: vi.fn(() => Promise.resolve()), ...props },
    attachTo: document.body,
  });
}

async function type(wrapper: ReturnType<typeof mountComposer>, text: string) {
  const textarea = wrapper.find('textarea');
  const element = textarea.element as HTMLTextAreaElement;
  element.value = text;
  element.setSelectionRange(text.length, text.length);
  await textarea.trigger('input');
}

function user(login: string): MentionableUser {
  return { login, name: login };
}

describe('Comments/CommentComposer', () => {
  beforeEach(() => {
    vi.useFakeTimers();
    vi.mocked(fetchMentionableUsers).mockReset();
  });
  afterEach(() => {
    vi.useRealTimers();
  });

  describe('B6: mention suggestions', () => {
    it('only shows the answer to the latest query, whatever the order of the answers', async () => {
      const first = deferred<MentionableUser[]>();
      const second = deferred<MentionableUser[]>();
      vi.mocked(fetchMentionableUsers)
        .mockReturnValueOnce(first.promise)
        .mockReturnValueOnce(second.promise);
      const wrapper = mountComposer();

      await type(wrapper, '@al');
      vi.runAllTimers();
      await type(wrapper, '@bo');
      vi.runAllTimers();

      second.resolve([user('bob')]);
      await flushPromises();
      first.resolve([user('alice')]);
      await flushPromises();

      const suggestions = wrapper.findAll('.commentComposer__suggestionName').map((s) => s.text());
      expect(suggestions).toEqual(['bob']);

      await wrapper.find('textarea').trigger('keydown', { key: 'Enter' });
      await flushPromises();
      expect(wrapper.vm.$data.text).toBe('@bob ');
      wrapper.unmount();
    });

    it('can not select the suggestions of a previous query (Enter does not mention them)', async () => {
      vi.mocked(fetchMentionableUsers).mockResolvedValueOnce([user('alice')]);
      const pending = deferred<MentionableUser[]>();
      vi.mocked(fetchMentionableUsers).mockReturnValueOnce(pending.promise);
      const wrapper = mountComposer();

      await type(wrapper, '@al');
      vi.runAllTimers();
      await flushPromises();
      expect(wrapper.findAll('.commentComposer__suggestionName').map((s) => s.text())).toEqual(['alice']);

      await type(wrapper, '@alz');
      expect(wrapper.findAll('.commentComposer__suggestionName').length).toBe(0);
      await wrapper.find('textarea').trigger('keydown', { key: 'Enter' });
      expect(wrapper.vm.$data.text).toBe('@alz');
      wrapper.unmount();
    });

    it('forgets suggestions when the conversation changes', async () => {
      vi.mocked(fetchMentionableUsers).mockResolvedValueOnce([user('alice')]);
      const wrapper = mountComposer();
      await type(wrapper, '@al');
      vi.runAllTimers();
      await flushPromises();

      await wrapper.setProps({ reference: { ...REFERENCE, referenceId: 'b' } });
      expect(wrapper.findAll('.commentComposer__suggestionName').length).toBe(0);

      // asked again for the other conversation (no cached answer)
      vi.mocked(fetchMentionableUsers).mockResolvedValueOnce([]);
      await type(wrapper, '@al ');
      await type(wrapper, '@al');
      vi.runAllTimers();
      await flushPromises();
      expect(fetchMentionableUsers).toHaveBeenLastCalledWith(
        expect.objectContaining({ referenceId: 'b' }),
        'al',
      );
      wrapper.unmount();
    });
  });

  describe('the mention cap', () => {
    it('stops suggesting people at 20 mentions and says why', async () => {
      const logins = Array.from({ length: 20 }, (v, i) => `member${i + 1}`);
      const wrapper = mountComposer({
        initialText: logins.map((login) => `@${login}`).join(' '),
        initialMentions: logins,
      });

      await type(wrapper, `${logins.map((login) => `@${login}`).join(' ')} @mem`);
      vi.runAllTimers();
      await flushPromises();

      expect(fetchMentionableUsers).not.toHaveBeenCalled();
      expect(wrapper.find('.commentComposer__mentionLimit').text()).toBe('Comments_MentionLimitHint|20');
      expect(wrapper.findAll('.commentComposer__suggestion').length).toBe(0);
      wrapper.unmount();
    });

    it('still suggests people below the cap', async () => {
      vi.mocked(fetchMentionableUsers).mockResolvedValueOnce([user('member20')]);
      const logins = Array.from({ length: 19 }, (v, i) => `member${i + 1}`);
      const wrapper = mountComposer({ initialMentions: logins });

      await type(wrapper, `${logins.map((login) => `@${login}`).join(' ')} @mem`);
      vi.runAllTimers();
      await flushPromises();

      expect(wrapper.find('.commentComposer__mentionLimit').exists()).toBe(false);
      expect(wrapper.findAll('.commentComposer__suggestionName').map((s) => s.text())).toEqual(['member20']);
      wrapper.unmount();
    });
  });

  describe('F-01: editing', () => {
    it('says that mentions added while editing do not notify, only in edit mode', () => {
      ['edit', 'reply', 'comment'].forEach((mode) => {
        const wrapper = mountComposer({ mode });
        const hint = wrapper.find('.commentComposer__editHint');
        expect(hint.exists()).toBe(mode === 'edit');
        if (mode === 'edit') {
          expect(hint.text()).toBe('Comments_EditMentionsHint');
        }
        wrapper.unmount();
      });
    });
  });

  describe('a failed post (e.g. the rate limit)', () => {
    it('shows the error inline and keeps the text, the attachments and the draft', async () => {
      const key = draftKey(REFERENCE, 'reply-7');
      clearDraft(key);
      const message = "You've posted a lot of comments in a short time.";
      const submit = vi.fn(() => Promise.reject(new Error(message)));
      const wrapper = mountComposer({ draftKey: key, submit });
      await type(wrapper, 'keep me');
      wrapper.vm.$data.embeds.push({
        report: 'VisitsSummary_get',
        metric: 'nb_visits',
        period: 'day',
        date: '2026-05-06',
        segment: '',
        type: 'kpi',
        label: 'Visits Summary: Visits',
      });
      await flushPromises();

      await wrapper.find('textarea').trigger('keydown', { key: 'Enter', ctrlKey: true });
      await flushPromises();

      expect(wrapper.find('.commentComposer__error').text()).toBe(message);
      expect((wrapper.find('textarea').element as HTMLTextAreaElement).value).toBe('keep me');
      expect(wrapper.findAll('.commentComposer__embed').length).toBe(1);
      expect(getDraft(key)?.text).toBe('keep me');
      expect(getDraft(key)?.embeds.length).toBe(1);

      // typing again hides the error; a successful post clears everything
      await type(wrapper, 'keep me!');
      expect(wrapper.find('.commentComposer__error').exists()).toBe(false);
      clearDraft(key);
      wrapper.unmount();
    });
  });

  describe('B7: drafts', () => {
    it('gives a re-created composer what was typed, until it is posted', async () => {
      const key = draftKey(REFERENCE, 'reply-5');
      clearDraft(key);
      const first = mountComposer({ draftKey: key });
      await type(first, 'half written');
      first.unmount();
      expect(getDraft(key)?.text).toBe('half written');

      const submit = vi.fn(() => Promise.resolve());
      const second = mountComposer({ draftKey: key, submit });
      expect((second.find('textarea').element as HTMLTextAreaElement).value).toBe('half written');

      await second.find('textarea').trigger('keydown', { key: 'Enter', ctrlKey: true });
      await flushPromises();
      expect(submit).toHaveBeenCalledWith('half written', []);
      expect(getDraft(key)).toBeUndefined();
      second.unmount();
    });

    it('keeps drafts per conversation and target', async () => {
      const keyA = draftKey(REFERENCE, 'new');
      const keyB = draftKey({ ...REFERENCE, referenceId: 'b' }, 'new');
      const a = mountComposer({ draftKey: keyA });
      await type(a, 'for a');
      a.unmount();

      const b = mountComposer({ draftKey: keyB, reference: { ...REFERENCE, referenceId: 'b' } });
      expect((b.find('textarea').element as HTMLTextAreaElement).value).toBe('');
      b.unmount();
      clearDraft(keyA);
    });
  });
});
