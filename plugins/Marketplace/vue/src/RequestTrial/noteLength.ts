/*!
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

/** API::MAX_NOTE_LENGTH, which the server enforces */
export const MAX_NOTE_LENGTH = 1000;

// what PHP's trim() strips; String.prototype.trim() also strips Unicode spaces such as NBSP
const PHP_TRIM = /^[ \t\n\r\0\x0B]+|[ \t\n\r\0\x0B]+$/g;

/**
 * Counts a note as the server does: trimmed, in characters (mb_strlen) rather than the UTF-16 units of .length,
 * so an emoji counts once
 */
export function noteLength(note: string): number {
  return [...note.replace(PHP_TRIM, '')].length;
}
