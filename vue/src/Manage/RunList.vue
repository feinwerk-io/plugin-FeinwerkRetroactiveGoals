<!--
  Matomo - free/libre analytics platform

  @link    https://matomo.org
  @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
-->
<template>
  <p v-if="!runs.length">{{ translate('FeinwerkRetroactiveGoals_NoRuns') }}</p>
  <table v-else class="entityTable fwrg-stack fwrg-runs">
    <thead>
      <tr>
        <th>{{ translate('General_Goal') }}</th>
        <th>{{ translate('FeinwerkRetroactiveGoals_Period') }}</th>
        <th>{{ translate('FeinwerkRetroactiveGoals_Conversions') }}</th>
        <th>{{ translate('FeinwerkRetroactiveGoals_Status') }}</th>
        <th>{{ translate('FeinwerkRetroactiveGoals_Started') }}</th>
        <th>{{ translate('FeinwerkRetroactiveGoals_Actions') }}</th>
      </tr>
    </thead>
    <tbody>
      <tr v-for="run in runs" :key="run.idrun">
        <td class="fwrg-break fwrg-stack__title">{{ run.goal_name }}</td>
        <td :data-label="translate('FeinwerkRetroactiveGoals_Period')">
          {{ format.range(run.start_date, run.end_date) }}
        </td>
        <td :data-label="translate('FeinwerkRetroactiveGoals_Conversions')">
          {{ format.number(run.conversions) }}
        </td>
        <td :data-label="translate('FeinwerkRetroactiveGoals_Status')">
          {{ translate(`FeinwerkRetroactiveGoals_Status_${run.status}`) }}
        </td>
        <td :data-label="translate('FeinwerkRetroactiveGoals_Started')">
          {{ format.day(run.created_local_time.substring(0, 10)) }}, {{ run.login }}
        </td>
        <td class="fwrg-actions">
          <button type="button" class="btn-link" :disabled="isBusy" @click="$emit('open', run)">
            {{ translate('FeinwerkRetroactiveGoals_Show') }}
          </button>
          <button
            v-if="['preview', 'previewed'].includes(run.status)"
            type="button"
            class="btn-link"
            :disabled="isBusy"
            @click="$emit('discard', run)"
          >
            {{ translate('FeinwerkRetroactiveGoals_Discard') }}
          </button>
          <button
            v-else-if="isAdmin && run.can_undo"
            type="button"
            class="btn-link"
            :disabled="isBusy"
            @click="$emit('undo', run, $event.currentTarget)"
          >
            {{ translate('FeinwerkRetroactiveGoals_Undo') }}
          </button>
          <span v-else-if="isAdmin && run.status === 'done' && run.conversions" class="fwrg-quiet">
            {{ translate('FeinwerkRetroactiveGoals_UndoGone') }}
          </span>
        </td>
      </tr>
    </tbody>
  </table>
</template>

<script lang="ts">
import { defineComponent, PropType } from 'vue';
import Format from '../lib/format';
import { RunOverview } from '../types';

export default defineComponent({
  props: {
    runs: { type: Array as PropType<RunOverview[]>, required: true },
    format: { type: Object as PropType<Format>, required: true },
    isAdmin: Boolean,
    isBusy: Boolean,
  },
  emits: ['open', 'undo', 'discard'],
});
</script>
