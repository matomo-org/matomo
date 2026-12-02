<!--
  Matomo - free/libre analytics platform

  @link    https://matomo.org
  @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
-->

<template>
  <!-- comments are never shown to the anonymous user (the API refuses them too) -->
  <section
    v-if="isLoggedIn"
    class="commentThread card"
    :aria-labelledby="headingId"
  >
    <div class="card-content">
      <header class="commentThread__header">
        <h3
          :id="headingId"
          class="commentThread__title"
        >
          <span
            class="icon-annotation commentThread__titleIcon"
            aria-hidden="true"
          />
          {{ translate('Comments_CommentsAndDiscussion') }}
          <span
            v-if="thread"
            class="commentThread__count"
            :title="translate('Comments_NumberOfComments', `${thread.total}`)"
            :aria-label="translate('Comments_NumberOfComments', `${thread.total}`)"
          >{{ thread.total }}</span>
        </h3>
        <div
          v-if="thread"
          class="commentThread__controls"
        >
          <div class="commentThread__sort">
            <Field
              uicontrol="select"
              :name="`${headingId}-sort`"
              :ui-control-attributes="{ 'aria-label': translate('Comments_Sort') }"
              :model-value="sort"
              :options="sortOptions"
              :full-width="true"
              @update:model-value="changeSort($event)"
            />
          </div>
          <button
            type="button"
            class="commentThread__watch"
            :class="{ 'commentThread__watch--on': thread.watching }"
            :aria-pressed="thread.watching ? 'true' : 'false'"
            :aria-label="watchLabel"
            :title="watchLabel"
            :disabled="isChangingWatch"
            @click="toggleWatching"
          ><span
            class="icon-notifications_on"
            aria-hidden="true"
          /></button>
        </div>
      </header>

      <div
        v-if="isLoading && !thread"
        class="commentThread__loading"
      >
        <ActivityIndicator :loading="true" />
      </div>

      <!-- a failed (re)load is shown here; what is loaded and what is being typed stay -->
      <div
        v-if="loadError"
        class="commentThread__error"
        role="alert"
      >
        <Alert severity="danger">
          {{ thread ? translate('Comments_RefreshFailed', loadError) : loadError }}
          <button
            type="button"
            class="btn-flat commentThread__retry"
            @click="load()"
          >{{ translate('Comments_TryAgain') }}</button>
        </Alert>
      </div>

      <template v-if="thread">
        <div
          v-if="startsLater"
          class="commentThread__earlier"
        >
          <button
            type="button"
            class="btn-flat commentThread__showEarlier"
            @click="load()"
          >{{ translate('Comments_ShowEarlierComments') }}</button>
        </div>

        <p
          v-if="!thread.comments.length"
          class="commentThread__empty"
        >{{ translate('Comments_EmptyState') }}</p>

        <ol
          v-else
          class="commentThread__list"
        >
          <li
            v-for="comment in thread.comments"
            :key="comment.id"
            class="commentThread__item"
          >
            <CommentItem
              :ref="(el) => registerItem(comment.id, el)"
              :comment="comment"
              :reference="reference"
              :is-highlighted="highlightedId === comment.id"
              @reply="startReply"
              @updated="replaceComment"
              @deleted="removeComment"
              @reactions="setReactions"
            >
              <ol
                v-if="comment.replies.length"
                class="commentThread__replies"
              >
                <li
                  v-for="reply in comment.replies"
                  :key="reply.id"
                  class="commentThread__reply"
                >
                  <CommentItem
                    :ref="(el) => registerItem(reply.id, el)"
                    :comment="reply"
                    :reference="reference"
                    :is-reply="true"
                    :is-highlighted="highlightedId === reply.id"
                    @reply="startReply"
                    @updated="replaceComment"
                    @deleted="removeComment"
                    @reactions="setReactions"
                  />
                </li>
              </ol>
              <div
                v-if="replyTo && replyTo.threadId === comment.id"
                class="commentThread__replyComposer"
              >
                <CommentComposer
                  :key="replyTo.key"
                  mode="reply"
                  :draft-key="replyDraftKey"
                  :reference="reference"
                  :initial-text="replyTo.prefill"
                  :initial-mentions="replyTo.mentions"
                  :embed-defaults="embedDefaults"
                  :aria-label="translate('Comments_ReplyTo', replyTo.authorName)"
                  :submit-label="translate('Comments_Reply')"
                  :autofocus="true"
                  :submit="postReply"
                  @cancel="cancelReply"
                />
              </div>
            </CommentItem>
          </li>
        </ol>

        <div
          v-if="thread.hasMore"
          class="commentThread__more"
        >
          <button
            type="button"
            class="btn btn-outline commentThread__loadMore"
            :disabled="isLoadingMore"
            @click="loadMore()"
          >{{ translate('Comments_LoadMore') }}</button>
          <ActivityIndicator
            v-if="isLoadingMore"
            :loading="true"
          />
        </div>

        <div class="commentThread__composer">
          <span
            v-if="currentInitials"
            class="commentThread__avatar"
            aria-hidden="true"
          >{{ currentInitials }}</span>
          <CommentComposer
            ref="composer"
            mode="comment"
            :draft-key="newDraftKey"
            :reference="reference"
            :embed-defaults="embedDefaults"
            :submit="postComment"
          />
        </div>
      </template>
    </div>
  </section>
