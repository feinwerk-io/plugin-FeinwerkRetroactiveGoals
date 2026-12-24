<!--
  Matomo - free/libre analytics platform

  @link    https://matomo.org
  @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
-->
<template>
  <div class="fwrg">
    <ContentBlock :content-title="translate('FeinwerkRetroactiveGoals_PluginName')">
      <p>{{ translate('FeinwerkRetroactiveGoals_Intro') }}</p>

      <p v-if="!hasSupportedGoal" class="fwrg-empty">
        {{ translate(goals.length
          ? 'FeinwerkRetroactiveGoals_NoSupportedGoal' : 'FeinwerkRetroactiveGoals_NoGoal') }}
        <a :href="goalsUrl()">{{ translate('Goals_ManageGoals') }}</a>
      </p>
      <p v-else-if="!firstDay" class="fwrg-empty">
        {{ translate('FeinwerkRetroactiveGoals_NoRawData') }}
      </p>
      <form v-else class="fwrg-form" @submit.prevent="preview()">
        <label class="fwrg-field fwrg-field--goal">
          <span>{{ translate('General_Goal') }}</span>
          <select
            ref="goal"
            v-model.number="idGoal"
            class="browser-default"
            :disabled="isBusy"
          >
            <option
              v-for="goal in goals"
              :key="goal.idgoal"
              :value="goal.idgoal"
              :disabled="!goal.is_supported"
            >
              {{ optionText(goal) }}
            </option>
          </select>
        </label>
        <label class="fwrg-field fwrg-field--span">
          <span>{{ translate('FeinwerkRetroactiveGoals_Period') }}</span>
          <select v-model="span" class="browser-default" :disabled="isBusy" @change="setPeriod()">
            <option v-for="days in spans" :key="days" :value="`${days}`">
              {{ translate('FeinwerkRetroactiveGoals_LastDays', `${days}`) }}
            </option>
            <option value="max">
              {{ translate('FeinwerkRetroactiveGoals_AsFarAsPossible') }}
            </option>
            <option value="own">{{ translate('FeinwerkRetroactiveGoals_OwnPeriod') }}</option>
          </select>
        </label>
        <label v-if="span === 'own'" class="fwrg-field">
          <span>{{ translate('FeinwerkRetroactiveGoals_From') }}</span>
          <input
            v-model="start"
            type="date"
            required
            class="browser-default"
            :min="firstDay"
            :max="end || lastDay"
            :disabled="isBusy"
          />
        </label>
        <label v-if="span === 'own'" class="fwrg-field">
          <span>{{ translate('FeinwerkRetroactiveGoals_To') }}</span>
          <input
            v-model="end"
            type="date"
            required
            class="browser-default"
            :min="start || firstDay"
            :max="lastDay"
            :disabled="isBusy"
          />
        </label>
        <button
          type="submit"
          class="btn"
          :class="hasOtherPrimary ? 'btn-outline' : 'fwci-primary'"
          :disabled="isBusy"
        >
          {{ translate('FeinwerkRetroactiveGoals_StartPreview') }}
        </button>
        <p class="fwrg-hint">{{ periodHint }}</p>
      </form>

      <div v-if="error" class="alert alert-danger" role="alert">
        {{ error }}
      </div>

      <ActivityIndicator v-if="isLoading && !isResultShown" :loading="true" />
      <p class="fwrg-announcement" role="status">{{ announcement }}</p>
      <RunResult
        v-if="run && isResultShown"
        ref="result"
        :run="run"
        :format="format"
        :is-admin="isAdmin"
        :can-go-further-back="canGoFurtherBack"
        :can-work="canWorkOn(run)"
        :is-followed="isFollowing"
        :is-busy="isBusy"
        @add="add()"
        @discard="discard(run, 'goal')"
        @retry="work()"
        @longer="lookFurtherBack()"
      />
    </ContentBlock>

    <ContentBlock
      v-if="runs.length || (hasSupportedGoal && firstDay)"
      :content-title="translate('FeinwerkRetroactiveGoals_Runs')"
    >
      <div ref="list" class="fwrg-list" tabindex="-1">
        <RunList
          :runs="listed"
          :format="format"
          :is-admin="isAdmin"
          :is-busy="isBusy"
          @open="open"
          @discard="discard($event, 'list')"
          @undo="askForUndo"
        />
      </div>
      <FeedbackBar
        topic="retroactive_goals"
        :question="translate('FeinwerkRetroactiveGoals_FeedbackQuestion_retroactive_goals')"
        :feedback="feedback"
      />
    </ContentBlock>

    <MatomoDialog v-model="isAsking" @yes="undo()" @close-end="backToList()">
      <div class="ui-confirm fwrg-confirm">
        <h2>{{ undoText }}</h2>
        <!-- eslint-disable-next-line vuejs-accessibility/aria-role -->
        <input role="yes" type="button" :value="translate('FeinwerkRetroactiveGoals_Remove')" />
        <!-- eslint-disable-next-line vuejs-accessibility/aria-role -->
        <input role="no" type="button" :value="translate('General_Cancel')" />
      </div>
    </MatomoDialog>
  </div>
