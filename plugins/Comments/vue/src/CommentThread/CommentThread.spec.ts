/*!
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

import { flushPromises, mount } from '@vue/test-utils';

vi.mock('CoreHome', async () => {
  const { ref } = await vi.importActual<typeof import('vue')>('vue');
  return {
    ActivityIndicator: { template: '<span class="activity" />' },
    Alert: { template: '<div class="alert"><slot /></div>' },
    Matomo: { userLogin: 'alice' },
    MatomoUrl: { hashParsed: ref({}), parsed: ref({}) },
    NotificationsStore: { show: vi.fn() },
    translate: (key: string, ...args: unknown[]) => (args.length ? `${key}|${args.join(',')}` : key),
  };
});
vi.mock('CorePluginsAdmin', () => ({ Field: { template: '<span class="field" />' } }));
vi.mock('../CommentItem/CommentItem.vue', () => ({
  default: {
    props: ['comment'],
    template: '<div class="item" :id="\'comment-\' + comment.id">{{ comment.id }}<slot /></div>',
  },
}));
// the real composer is tested on its own; here only whether it stays mounted (and its draft key)
vi.mock('../CommentComposer/CommentComposer.vue', () => ({
  default: {
    props: ['draftKey', 'mode'],
    template: '<div class="composer" :data-draft-key="draftKey" :data-mode="mode" />',
  },
}));
vi.mock('../api', () => ({
  addComment: vi.fn(),
  errorMessage: (error: Error) => error.message,
  errorText: (error: Error) => error.message,
  fetchCommentLocation: vi.fn(),
  fetchThread: vi.fn(),
  setWatching: vi.fn(),
}));

import { MatomoUrl } from 'CoreHome';
import CommentThread, { mergeComments } from './CommentThread.vue';
import {
  addComment,
  fetchCommentLocation,
  fetchThread,
} from '../api';
import { Comment, Thread } from '../types';

function comment(id: number): Comment {
  return {
    id,
    parentId: null,
    author: {
      login: 'bob', name: 'bob', initials: 'B', isDeleted: false,
    },
    isOwn: false,
    isDeleted: false,
    canEdit: false,
    canDelete: false,
    canReact: true,
    canReply: true,
    createdAt: '2026-12-01 10:00:00',
    createdAtLabel: '',
    updatedAt: null,
    updatedAtLabel: null,
    contentParts: [],
    text: `comment ${id}`,
    embeds: [],
    reactions: [],
    replies: [],
  } as unknown as Comment;
}

function thread(commentIds: number[], hasMore = false, nextCursor: number|null = null): Thread {
  return {
    total: 100,
    watching: false,
    sort: 'oldest',
    comments: commentIds.map(comment),
    hasMore,
    nextCursor,
  };
}

function deferred<T>() {
  let resolve!: (value: T) => void;
  let reject!: (error: unknown) => void;
  const promise = new Promise<T>((res, rej) => { resolve = res; reject = rej; });
  return { promise, resolve, reject };
}

function mountThread() {
  return mount(CommentThread, {
    props: { siteId: 1, referenceType: 'testobject', referenceId: 'a' },
    attachTo: document.body,
  });
}

function ids(wrapper: ReturnType<typeof mountThread>): number[] {
  return wrapper.findAll('.commentThread__item > .item')
    .map((item) => parseInt(`${item.attributes('id')}`.substring(8), 10));
}

describe('Comments/CommentThread', () => {
  beforeEach(() => {
    vi.mocked(fetchThread).mockReset();
    vi.mocked(fetchCommentLocation).mockReset();
    vi.mocked(addComment).mockReset();
    MatomoUrl.hashParsed.value = {};
    window.location.hash = '';
    Element.prototype.scrollIntoView = vi.fn();
  });

  describe('B8: merging pages and posted comments', () => {
    it('merges by id in the selected order without duplicates', () => {
      const loaded = [comment(1), comment(2), comment(9)];
      expect(mergeComments(loaded, [comment(3), comment(9), comment(4)], 'oldest')
        .map((c) => c.id)).toEqual([1, 2, 3, 4, 9]);
      expect(mergeComments([comment(9), comment(5)], [comment(9), comment(4), comment(3)], 'newest')
        .map((c) => c.id)).toEqual([9, 5, 4, 3]);
    });

    it('keeps a comment posted before "load more" once, in order, with the server cursor', async () => {
      vi.mocked(fetchThread).mockResolvedValueOnce(thread([1, 2], true, 2));
      const wrapper = mountThread();
      await flushPromises();

      vi.mocked(addComment).mockResolvedValueOnce({ success: true, comment: comment(10) });
      // the watch state refresh
      vi.mocked(fetchThread).mockResolvedValueOnce(thread([1, 2], true, 2));
      await (wrapper.vm as unknown as { postComment: (t: string, e: []) => Promise<void> }).postComment('new', []);
      await flushPromises();
      expect(ids(wrapper)).toEqual([1, 2, 10]);

      // the next server page also lists the posted comment
      vi.mocked(fetchThread).mockResolvedValueOnce(thread([3, 4, 10], false, null));
      await wrapper.find('.commentThread__loadMore').trigger('click');
      await flushPromises();

      expect(vi.mocked(fetchThread).mock.calls[2][2]).toBe(2);
      expect(ids(wrapper)).toEqual([1, 2, 3, 4, 10]);
      expect(wrapper.find('.commentThread__loadMore').exists()).toBe(false);
      wrapper.unmount();
    });
  });

  describe('B7: a failed refresh', () => {
    it('keeps the comments and the composers mounted and shows the error inline', async () => {
      vi.mocked(fetchThread).mockResolvedValueOnce(thread([1, 2]));
      const wrapper = mountThread();
      await flushPromises();
      (wrapper.vm as unknown as { startReply: (c: Comment) => void }).startReply(comment(1));
      await flushPromises();
      expect(wrapper.findAll('.composer').length).toBe(2);

      vi.mocked(fetchThread).mockRejectedValueOnce(new Error('Server down'));
      (wrapper.vm as unknown as { changeSort: (s: string) => void }).changeSort('newest');
      await flushPromises();

      expect(wrapper.find('.commentThread__error').text()).toContain('Comments_RefreshFailed|Server down');
      expect(ids(wrapper)).toEqual([1, 2]);
      const composers = wrapper.findAll('.composer');
      expect(composers.map((c) => c.attributes('data-draft-key'))).toEqual([
        '1|testobject|a|reply-1',
        '1|testobject|a|new',
      ]);
      wrapper.unmount();
    });

    it('ignores the answer for a reference that is no longer shown', async () => {
      const first = deferred<Thread>();
      vi.mocked(fetchThread).mockReturnValueOnce(first.promise);
      const wrapper = mountThread();
      vi.mocked(fetchThread).mockResolvedValueOnce(thread([7]));
      await wrapper.setProps({ referenceId: 'b' });
      await flushPromises();

      first.resolve(thread([1, 2]));
      await flushPromises();

      expect(ids(wrapper)).toEqual([7]);
      expect(wrapper.find('.composer').attributes('data-draft-key')).toBe('1|testobject|b|new');
      wrapper.unmount();
    });
  });

  describe('B9: deep links', () => {
    it('loads the page that lists a linked comment beyond the first pages', async () => {
      MatomoUrl.hashParsed.value = { comment: '9001' };
      vi.mocked(fetchThread).mockResolvedValueOnce(thread([1, 2], true, 2));
      vi.mocked(fetchCommentLocation).mockResolvedValueOnce({
        found: true, idComment: 9001, topLevelId: 9000, after: 8999,
      });
      const page = thread([9000, 9002], true, 9002);
      page.comments[0].replies = [{ ...comment(9001), parentId: 9000 }];
      vi.mocked(fetchThread).mockResolvedValueOnce(page);

      const wrapper = mountThread();
      await flushPromises();

      expect(fetchCommentLocation).toHaveBeenCalledWith(
        expect.objectContaining({ referenceId: 'a' }),
        9001,
        'oldest',
      );
      expect(vi.mocked(fetchThread).mock.calls[1][2]).toBe(8999);
      expect(ids(wrapper)).toEqual([9000, 9002]);
      expect(wrapper.find('.commentThread__showEarlier').exists()).toBe(true);
      wrapper.unmount();
    });

    it('looks the comment up again after a failed first load is retried', async () => {
      MatomoUrl.hashParsed.value = { comment: '5' };
      vi.mocked(fetchThread).mockRejectedValueOnce(new Error('Server down'));
      const wrapper = mountThread();
      await flushPromises();
      expect(wrapper.find('.commentThread__error').text()).toContain('Server down');
      expect(fetchCommentLocation).not.toHaveBeenCalled();

      vi.mocked(fetchThread).mockResolvedValueOnce(thread([1, 2], true, 2));
      vi.mocked(fetchCommentLocation).mockResolvedValueOnce({
        found: true, idComment: 5, topLevelId: 5, after: 2,
      });
      vi.mocked(fetchThread).mockResolvedValueOnce(thread([5, 6], false, null));
      await wrapper.find('.commentThread__retry').trigger('click');
      await flushPromises();

      expect(fetchCommentLocation).toHaveBeenCalledTimes(1);
      expect(ids(wrapper)).toEqual([5, 6]);
      expect(wrapper.find('.commentThread__error').exists()).toBe(false);
      wrapper.unmount();
    });

    it('stays on the first page when the comment is not found', async () => {
      MatomoUrl.hashParsed.value = { comment: '77' };
      vi.mocked(fetchThread).mockResolvedValueOnce(thread([1, 2], true, 2));
      vi.mocked(fetchCommentLocation).mockResolvedValueOnce({ found: false });
      const wrapper = mountThread();
      await flushPromises();

      expect(fetchThread).toHaveBeenCalledTimes(1);
      expect(ids(wrapper)).toEqual([1, 2]);
      wrapper.unmount();
    });
  });
});