</template>

<script lang="ts">
import { defineComponent, PropType } from 'vue';
import {
  ActivityIndicator,
  Alert,
  Matomo,
  MatomoUrl,
  NotificationsStore,
  translate,
} from 'CoreHome';
import { Field } from 'CorePluginsAdmin';
import CommentItem from '../CommentItem/CommentItem.vue';
import CommentComposer from '../CommentComposer/CommentComposer.vue';
import {
  addComment,
  errorMessage,
  fetchCommentLocation,
  fetchThread,
  setWatching,
} from '../api';
import { draftKey } from '../drafts';
import {
  Comment,
  EmbedDefaults,
  EmbedInput,
  Reaction,
  Thread,
  ThreadReference,
} from '../types';

// how many further pages are read to reach a comment a link points to
const HIGHLIGHT_MS = 3000;

/**
 * Comments of loaded pages and comments posted meanwhile, each once, in the order of the sort
 * (comment ids grow with time). A posted comment may belong to a page not loaded yet: it is shown
 * where it belongs, and the page doesn't repeat it when it comes.
 */
export function mergeComments(current: Comment[], incoming: Comment[], sort: string): Comment[] {
  const byId = new Map<number, Comment>();
  current.forEach((comment) => byId.set(comment.id, comment));
  incoming.forEach((comment) => {
    if (!byId.has(comment.id)) {
      byId.set(comment.id, comment);
    }
  });

  return Array.from(byId.values()).sort((a, b) => (sort === 'newest' ? b.id - a.id : a.id - b.id));
}

export interface ReplyTarget {
  threadId: number;
  idParent: number;
  prefill: string;
  mentions: string[];
  authorName: string;
  key: number;
}

export interface ThreadState {
  thread: Thread|null;
  sort: 'oldest'|'newest';
  isLoading: boolean;
  isLoadingMore: boolean;
  loadError: string;
  isChangingWatch: boolean;
  replyTo: ReplyTarget|null;
  highlightedId: number|null;
  items: Record<number, { focus: () => void }>;
  replyCounter: number;
  // increases with each (re)load: responses of an older load are ignored
  loadGeneration: number;
  // the list starts after the first page (a link opened a comment further down)
  startsLater: boolean;
  // the linked comment was shown (a link is followed once)
  linkHandled: boolean;
}

let threadCounter = 0;

/**
 * The conversation about one object: comments with their replies, reactions and attached reports,
 * the composer, and the bell to watch it.
 *
 * Other plugins show it with `<CommentThread :site-id :reference-type :reference-id />`, imported
 * from the Comments plugin. A link to `#comment-<id>` (or `comment=<id>` in the hash parameters)
 * scrolls to that comment and highlights it.
 */
