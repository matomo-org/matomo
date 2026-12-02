/*!
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

/**
 * The most characters a comment may have, as the server counts them (an emoji counts once).
 */
export const MAX_LENGTH = 5000;

/**
 * The most users one comment may mention, as the server checks it (CommentService::MAX_MENTIONS).
 */
export const MAX_MENTIONS = 20;

/**
 * The counter is shown from this many characters on.
 */
export const COUNTER_THRESHOLD = 4500;

/**
 * Characters as the server counts them: code points, not UTF-16 units.
 */
export function characterCount(text: string): number {
  return Array.from(text.trim()).length;
}

// the characters Matomo allows in a login
const LOGIN_CHARACTER = /[\p{L}\p{N}_.@+-]/u;

/**
 * The mention being typed at the caret: the text after an `@` that starts a word, or null.
 */
export function mentionQueryAt(text: string, caret: number): { start: number, query: string }|null {
  let i = caret - 1;
  while (i >= 0 && text[i] !== '@' && LOGIN_CHARACTER.test(text[i])) {
    i -= 1;
  }
  if (i < 0 || text[i] !== '@') {
    return null;
  }
  // `@` must start a word: not inside an email address
  if (i > 0 && LOGIN_CHARACTER.test(text[i - 1])) {
    return null;
  }

  return { start: i, query: text.substring(i + 1, caret) };
}

/**
 * Replaces the mention being typed with `@login ` and returns the new text and caret position.
 */
export function insertMention(
  text: string,
  start: number,
  caret: number,
  login: string,
): { text: string, caret: number } {
  const before = text.substring(0, start);
  const after = text.substring(caret).replace(/^[\p{L}\p{N}_.@+-]*/u, '');
  const inserted = `@${login} `;

  return {
    text: `${before}${inserted}${after.replace(/^ /, '')}`,
    caret: before.length + inserted.length,
  };
}

export interface TextSegment {
  text: string;
  isMention: boolean;
}

/**
 * Splits typed text into plain text and the mentions of known logins, to highlight them like chips
 * behind the text area.
 */
export function highlightMentions(text: string, logins: string[]): TextSegment[] {
  if (!logins.length) {
    return [{ text, isMention: false }];
  }

  const known = new Set(logins.map((login) => login.toLowerCase()));
  const segments: TextSegment[] = [];
  const pattern = /(^|[^\p{L}\p{N}_.@+-])@([\p{L}\p{N}_.@+-]+)/gu;
  let offset = 0;
  let match = pattern.exec(text);

  while (match) {
    const atPosition = match.index + match[1].length;
    let candidate = match[2];
    while (candidate && !known.has(candidate.toLowerCase()) && /[.@+-]$/.test(candidate)) {
      candidate = candidate.substring(0, candidate.length - 1);
    }
    if (candidate && known.has(candidate.toLowerCase())) {
      if (atPosition > offset) {
        segments.push({ text: text.substring(offset, atPosition), isMention: false });
      }
      segments.push({ text: `@${candidate}`, isMention: true });
      offset = atPosition + candidate.length + 1;
    }
    match = pattern.exec(text);
  }

  if (offset < text.length) {
    segments.push({ text: text.substring(offset), isMention: false });
  }

  return segments;
}

/**
 * How many distinct users the text mentions, of the given logins.
 */
export function countMentions(text: string, logins: string[]): number {
  const mentioned = new Set<string>();
  highlightMentions(text, logins).forEach((segment) => {
    if (segment.isMention) {
      mentioned.add(segment.text.substring(1).toLowerCase());
    }
  });
  return mentioned.size;
}
