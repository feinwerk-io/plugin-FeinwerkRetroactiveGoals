<!--
  Matomo - free/libre analytics platform

  @link    https://matomo.org
  @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
-->
<template>
  <section class="fwrg-run">
    <h3 ref="heading" tabindex="-1">
      {{ run.goal_name }}, {{ format.range(run.start_date, run.end_date) }}
    </h3>

    <div v-if="run.error" class="alert alert-danger">
      {{ translate('FeinwerkRetroactiveGoals_Stopped', run.error) }}
    </div>
    <p v-if="run.is_working && !isFollowed" class="fwrg-hint">
      {{ translate('FeinwerkRetroactiveGoals_HourlyTasks') }}
    </p>
    <template v-else-if="run.is_working">
      <Progressbar v-if="isSearching" :progress="progress" :label="progressText" />
      <ActivityIndicator v-else :loading="true" :loading-message="statusText" />
      <p class="fwrg-hint">{{ translate('FeinwerkRetroactiveGoals_ContinuesAlone') }}</p>
    </template>

    <p v-if="run.is_working && ((canWork && !isFollowed) || run.status === 'preview')">
      <button
        v-if="canWork && !isFollowed"
        type="button"
        class="btn fwci-primary"
        :disabled="isBusy"
        @click="$emit('retry')"
      >
        {{ translate('FeinwerkRetroactiveGoals_TryAgain') }}
      </button>
      <button
        v-if="run.status === 'preview'"
        type="button"
        class="btn btn-outline"
        :disabled="isBusy"
        @click="$emit('discard')"
      >
        {{ translate('FeinwerkRetroactiveGoals_Discard') }}
      </button>
    </p>

    <div v-if="run.status === 'done'" class="alert alert-success">
      {{ translate('FeinwerkRetroactiveGoals_Added', format.number(run.conversions)) }}
      <a :href="reportUrl(run)">{{ translate('FeinwerkRetroactiveGoals_ShowReport') }}</a>
    </div>
    <div v-if="run.status === 'undone'" class="alert alert-success">
      {{ translate('FeinwerkRetroactiveGoals_Undone', format.number(removed)) }}
    </div>
    <div v-if="run.status === 'undone' && run.kept_days.length" class="alert alert-info">
      {{ translate('FeinwerkRetroactiveGoals_KeptDays', format.days(run.kept_days)) }}
    </div>

    <p v-if="isEmpty && !run.skipped_days.length">
      {{ translate('FeinwerkRetroactiveGoals_NothingFound') }}
    </p>
    <template v-if="hasResult">
      <dl class="fwrg-numbers">
        <div>
          <dt>{{ translate('Goals_ColumnConversions') }}</dt>
          <dd>{{ format.number(run.conversions) }}</dd>
        </div>
        <div v-if="run.revenue">
          <dt>{{ translate('General_ColumnRevenue') }}</dt>
          <dd>{{ format.money(run.revenue) }}</dd>
        </div>
      </dl>
      <p>{{ foundText }}</p>

      <div v-if="run.status === 'previewed'" class="fwrg-decision">
        <p v-if="run.newly_converted_visits">
          {{ translate(
            'FeinwerkRetroactiveGoals_RateChanges',
            format.number(run.newly_converted_visits),
          ) }}
        </p>
        <button
          v-if="isAdmin"
          type="button"
          class="btn fwci-primary"
          :disabled="isBusy"
          @click="$emit('add')"
        >
          {{ translate('FeinwerkRetroactiveGoals_Add') }}
        </button>
        <p v-else>{{ translate('FeinwerkRetroactiveGoals_OnlyAdmins') }}</p>
        <button
          type="button"
          class="btn btn-outline"
          :disabled="isBusy"
          @click="$emit('discard')"
        >
          {{ translate('FeinwerkRetroactiveGoals_Discard') }}
        </button>
        <p v-if="isAdmin" class="fwrg-hint">
          {{ translate('FeinwerkRetroactiveGoals_CanUndo') }}
        </p>
      </div>
    </template>

    <div v-if="skipped.leftOut.length && isSettled" class="alert alert-info">
      {{ daysText('FeinwerkRetroactiveGoals_SkippedDays', skipped.leftOut) }}
    </div>
    <div v-if="skipped.added.length && isSettled" class="alert alert-info">
      {{ daysText('FeinwerkRetroactiveGoals_NotInReports', skipped.added) }}
    </div>

    <p v-if="isEmpty && canGoFurtherBack">
      <button type="button" class="btn btn-outline" :disabled="isBusy" @click="$emit('longer')">
        {{ translate('FeinwerkRetroactiveGoals_TryLonger') }}
      </button>
    </p>

    <template v-if="hasResult">
      <table class="fwrg-bars">
        <caption>
          {{ translate(isPerMonth
            ? 'FeinwerkRetroactiveGoals_PerMonth' : 'FeinwerkRetroactiveGoals_PerWeek') }}
        </caption>
        <tbody>
          <tr v-for="bar in bars" :key="bar.from">
            <th scope="row">{{ format.range(bar.from, bar.to) }}</th>
            <td>
              <span class="fwrg-bar" :style="{ width: `${barWidth(bar)}%` }" />
              {{ format.number(bar.conversions) }}
            </td>
          </tr>
        </tbody>
      </table>

      <template v-if="run.examples.length">
        <h4>{{ translate('FeinwerkRetroactiveGoals_Examples') }}</h4>
        <table ref="examples" class="entityTable fwrg-stack">
          <thead>
            <tr>
              <th>{{ translate('FeinwerkRetroactiveGoals_Visit') }}</th>
              <th>{{ translate('FeinwerkRetroactiveGoals_Matched') }}</th>
              <th v-if="run.revenue">{{ translate('General_ColumnRevenue') }}</th>
            </tr>
          </thead>
          <tbody>
            <tr v-for="(example, index) in examples" :key="index">
              <td class="fwrg-nowrap">
                <a
                  :href="visitUrl(run, example)"
                  target="_blank"
                  rel="noopener"
                  :title="translate('FeinwerkRetroactiveGoals_ShowVisit')"
                >{{ format.time(example.local_time) }}</a>
              </td>
              <td class="fwrg-break">{{ example.matched }}</td>
              <td v-if="run.revenue" class="fwrg-nowrap">{{ format.money(example.revenue) }}</td>
            </tr>
          </tbody>
        </table>
        <button
          v-if="examples.length < run.examples.length"
          type="button"
          class="btn-link"
          @click="showAll()"
        >
          {{ translate('FeinwerkRetroactiveGoals_ShowAll', format.number(run.examples.length)) }}
        </button>
      </template>
    </template>
  </section>