export default defineComponent({
  props: {
    siteId: {
      type: [Number, String],
      required: true,
    },
    referenceType: {
      type: String,
      required: true,
    },
    referenceId: {
      type: [String, Number],
      required: true,
    },
    // the period, date and segment the report picker starts with (for an insight: its data range)
    embedDefaults: {
      type: Object as PropType<EmbedDefaults>,
      default: () => ({}),
    },
  },
  components: {
    ActivityIndicator,
    Alert,
    CommentComposer,
    CommentItem,
    Field,
  },
  data(): ThreadState {
    threadCounter += 1;

    return {
      thread: null,
      sort: 'oldest',
      isLoading: true,
      isLoadingMore: false,
      loadError: '',
      isChangingWatch: false,
      replyTo: null,
      highlightedId: null,
      items: {},
      replyCounter: threadCounter * 1000,
      loadGeneration: 0,
      startsLater: false,
      linkHandled: false,
    };
  },
  created() {
    if (this.isLoggedIn) {
      this.load();
    }
  },
  watch: {
    reference(newValue: ThreadReference, oldValue: ThreadReference) {
      if (JSON.stringify(newValue) !== JSON.stringify(oldValue)) {
        // another object: its own list (what was typed for this one stays in drafts.ts)
        this.thread = null;
        this.replyTo = null;
        this.linkHandled = false;
        this.load();
      }
    },
  },
  computed: {
    reference(): ThreadReference {
      return {
        siteId: parseInt(`${this.siteId}`, 10),
        referenceType: this.referenceType,
        referenceId: `${this.referenceId}`,
      };
    },
    referenceKey(): string {
      return JSON.stringify(this.reference);
    },
    newDraftKey(): string {
      return draftKey(this.reference, 'new');
    },
    replyDraftKey(): string {
      return this.replyTo ? draftKey(this.reference, `reply-${this.replyTo.idParent}`) : '';
    },
    isLoggedIn(): boolean {
      const login = `${Matomo.userLogin || ''}`;
      return login !== '' && login !== 'anonymous';
    },
    headingId(): string {
      return `commentThread${this.reference.referenceType}${this.reference.referenceId}`.replace(/[^A-Za-z0-9_-]/g, '_');
    },
    sortOptions(): { key: string, value: string }[] {
      return [
        { key: 'oldest', value: translate('Comments_OldestFirst') },
        { key: 'newest', value: translate('Comments_NewestFirst') },
      ];
    },
    watchLabel(): string {
      return this.thread && this.thread.watching
        ? translate('Comments_WatchingTooltip')
        : translate('Comments_NotWatchingTooltip');
    },
    currentInitials(): string {
      const login = `${Matomo.userLogin || ''}`;
      if (!login) {
        return '';
      }
      const local = login.split('@')[0] || login;
      const words = local.split(/[^\p{L}\p{N}]+/u).filter((word) => word !== '');
      return ((words[0] || local).charAt(0) + (words[1] ? words[1].charAt(0) : '')).toUpperCase();
    },
  },
  methods: {
    translate,
    registerItem(id: number, el: unknown) {
      if (el) {
        this.items[id] = el as { focus: () => void };
      } else {
        delete this.items[id];
      }
    },
    showError(error: unknown) {
      NotificationsStore.show({
        message: errorMessage(error),
        context: 'error',
        type: 'toast',
        id: 'commentsError',
      });
    },
    load(): Promise<void> {
      this.loadGeneration += 1;
      const generation = this.loadGeneration;
      const { referenceKey } = this;
      this.isLoading = true;
      this.loadError = '';
      return fetchThread(this.reference, this.sort).then((thread) => {
        if (generation !== this.loadGeneration || referenceKey !== this.referenceKey) {
          return;
        }
        this.thread = thread;
        this.startsLater = false;
        // also after a retry: the link is followed once the thread could be loaded
        this.showLinkedComment();
      }).catch((error) => {
        if (generation === this.loadGeneration) {
          // the loaded comments (if any) and the composers stay, with their drafts
          this.loadError = errorMessage(error);
        }
      }).finally(() => {
        if (generation === this.loadGeneration) {
          this.isLoading = false;
        }
      });
    },
    loadMore(): Promise<void> {
      const { thread } = this;
      if (!thread || !thread.hasMore || thread.nextCursor === null) {
        return Promise.resolve();
      }
      this.isLoadingMore = true;
      const generation = this.loadGeneration;
      const { referenceKey } = this;
      return fetchThread(this.reference, this.sort, thread.nextCursor).then((next) => {
        if (generation !== this.loadGeneration || referenceKey !== this.referenceKey
          || this.thread !== thread) {
          return;
        }
        // the cursor follows the server's pages; comments posted meanwhile keep their place
        thread.comments = mergeComments(thread.comments, next.comments, this.sort);
        thread.hasMore = next.hasMore;
        thread.nextCursor = next.nextCursor;
        thread.total = next.total;
      }).catch((error) => {
        this.showError(error);
      }).finally(() => {
        this.isLoadingMore = false;
      });
    },
    changeSort(sort: string) {
      this.sort = sort === 'newest' ? 'newest' : 'oldest';
      // the reply being written stays open (and its text in drafts.ts if its comment moves to
      // another page)
      this.load();
    },
    linkedCommentId(): number|null {
      const hashParam = parseInt(`${MatomoUrl.hashParsed.value.comment || ''}`, 10);
      if (!Number.isNaN(hashParam) && hashParam > 0) {
        return hashParam;
      }
      const match = /(?:^#|[#&])comment-(\d+)/.exec(window.location.hash);
      return match ? parseInt(match[1], 10) : null;
    },
    contains(id: number): boolean {
      return !!this.thread && this.thread.comments.some(
        (comment) => comment.id === id || comment.replies.some((reply) => reply.id === id),
      );
    },
    async showLinkedComment() {
      const id = this.linkedCommentId();
      if (!id || !this.thread || this.linkHandled) {
        return;
      }
      if (!this.contains(id)) {
        // further down: load the page that lists it directly, however far it is
        const generation = this.loadGeneration;
        const { referenceKey } = this;
        try {
          const location = await fetchCommentLocation(this.reference, id, this.sort);
          if (!location.found || generation !== this.loadGeneration
            || referenceKey !== this.referenceKey) {
            return;
          }
          const page = await fetchThread(this.reference, this.sort, location.after || 0);
          if (generation !== this.loadGeneration || referenceKey !== this.referenceKey) {
            return;
          }
          this.thread = page;
          this.startsLater = (location.after || 0) > 0;
        } catch (e) {
          return;
        }
        if (!this.contains(id)) {
          return;
        }
      }
      this.linkHandled = true;
      this.$nextTick(() => {
        const element = document.getElementById(`comment-${id}`);
        if (element) {
          element.scrollIntoView({ block: 'center' });
          element.focus({ preventScroll: true });
        }
        this.highlight(id);
      });
    },
    highlight(id: number) {
      this.highlightedId = id;
      setTimeout(() => {
        if (this.highlightedId === id) {
          this.highlightedId = null;
        }
      }, HIGHLIGHT_MS);
    },
    toggleWatching() {
      if (!this.thread) {
        return;
      }
      const watching = !this.thread.watching;
      const { referenceKey } = this;
      this.isChangingWatch = true;
      setWatching(this.reference, watching).then(() => {
        if (this.thread && referenceKey === this.referenceKey) {
          this.thread.watching = watching;
        }
        NotificationsStore.show({
          message: watching
            ? translate('Comments_StartedWatching')
            : translate('Comments_StoppedWatchingNotification'),
          context: 'success',
          type: 'toast',
          id: 'commentsWatching',
        });
      }).catch((error) => {
        this.showError(error);
      }).finally(() => {
        this.isChangingWatch = false;
      });
    },
    postComment(text: string, embeds: EmbedInput[]): Promise<void> {
      const { referenceKey } = this;
      return addComment(this.reference, text, 0, embeds).then((result) => {
        const { thread } = this;
        if (!thread || referenceKey !== this.referenceKey) {
          return;
        }
        thread.total += 1;
        // shown where it belongs in the order; a page loaded later doesn't repeat it
        thread.comments = mergeComments(thread.comments, [result.comment], this.sort);
        this.reloadWatchState();
        this.highlight(result.comment.id);
      }).catch((error) => {
        this.showError(error);
        throw error;
      });
    },
    startReply(target: Comment) {
      const threadId = target.parentId || target.id;
      const isOwnComment = target.isOwn;
      const prefill = target.parentId && !isOwnComment && !target.author.isDeleted
        ? `@${target.author.login} `
        : '';
      this.replyCounter += 1;
      this.replyTo = {
        threadId,
        idParent: target.id,
        prefill,
        mentions: prefill ? [target.author.login] : [],
        authorName: target.author.name,
        key: this.replyCounter,
      };
    },
    cancelReply() {
      const threadId = this.replyTo ? this.replyTo.threadId : null;
      this.replyTo = null;
      if (threadId) {
        this.$nextTick(() => this.items[threadId]?.focus());
      }
    },
    postReply(text: string, embeds: EmbedInput[]): Promise<void> {
      const target = this.replyTo;
      if (!target) {
        return Promise.resolve();
      }
      const { referenceKey } = this;
      return addComment(this.reference, text, target.idParent, embeds).then((result) => {
        if (referenceKey !== this.referenceKey) {
          return;
        }
        const parent = this.thread?.comments.find((comment) => comment.id === target.threadId);
        if (parent && this.thread) {
          parent.replies.push(result.comment);
          this.thread.total += 1;
        }
        this.replyTo = null;
        this.reloadWatchState();
        this.highlight(result.comment.id);
        this.$nextTick(() => this.items[result.comment.id]?.focus());
      }).catch((error) => {
        this.showError(error);
        throw error;
      });
    },
    reloadWatchState() {
      const { referenceKey } = this;
      fetchThread(this.reference, this.sort).then((fresh) => {
        if (this.thread && referenceKey === this.referenceKey) {
          this.thread.watching = fresh.watching;
          this.thread.total = fresh.total;
        }
      }).catch(() => {
        // the thread itself is up to date
      });
    },
    findComment(id: number): { comment: Comment, list: Comment[], parent: Comment|null }|null {
      if (!this.thread) {
        return null;
      }
      for (let i = 0; i < this.thread.comments.length; i += 1) {
        const comment = this.thread.comments[i];
        if (comment.id === id) {
          return { comment, list: this.thread.comments, parent: null };
        }
        const reply = comment.replies.find((candidate) => candidate.id === id);
        if (reply) {
          return { comment: reply, list: comment.replies, parent: comment };
        }
      }
      return null;
    },
    replaceComment(updated: Comment) {
      const found = this.findComment(updated.id);
      if (found) {
        Object.assign(found.comment, { ...updated, replies: found.comment.replies });
      }
    },
    setReactions(id: number, reactions: Reaction[]) {
      const found = this.findComment(id);
      if (found) {
        found.comment.reactions = reactions;
      }
    },
    removeComment(id: number) {
      const found = this.findComment(id);
      if (!found || !this.thread) {
        return;
      }
      this.thread.total = Math.max(0, this.thread.total - 1);
      const { comment, list, parent } = found;
      if (!parent && comment.replies.length) {
        // the replies keep their context: "This comment was deleted"
        Object.assign(comment, {
          isDeleted: true,
          canEdit: false,
          canDelete: false,
          canReact: false,
          canReply: false,
          contentParts: [],
          embeds: [],
          reactions: [],
        });
      } else {
        list.splice(list.indexOf(comment), 1);
        // a deleted top-level comment whose last reply goes is not shown either
        if (parent && parent.isDeleted && !parent.replies.length) {
          this.thread.comments.splice(this.thread.comments.indexOf(parent), 1);
        }
      }
      if (this.replyTo && this.replyTo.idParent === id) {
        this.replyTo = null;
      }
      this.$nextTick(() => (this.$refs.composer as { focus?: () => void }|undefined)?.focus?.());
    },
  },
});
</script>
