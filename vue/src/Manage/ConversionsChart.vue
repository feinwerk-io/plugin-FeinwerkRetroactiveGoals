<!--
  Matomo - free/libre analytics platform

  @link    https://matomo.org
  @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later

  The conversions of a run over time. Every column names its period and number: under the pointer
  in Matomo's tooltip, above the chart for the column that the arrow keys reach (Matomo's tooltip
  only follows the pointer), and as a list for screen readers.
-->
<template>
  <figure class="fwrg-chart">
    <figcaption>
      <span
        class="fwrg-chart__title"
        :class="{ 'is-replaced': hasFocus && !hasPart }"
      >{{ title }}</span>
      <span
        v-if="hasPart"
        class="fwrg-chart__hint"
        :class="{ 'is-replaced': hasFocus }"
        aria-hidden="true"
      >
        <span class="fwrg-chart__swatch" />
        {{ translate('FeinwerkRetroactiveGoals_IncompletePeriod') }}
      </span>
      <span v-if="hasFocus" class="fwrg-chart__focused" aria-hidden="true">
        {{ text(bars[current]) }}
      </span>
    </figcaption>
    <ol
      ref="columns"
      v-tooltips="{ show: false }"
      class="fwrg-chart__columns"
      :style="{ maxWidth: `${bars.length * WIDEST_COLUMN}px` }"
      @keydown="move($event)"
    >
      <li
        v-for="(bar, index) in bars"
        :key="bar.from"
        class="fwrg-chart__column"
        :title="fullText(bar)"
        :tabindex="index === current ? 0 : -1"
        @focus="focusOn(index)"
        @blur="hasFocus = false"
      >
        <span class="fwrg-chart__text">{{ fullText(bar) }}</span>
        <span
          v-if="bar.conversions"
          class="fwrg-chart__bar"
          :class="{ 'is-part': bar.isPart }"
          :style="{ height: `${(bar.conversions / bars[highest].conversions) * 100}%` }"
          aria-hidden="true"
        >
          <span
            v-if="index === highest"
            class="fwrg-chart__value"
            :class="{ 'is-late': index >= bars.length / 2 }"
          >{{ format.number(bar.conversions) }}</span>
        </span>
        <span v-if="hasLabel(index)" class="fwrg-chart__label" aria-hidden="true">
          {{ unit === 'Month' ? format.month(bar.from) : format.shortDay(bar.from) }}
        </span>
      </li>
    </ol>
  </figure>
</template>

<script lang="ts">
import { defineComponent, PropType } from 'vue';
import { Tooltips, translate } from 'CoreHome';
import {
  Bar, bars, Unit, unitOf,
} from '../lib/dates';
import Format from '../lib/format';
import { Run } from '../types';

/** as many as have room on a phone */
const MOST_LABELS = { Day: 6, Week: 6, Month: 4 };
/** pixels, so that a few columns do not stand far apart */
const WIDEST_COLUMN = 64;

export default defineComponent({
  directives: { Tooltips },
  props: {
    run: { type: Object as PropType<Run>, required: true },
    format: { type: Object as PropType<Format>, required: true },
  },
  data() {
    return {
      /** the column that had the focus last */
      reached: null as number | null,
      hasFocus: false,
      WIDEST_COLUMN,
    };
  },
  computed: {
    unit(): Unit {
      return unitOf(this.run.start_date, this.run.end_date);
    },
    bars(): Bar[] {
      const { run } = this;
      return bars(run.days, run.start_date, run.end_date, run.created_local_time.substring(0, 10));
    },
    title(): string {
      return {
        Day: translate('FeinwerkRetroactiveGoals_PerDay'),
        Week: translate('FeinwerkRetroactiveGoals_PerWeek'),
        Month: translate('FeinwerkRetroactiveGoals_PerMonth'),
      }[this.unit];
    },
    /** Why the first or last column can be low: only said when there is one with conversions. */
    hasPart(): boolean {
      return this.bars.some((bar) => bar.isPart && bar.conversions);
    },
    highest(): number {
      const numbers = this.bars.map((bar) => bar.conversions);
      return numbers.indexOf(Math.max(...numbers));
    },
    /** The only stop for the tab key. */
    current(): number {
      return this.reached === null ? this.highest : this.reached;
    },
  },
  methods: {
    text(bar: Bar): string {
      return `${this.format.range(bar.from, bar.to)}: ${this.format.number(bar.conversions)}`;
    },
    /** With what the other columns only show. */
    fullText(bar: Bar): string {
      return bar.isPart
        ? `${this.text(bar)} · ${translate('FeinwerkRetroactiveGoals_IncompletePeriod')}`
        : this.text(bar);
    },
    /** Every label has the room of the columns up to the next one. */
    hasLabel(index: number): boolean {
      const step = Math.ceil(this.bars.length / MOST_LABELS[this.unit]);
      return index % step === 0 && this.bars.length - index >= step;
    },
    focusOn(index: number) {
      this.reached = index;
      this.hasFocus = true;
    },
    move(event: KeyboardEvent) {
      const last = this.bars.length - 1;
      const next = {
        ArrowLeft: Math.max(this.current - 1, 0),
        ArrowRight: Math.min(this.current + 1, last),
        Home: 0,
        End: last,
      }[event.key];
      const isShortcut = event.altKey || event.ctrlKey || event.metaKey || event.shiftKey;
      if (next === undefined || isShortcut) {
        return;
      }
      event.preventDefault();
      ((this.$refs.columns as HTMLElement).children[next] as HTMLElement).focus();
    },
  },
});
</script>