</template>

<script lang="ts">
import { defineComponent, nextTick, PropType } from 'vue';
import {
  ActivityIndicator, ContentBlock, Matomo, MatomoDialog, translate,
} from 'CoreHome';
import FeedbackBar, { FeedbackSettings } from './FeedbackBar.vue';
import RunList from './RunList.vue';
import RunResult from './RunResult.vue';
import { getRuns, onRun, startPreview } from '../lib/api';
import { daysBetween, lastDays, spansWithin } from '../lib/dates';
import Format from '../lib/format';
import { forgetStart, goalsUrl } from '../lib/links';
import {
  GoalOption, Period, Run, RunOverview,
} from '../types';

const WAIT_FOR_OTHERS = 3000;

type Moves = 'always' | 'unless-visible' | 'never';

interface State {
  idGoal: number;
  /** how far to go back: a number of days, 'max' or 'own' for dates of the user's choice */
  span: string;
  start: string;
  end: string;
  run: Run | null;
  runs: RunOverview[];
  toUndo: RunOverview | null;
  isAsking: boolean;
  askedBy: HTMLElement | null;
  /** a click is being processed */
  isBusy: boolean;
  /** a run was asked for and has not come yet; large websites take a moment */
  isLoading: boolean;
  /** the page is at work on the shown run or watches it */
  isFollowing: boolean;
  /** counts what the user opens or starts, so that an answer for something else is dropped */
  turn: number;
  /** counts the requests for the list of runs, only the answer to the latest one is used */
  listTurn: number;
  error: string;
}