</template>

<script lang="ts">
import { defineComponent, nextTick, PropType } from 'vue';
import { ActivityIndicator, Progressbar, translate } from 'CoreHome';
import { Bar, bars, isLong } from '../lib/dates';
import Format from '../lib/format';
import { reportUrl, visitUrl } from '../lib/links';
import { DayWithout, Example, Run } from '../types';

const FIRST_EXAMPLES = 3;

export default defineComponent({
  components: { ActivityIndicator, Progressbar },
  props: {
    run: { type: Object as PropType<Run>, required: true },
    format: { type: Object as PropType<Format>, required: true },
    isAdmin: Boolean,
    /** whether there are days before this run that a preview could look at */
    canGoFurtherBack: Boolean,
    /** whether this user may do the next step */
    canWork: Boolean,
    /** whether the page is at work on this run or watches it */
    isFollowed: Boolean,
    /** whether a click is being processed */
    isBusy: Boolean,
  },
  emits: ['add', 'discard', 'longer', 'retry'],
  data() {
    return { showsAll: false };
  },
  computed: {
    isSettled(): boolean {
      return !this.run.is_working && this.run.status !== 'undone';
    },
    isEmpty(): boolean {
      return this.run.status === 'previewed' && !this.run.conversions;
    },
    hasResult(): boolean {
      return this.isSettled && this.run.conversions > 0;
    },
    isSearching(): boolean {
      return ['preview', 'adding'].includes(this.run.status);
    },
    progress(): number {
      return this.run.visits_total
        ? Math.floor((this.run.visits_checked / this.run.visits_total) * 100) : 100;
    },
    progressText(): string {
      return translate(
        `FeinwerkRetroactiveGoals_Working_${this.run.status}`,
        this.format.number(this.run.visits_checked),
        this.format.number(this.run.visits_total),
      );
    },
    statusText(): string {
      return translate(`FeinwerkRetroactiveGoals_Status_${this.run.status}`);
    },
    removed(): number {
      return this.run.kept_days
        .reduce((left, entry) => left - entry.conversions, this.run.conversions);
    },
    foundText(): string {
      return translate(
        'FeinwerkRetroactiveGoals_FoundIn',
        this.format.number(this.run.visits),
        this.format.number(this.run.visits_checked),
        this.format.percent(this.run.visits / Math.max(this.run.visits_checked, 1)),
      );
    },
    /** Data can also go missing after the conversions of a day were added. */
    skipped(): { leftOut: DayWithout[], added: DayWithout[] } {
      const added = new Set(this.run.days.map((day) => day.date));
      return {
        leftOut: this.run.skipped_days.filter((day) => !added.has(day.date)),
        added: this.run.skipped_days.filter((day) => added.has(day.date)),
      };
    },
    isPerMonth(): boolean {
      return isLong(this.run.start_date, this.run.end_date);
    },
    bars(): Bar[] {
      return bars(this.run.days, this.run.start_date, this.run.end_date);
    },
    examples(): Example[] {
      return this.showsAll ? this.run.examples : this.run.examples.slice(0, FIRST_EXAMPLES);
    },
  },
  watch: {
    'run.idrun': function newRun() {
      this.showsAll = false;
    },
  },
  methods: {
    daysText(key: string, days: DayWithout[]): string {
      return translate(
        key,
        this.format.number(days.reduce((sum, day) => sum + day.conversions, 0)),
        this.format.days(days),
      );
    },
    reportUrl,
    visitUrl,
    /** Called by the page, so that eyes and keyboard follow what the user has started. */
    show() {
      const heading = this.$refs.heading as HTMLElement;
      heading.focus({ preventScroll: true });
      heading.scrollIntoView({ block: 'start' });
    },
    async showAll() {
      this.showsAll = true;
      await nextTick();
      // the button that had the focus is gone
      const links = (this.$refs.examples as HTMLElement).querySelectorAll('a');
      if (links[FIRST_EXAMPLES]) {
        links[FIRST_EXAMPLES].focus();
      }
    },
    barWidth(bar: Bar): number {
      const most = Math.max(...this.bars.map((entry) => entry.conversions), 1);
      return bar.conversions ? Math.max((bar.conversions / most) * 75, 1) : 0;
    },
  },
});
</script>
