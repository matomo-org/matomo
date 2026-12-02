/*!
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

import { AjaxHelper } from 'CoreHome';
import {
  Comment,
  EmbedData,
  CommentLocation,
  EmbeddableReports,
  EmbedInput,
  MentionableUser,
  Reaction,
  Thread,
  ThreadReference,
} from './types';

// errors are shown by the component that made the request (without losing what was typed)
const OPTIONS = { createErrorNotification: false };

function reference(ref: ThreadReference): QueryParameters {
  return {
    idSite: ref.siteId,
    referenceType: ref.referenceType,
    referenceId: ref.referenceId,
  };
}

export function fetchThread(ref: ThreadReference, sort: string, after = 0): Promise<Thread> {
  return AjaxHelper.fetch<Thread>({
    method: 'Comments.getComments',
    ...reference(ref),
    sort,
    after,
  }, OPTIONS);
}

/**
 * Where a comment is listed in the given order: its top-level comment and the cursor of the page
 * that lists it.
 */
export function fetchCommentLocation(
  ref: ThreadReference,
  idComment: number,
  sort: string,
): Promise<CommentLocation> {
  return AjaxHelper.fetch<CommentLocation>({
    method: 'Comments.getCommentLocation',
    ...reference(ref),
    idComment,
    sort,
  }, OPTIONS);
}

export function addComment(
  ref: ThreadReference,
  content: string,
  idParent: number,
  embeds: EmbedInput[],
): Promise<{ success: boolean, comment: Comment }> {
  return AjaxHelper.post({ method: 'Comments.addComment' }, {
    ...reference(ref),
    content,
    idParent,
    embeds: embeds.length ? JSON.stringify(embeds) : '',
  }, OPTIONS);
}

export function updateComment(
  siteId: number,
  idComment: number,
  content: string,
): Promise<{ success: boolean, comment: Comment }> {
  return AjaxHelper.post({ method: 'Comments.updateComment' }, {
    idSite: siteId,
    idComment,
    content,
  }, OPTIONS);
}

export function deleteComment(siteId: number, idComment: number): Promise<{ success: boolean }> {
  return AjaxHelper.post({ method: 'Comments.deleteComment' }, { idSite: siteId, idComment }, OPTIONS);
}

export function toggleReaction(
  siteId: number,
  idComment: number,
  emoji: string,
): Promise<{ success: boolean, reactions: Reaction[] }> {
  return AjaxHelper.post({ method: 'Comments.toggleReaction' }, {
    idSite: siteId,
    idComment,
    emoji,
  }, OPTIONS);
}

export function setWatching(
  ref: ThreadReference,
  watching: boolean,
): Promise<{ success: boolean }> {
  return AjaxHelper.post({ method: 'Comments.setWatching' }, {
    ...reference(ref),
    watching: watching ? 1 : 0,
  }, OPTIONS);
}

export function fetchMentionableUsers(
  ref: ThreadReference,
  query: string,
): Promise<MentionableUser[]> {
  return AjaxHelper.fetch<MentionableUser[]>({
    method: 'Comments.getMentionableUsers',
    ...reference(ref),
    query,
  }, OPTIONS);
}

export function fetchEmbeddableReports(
  siteId: number,
  period: string,
  date: string,
): Promise<EmbeddableReports> {
  return AjaxHelper.fetch<EmbeddableReports>({
    method: 'Comments.getEmbeddableReports',
    idSite: siteId,
    period,
    date,
    filter_limit: -1,
  }, OPTIONS);
}

export function fetchEmbed(siteId: number, idComment: number, index: number): Promise<EmbedData> {
  return AjaxHelper.fetch<EmbedData>({
    method: 'Comments.getEmbed',
    idSite: siteId,
    idComment,
    index,
    // an embed has its own segment: never the one of the page it is shown on
    segment: '',
  }, OPTIONS);
}

/**
 * The live data a report would show once attached (nothing is stored).
 */
export function fetchEmbedPreview(siteId: number, embed: EmbedInput): Promise<EmbedData> {
  return AjaxHelper.post<EmbedData>({ method: 'Comments.previewEmbed', segment: '' }, {
    idSite: siteId,
    embed: JSON.stringify(embed),
  }, OPTIONS);
}

/**
 * The message of a failed request, for a notification.
 */
export function errorMessage(error: unknown): string {
  if (error && typeof error === 'object' && 'message' in error) {
    return `${(error as { message: string }).message}`;
  }
  return `${error}`;
}

/**
 * The message of a failed request as plain text, for showing it inline (as text, never as
 * HTML): Matomo escapes API error messages for HTML and, in development mode, appends a
 * backtrace ("#0 /core/…"). Notifications render HTML, so they keep using errorMessage().
 */
export function errorText(error: unknown): string {
  const withoutTrace = errorMessage(error).split(/\s#0\s/)[0];
  // decoded by a detached textarea, which never runs or loads anything
  const decoder = document.createElement('textarea');
  decoder.innerHTML = withoutTrace;
  return decoder.value.trim();
}
