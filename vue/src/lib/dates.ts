/*!
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

const DAY = 86400000;

function parse(day: string): Date {
  return new Date(`${day}T00:00:00Z`);
}

function format(date: Date): string {
  return date.toISOString().substring(0, 10);
}

export function addDays(day: string, days: number): string {
  return format(new Date(parse(day).getTime() + days * DAY));
}

export function daysBetween(from: string, to: string): number {
  return Math.round((parse(to).getTime() - parse(from).getTime()) / DAY);
}

export interface Bar {
  /** first day of the week or month, not before the period */
  from: string;
  to: string;
  conversions: number;
}

const MAX_WEEKS = 27;

/** Too many weeks to take in at a glance: such a period is shown per month. */
export function isLong(from: string, to: string): boolean {
  return daysBetween(from, to) >= MAX_WEEKS * 7;
}

/** First day after the week (from Monday) or month the day is in. */
function nextStart(day: string, byMonth: boolean): string {
  const date = parse(day);
  if (byMonth) {
    return format(new Date(Date.UTC(date.getUTCFullYear(), date.getUTCMonth() + 1, 1)));
  }
  return addDays(day, 7 - ((date.getUTCDay() + 6) % 7));
}

/**
 * The conversions of a period per week, also weeks without any, or per
 * month for a long period.
 */
export function bars(
  days: { date: string; conversions: number }[],
  from: string,
  to: string,
): Bar[] {
  const byMonth = isLong(from, to);
  const result: Bar[] = [];
  for (let start = from; start <= to; start = nextStart(start, byMonth)) {
    const end = addDays(nextStart(start, byMonth), -1);
    result.push({ from: start, to: end < to ? end : to, conversions: 0 });
  }
  days.forEach((day) => {
    const bar = result.find((entry) => day.date >= entry.from && day.date <= entry.to);
    if (bar) {
      bar.conversions += day.conversions;
    }
  });
  return result;
}

/** Days in order, those that follow each other as one pair of first and last day. */
export function dayRanges(days: string[]): [string, string][] {
  const ranges: [string, string][] = [];
  days.forEach((day) => {
    const last = ranges[ranges.length - 1];
    if (last && addDays(last[1], 1) === day) {
      last[1] = day;
    } else {
      ranges.push([day, day]);
    }
  });
  return ranges;
}

/** The last days up to today, as far as they are available. */
export function lastDays(
  days: number,
  earliest: string,
  today: string,
): { start: string; end: string } {
  const start = addDays(today, 1 - days);
  return { start: start > earliest ? start : earliest, end: today };
}

const SPANS = [30, 90, 180, 365];

/** Usual numbers of days to go back, those that are less than everything there is. */
export function spansWithin(earliest: string, today: string): number[] {
  return SPANS.filter((days) => addDays(today, 1 - days) > earliest);
}
