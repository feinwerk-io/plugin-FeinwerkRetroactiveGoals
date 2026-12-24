/*!
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

import { translate } from 'CoreHome';
import { dayRanges } from './dates';

/** Numbers and dates in the user's language, amounts in the website's currency. */
export default class Format {
  private language: string;

  private currency: string;

  constructor(language: string, currency: string) {
    this.language = language;
    this.currency = currency;
  }

  number(value: number): string {
    return new Intl.NumberFormat(this.language).format(value);
  }

  percent(value: number): string {
    return new Intl.NumberFormat(this.language, { style: 'percent', maximumFractionDigits: 1 })
      .format(value);
  }

  money(value: number): string {
    try {
      return new Intl.NumberFormat(this.language, { style: 'currency', currency: this.currency })
        .format(value);
    } catch (e) { // no currency, or one of the instance's own that browsers do not know
      return `${this.number(value)} ${this.currency}`.trim();
    }
  }

  day(day: string): string {
    return new Intl.DateTimeFormat(this.language, { dateStyle: 'medium', timeZone: 'UTC' })
      .format(new Date(`${day}T00:00:00Z`));
  }

  shortDay(day: string): string {
    return this.part(day, { day: 'numeric', month: 'short' });
  }

  month(day: string): string {
    return this.part(day, { month: 'short', year: 'numeric' });
  }

  private part(day: string, parts: Intl.DateTimeFormatOptions): string {
    return new Intl.DateTimeFormat(this.language, { ...parts, timeZone: 'UTC' })
      .format(new Date(`${day}T00:00:00Z`));
  }

  range(from: string, to: string): string {
    return from === to ? this.day(from)
      : translate('FeinwerkRetroactiveGoals_Range', this.day(from), this.day(to));
  }

  /** A list of days, those that follow each other as one period. */
  days(days: { date: string }[]): string {
    return dayRanges(days.map((entry) => entry.date))
      .map(([from, to]) => this.range(from, to))
      .join(/^(ja|zh)/.test(this.language) ? '、' : ', ');
  }

  /** @param time in the website's time zone, YYYY-MM-DD HH:MM:SS */
  time(time: string): string {
    return new Intl.DateTimeFormat(this.language, {
      dateStyle: 'medium', timeStyle: 'short', timeZone: 'UTC',
    }).format(new Date(`${time.replace(' ', 'T')}Z`));
  }
}
