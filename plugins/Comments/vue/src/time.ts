/*!
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

import { Matomo } from 'CoreHome';

function language(): string {
  const lang = (Matomo as unknown as { language?: string }).language
    || document.documentElement.lang
    || 'en';
  return lang.replace('_', '-');
}

const UNITS: [Intl.RelativeTimeFormatUnit, number][] = [
  ['year', 365 * 24 * 3600],
  ['month', 30 * 24 * 3600],
  ['week', 7 * 24 * 3600],
  ['day', 24 * 3600],
  ['hour', 3600],
  ['minute', 60],
];

/**
 * "2 hours ago", in the user's language.
 */
export function relativeTime(iso: string, now: Date = new Date()): string {
  const seconds = Math.round((new Date(iso).getTime() - now.getTime()) / 1000);
  const format = new Intl.RelativeTimeFormat(language(), { numeric: 'auto' });

  for (let i = 0; i < UNITS.length; i += 1) {
    const [unit, size] = UNITS[i];
    if (Math.abs(seconds) >= size) {
      return format.format(Math.round(seconds / size), unit);
    }
  }

  return format.format(0, 'second');
}

/**
 * What is shown next to the author: "40 minutes ago" for a day, then the date and time in the
 * website's timezone (formatted by the server).
 */
export function shownTime(iso: string, siteLabel: string, now: Date = new Date()): string {
  const age = now.getTime() - new Date(iso).getTime();
  return age < 24 * 3600 * 1000 || !siteLabel ? relativeTime(iso, now) : siteLabel;
}
