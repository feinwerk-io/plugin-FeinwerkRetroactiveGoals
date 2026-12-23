/*!
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

import { MatomoUrl } from 'CoreHome';
import { Example, Run } from '../types';
import { addDays } from './dates';

function reportingUrl(
  idSite: number,
  category: string,
  subcategory: string,
  period: string,
  date: string,
): string {
  const params = { idSite, period, date };
  return `?${MatomoUrl.stringify({ module: 'CoreHome', action: 'index', ...params })}`
    + `#?${MatomoUrl.stringify({ ...params, category, subcategory })}`;
}

/** Loading the page again or changing the website must not start the preview of a link again. */
export function forgetStart(): void {
  const url = new URL(window.location.href);
  url.searchParams.delete('startPreview');
  window.history.replaceState(window.history.state, '', url.href);
  MatomoUrl.url.value = url; // Matomo builds links to other pages from it
}

export function goalsUrl(): string {
  return `?${MatomoUrl.stringify({ ...MatomoUrl.urlParsed.value, module: 'Goals', action: 'manage' })}`;
}

/** The goal's report for the month that got the most conversions, the latest of these. */
export function reportUrl(run: Run): string {
  const skipped = run.skipped_days.map((day) => day.date);
  const months: Record<string, number> = {};
  let best = '';
  run.days.filter((day) => !skipped.includes(day.date)).forEach((day) => {
    const month = day.date.substring(0, 7);
    months[month] = (months[month] || 0) + day.conversions;
  });
  Object.keys(months).sort().forEach((month) => {
    if (!best || months[month] >= months[best]) {
      best = month;
    }
  });
  const date = best ? `${best}-01` : run.end_date;
  return reportingUrl(run.idsite, 'Goals_Goals', `${run.idgoal}`, 'month', date);
}

export function visitUrl(run: Run, example: Example): string {
  // Matomo lists a visit on the day it ended, which can be the next one
  const day = example.local_time.substring(0, 10);
  const url = reportingUrl(
    run.idsite,
    'General_Visitors',
    'Live_VisitorLog',
    'range',
    `${day},${addDays(day, 1)}`,
  );
  return `${url}&segment=${encodeURIComponent(encodeURIComponent(`visitId==${example.idvisit}`))}`;
}
