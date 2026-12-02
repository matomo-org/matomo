/*!
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

import { PendingEmbed, ThreadReference } from './types';

export interface Draft {
  text: string;
  embeds: PendingEmbed[];
  mentions: string[];
}

// What was typed but not posted, per conversation and composer, for the lifetime of the page: a
// composer that is re-created (the list was sorted again, a refresh failed, the reply's comment
// moved to another page) gets it back.
const drafts = new Map<string, Draft>();

export function draftKey(reference: ThreadReference, target: string): string {
  return `${reference.siteId}|${reference.referenceType}|${reference.referenceId}|${target}`;
}

export function getDraft(key: string): Draft|undefined {
  return drafts.get(key);
}

export function saveDraft(key: string, draft: Draft): void {
  if (draft.text.trim() === '' && !draft.embeds.length) {
    drafts.delete(key);
    return;
  }
  drafts.set(key, { text: draft.text, embeds: [...draft.embeds], mentions: [...draft.mentions] });
}

export function clearDraft(key: string): void {
  drafts.delete(key);
}
