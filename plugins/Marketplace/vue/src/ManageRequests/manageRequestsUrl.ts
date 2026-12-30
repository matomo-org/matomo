/*!
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

import { MatomoUrl } from 'CoreHome';

/** Without the Marketplace's own parameters, which would only clutter that page's URL. */
export function marketplacePageUrl(action: string): string {
  const { idSite, period, date } = MatomoUrl.urlParsed.value;

  return `?${MatomoUrl.stringify({
    module: 'Marketplace',
    action,
    idSite: idSite || MatomoUrl.parsed.value.idSite,
    period,
    date,
  })}`;
}

export default function manageRequestsUrl(): string {
  return marketplacePageUrl('manageRequests');
}