export default defineComponent({
  components: {
    ActivityIndicator, ContentBlock, FeedbackBar, MatomoDialog, RunList, RunResult,
  },
  props: {
    idSite: { type: Number, required: true },
    initialGoal: { type: Number, default: 0 },
    /** the user came through a link that asks for the preview of the goal */
    startsPreview: Boolean,
    goals: { type: Array as PropType<GoalOption[]>, required: true },
    period: { type: Object as PropType<Period>, required: true },
    initialRuns: { type: Array as PropType<RunOverview[]>, required: true },
    isAdmin: Boolean,
    feedback: { type: Object as PropType<FeedbackSettings>, required: true },
    currency: { type: String, default: '' },
    language: { type: String, default: 'en' },
  },
  data(): State {
    const supported = this.goals.filter((goal) => goal.is_supported);
    const wanted = supported.find((goal) => goal.idgoal === this.initialGoal) || supported[0];
    return {
      idGoal: wanted ? wanted.idgoal : 0,
      span: 'max',
      start: '',
      end: '',
      run: null,
      runs: this.initialRuns,
      toUndo: null,
      isAsking: false,
      askedBy: null,
      isBusy: false,
      isLoading: false,
      isFollowing: false,
      turn: 0,
      listTurn: 0,
      error: '',
    };
  },
  created() {
    const [shortest] = this.spans;
    this.span = shortest ? `${shortest}` : 'max';
    this.setPeriod();
  },
  mounted() {
    // go on with what was open when the page was closed, first of all with the goal of a link
    const own = this.runs
      .filter((run) => this.canWorkOn(run) && run.login === Matomo.userLogin);
    const wanted = own.find((run) => run.idgoal === this.initialGoal);
    const unfinished = wanted || own[0];
    if (this.startsPreview) {
      forgetStart();
      if (!wanted && this.firstDay && this.initialGoal && this.idGoal === this.initialGoal) {
        this.preview('unless-visible');
        return;
      }
    }
    if (unfinished) {
      const isWanted = !this.initialGoal || this.initialGoal === unfinished.idgoal;
      this.request(() => this.load(unfinished, isWanted), 'never', isWanted);
    }
  },
  beforeUnmount() {
    this.turn += 1;
  },
  watch: {
    form() {
      this.error = '';
    },
  },
  computed: {
    form(): string {
      return `${this.idGoal} ${this.start} ${this.end}`;
    },
    /** The button of a preview adds conversions, so it must not stand under another choice. */
    isResultShown(): boolean {
      const { run } = this;
      return !!run && (!['preview', 'previewed'].includes(run.status)
        || ((run.idgoal === this.idGoal || !this.canSelect(run.idgoal))
          && run.start_date === this.start && run.end_date === this.end));
    },
    hasOtherPrimary(): boolean {
      const { run } = this;
      return !!run && this.isResultShown && (run.can_add || run.is_working
        || (run.status === 'previewed' && !run.conversions && this.canGoFurtherBack));
    },
    canGoFurtherBack(): boolean {
      return !!this.run && !!this.firstDay && this.run.start_date > this.longest.start;
    },
    format(): Format {
      return new Format(this.language, this.currency);
    },
    firstDay(): string {
      return this.period.start_date || '';
    },
    lastDay(): string {
      return this.period.end_date || '';
    },
    /** the most that one preview can cover */
    longest(): { start: string, end: string } {
      return lastDays(this.period.max_days, this.firstDay, this.lastDay);
    },
    periodHint(): string {
      const range = this.span === 'own' ? '' : this.format.range(this.start, this.end);
      const hints: string[] = [];
      if (this.span === 'own' || this.start > this.firstDay) {
        hints.push(translate('FeinwerkRetroactiveGoals_AvailableFrom', this.format.day(this.firstDay)));
      }
      if (this.span === 'max' && this.start > this.firstDay) {
        hints.push(translate('FeinwerkRetroactiveGoals_AtMost', `${this.period.max_days}`));
      }
      // no full stop after the range: dates of some languages end with one
      return [range, hints.join(' ')].filter((text) => text).join(' · ');
    },
    spans(): number[] {
      return this.firstDay ? spansWithin(this.firstDay, this.lastDay) : [];
    },
    hasSupportedGoal(): boolean {
      return this.goals.some((goal) => goal.is_supported);
    },
    /** A preview without a result needs no decision. It is deleted like other old previews. */
    listed(): RunOverview[] {
      const { run: shown } = this;
      return this.runs
        // the shown run knows better whether it can be undone, the list whether others changed it
        .map((run) => (shown && shown.idrun === run.idrun && shown.status === run.status
          ? shown : run))
        .filter((run) => run.status !== 'previewed' || run.conversions);
    },
    /** What a screen reader says about the current run, without the numbers of the progress. */
    announcement(): string {
      const { run } = this;
      if (!run || !this.isResultShown || this.error) {
        return '';
      }
      if (run.status === 'previewed') {
        return run.conversions || run.skipped_days.length
          ? `${translate('FeinwerkRetroactiveGoals_Conversions')}: ${this.format.number(run.conversions)}`
          : translate('FeinwerkRetroactiveGoals_NothingFound');
      }
      return translate(`FeinwerkRetroactiveGoals_Status_${run.status}`);
    },
    undoText(): string {
      return this.toUndo ? translate(
        'FeinwerkRetroactiveGoals_UndoConfirm',
        this.format.number(this.toUndo.conversions),
        this.toUndo.goal_name,
      ) : '';
    },
  },
  methods: {
    goalsUrl,
    optionText(goal: GoalOption): string {
      return goal.is_supported ? goal.name
        : `${goal.name} (${translate(`FeinwerkRetroactiveGoals_Reason_${goal.reason}`)})`;
    },
    setPeriod() {
      if (this.span !== 'own' && this.firstDay) {
        Object.assign(this, this.daysOf(this.span));
      }
    },
    daysOf(span: string): { start: string, end: string } {
      const days = span === 'max' ? this.period.max_days : Number(span);
      return lastDays(days, this.firstDay, this.lastDay);
    },
    /** The choice that stands for the days of a run today. */
    spanOf(run: RunOverview): string {
      if (!this.firstDay) {
        return 'own';
      }
      return [...this.spans.map((days) => `${days}`), 'max'].find((span) => {
        const { start, end } = this.daysOf(span);
        return start === run.start_date && end === run.end_date;
      }) || 'own';
    },
    canWorkOn(run: RunOverview): boolean {
      return run.is_working && (this.isAdmin || run.status === 'preview');
    },
    preview(moves: Moves = 'always') {
      if (daysBetween(this.start, this.end) >= this.period.max_days) {
        this.error = translate('FeinwerkRetroactiveGoals_TooLong', `${this.period.max_days}`);
        return Promise.resolve();
      }
      const { run } = this;
      if (run && this.isFollowing && run.status === 'preview' && this.isSamePreview(run)) {
        const result = this.result();
        if (result) {
          result.show(); // a new one would begin again
        }
        return Promise.resolve();
      }
      return this.request(
        () => startPreview(this.idSite, this.idGoal, this.start, this.end),
        moves,
      );
    },
    /** Whether the user's preview of what is chosen in the form is meant. */
    isSamePreview(run: RunOverview): boolean {
      return run.idgoal === this.idGoal && run.start_date === this.start
        && run.end_date === this.end && run.login === Matomo.userLogin;
    },
    result(): { show(): void, isInView(): boolean } | null {
      return this.$refs.result as { show(): void, isInView(): boolean } | null;
    },
    lookFurtherBack() {
      this.span = 'max';
      this.setPeriod();
      return this.preview();
    },
    open(run: RunOverview) {
      return this.request(() => this.load(run));
    },
    canSelect(idGoal: number): boolean {
      return this.goals.some((goal) => goal.is_supported && goal.idgoal === idGoal);
    },
    /** Reads a run and sets the form to it, unless the user came for another goal. */
    async load({ idrun }: RunOverview, setsForm = true): Promise<Run> {
      const run = await onRun('getRun', this.idSite, idrun);
      if (!setsForm) {
        return run;
      }
      if (this.canSelect(run.idgoal)) {
        this.idGoal = run.idgoal;
      }
      if (this.start !== run.start_date || this.end !== run.end_date) {
        Object.assign(this, {
          span: this.spanOf(run), start: run.start_date, end: run.end_date,
        });
      }
      return run;
    },
    work() {
      const { run } = this;
      return run ? this.request(() => onRun('continueRun', this.idSite, run.idrun))
        : Promise.resolve();
    },
    add() {
      const { run } = this;
      return run ? this.request(() => onRun('addConversions', this.idSite, run.idrun))
        : Promise.resolve();
    },
    askForUndo(run: RunOverview, button: HTMLElement) {
      this.toUndo = run;
      this.askedBy = button;
      nextTick(() => { // the dialog takes its text when it opens
        this.isAsking = true;
      });
    },
    undo() {
      const run = this.toUndo;
      this.askedBy = null;
      return run ? this.request(() => onRun('undoRun', this.idSite, run.idrun))
        : Promise.resolve();
    },
    backToList() {
      if (this.askedBy) {
        this.askedBy.focus();
      }
    },
    async discard(run: RunOverview, focusNext: 'goal' | 'list') {
      if (this.isBusy) {
        return;
      }
      const isShown = !!this.run && this.run.idrun === run.idrun;
      if (isShown) {
        this.turn += 1; // the work on it ends here
      }
      const { turn } = this;
      const isDiscarded = await this.guarded(async () => {
        await onRun('deletePreview', this.idSite, run.idrun);
        if (isShown) {
          this.show(null);
        }
      });
      if (isShown && !isDiscarded) {
        await this.catchUp(turn);
      }
      if (isDiscarded) { // the button that had the focus is gone
        await nextTick();
        const next = this.$refs[focusNext] as HTMLElement | undefined;
        if (next) {
          next.focus({ preventScroll: true });
        }
      }
    },
    show(run: Run | null) {
      this.run = run;
      this.isFollowing = !!run && run.is_working && !run.error;
      if (run) {
        this.runs = this.runs.map((entry) => (entry.idrun === run.idrun ? run : entry));
      }
    },
    /**
     * Shows the run a request returns and follows it until it waits for a decision.
     * @param moves whether the page and the focus move to the result
     * @param isAwaited whether the user waits for a result under the form
     */
    async request(start: () => Promise<Run>, moves: Moves = 'always', isAwaited = true) {
      if (this.isBusy) {
        return;
      }
      this.turn += 1;
      const { turn } = this;
      let started: Run | null = null;
      const isAnswered = await this.guarded(async () => {
        this.isLoading = isAwaited;
        try {
          started = await start();
          this.show(started);
        } finally {
          this.isLoading = false;
        }
        await nextTick();
        const result = this.result();
        if (result && (moves === 'always' || (moves === 'unless-visible' && !result.isInView()))) {
          result.show();
        }
      });
      if (!isAnswered) {
        await this.catchUp(turn);
        return;
      }
      await this.follow(turn, started);
    },
    /** After a request that failed: the shown run may have changed, or the request did arrive. */
    async catchUp(turn: number) {
      const { run } = this;
      if (!run) {
        return;
      }
      let latest: Run;
      try {
        latest = await onRun('getRun', this.idSite, run.idrun);
        if (turn !== this.turn) {
          return;
        }
        this.show(latest);
        if (latest.status !== run.status
          && this.error === translate('FeinwerkRetroactiveGoals_ConnectionLost')) {
          this.error = ''; // only the answer was lost
        }
      } catch (e) { // the reason of the first failure stays on the page
        if (turn === this.turn) {
          this.isFollowing = false;
          await this.reload().catch(() => undefined);
        }
        return;
      }
      await this.follow(turn, latest);
    },
    /** @param followed the run this is about, also when the list has lost it meanwhile */
    async follow(turn: number, followed: Run | null) {
      let failure = '';
      try {
        await this.workOn(turn);
      } catch (e) {
        failure = (e as Error).message;
      }
      if (turn !== this.turn) {
        return;
      }
      try {
        await this.reload();
      } catch (e) {
        failure = failure || (e as Error).message;
      }
      if (turn !== this.turn) {
        return;
      }
      const newer = this.replacementOf(followed);
      if (newer && !this.isBusy) {
        await this.request(() => this.load(newer, false), 'never', false);
      } else if (failure) {
        this.error = failure;
      }
      if (turn === this.turn) {
        this.isFollowing = false;
      }
    },
    async workOn(turn: number) {
      while (turn === this.turn && this.run && this.isFollowing) {
        const { run } = this;
        const canWork = this.canWorkOn(run);
        // eslint-disable-next-line no-await-in-loop
        const next = await onRun(canWork ? 'continueRun' : 'getRun', this.idSite, run.idrun);
        if (turn !== this.turn) {
          return;
        }
        this.show(next);
        if (next.is_working && next.status === run.status
          && next.visits_checked === run.visits_checked
          && next.days_left === run.days_left) {
          // the hourly task or another page is at work
          // eslint-disable-next-line no-await-in-loop
          await new Promise((resolve) => { setTimeout(resolve, WAIT_FOR_OTHERS); });
        }
      }
    },
    /** The same preview, started again in another tab: it has taken the place of this one. */
    replacementOf(run: Run | null): RunOverview | undefined {
      return !run || this.run ? undefined : this.runs.find((other) => other.idrun > run.idrun
        && ['preview', 'previewed'].includes(other.status) && other.idgoal === run.idgoal
        && other.start_date === run.start_date && other.end_date === run.end_date
        && other.login === run.login);
    },
    async reload() {
      this.listTurn += 1;
      const { turn, listTurn } = this;
      const runs = await getRuns(this.idSite);
      if (listTurn !== this.listTurn) {
        return;
      }
      this.runs = runs;
      const { run } = this;
      if (run && turn === this.turn && !runs.some((entry) => entry.idrun === run.idrun)) {
        this.show(null); // discarded by somebody else
      }
    },
    /** One click at a time. Returns whether it worked, otherwise the reason is on the page. */
    async guarded(action: () => Promise<void>): Promise<boolean> {
      if (this.isBusy) {
        return false;
      }
      this.isBusy = true;
      this.error = '';
      try {
        await action();
        await this.reload();
        return true;
      } catch (e) {
        this.error = (e as Error).message;
        await this.reload().catch(() => undefined);
        return false;
      } finally {
        this.isBusy = false;
      }
    },
  },
});
</script>
