/*!
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

import { AjaxHelper, translate } from 'CoreHome';
import { Run, RunOverview } from '../types';

const WAIT_BEFORE_RETRY = [2000, 4000, 8000];

class ConnectionLost extends Error {}

/** Matomo's API escapes its messages as HTML; Vue escapes them again. */
function decode(text: string): string {
  const area = document.createElement('textarea');
  area.innerHTML = text;
  return area.value;
}

interface Failure {
  responseJSON?: { message?: string };
}

/**
 * AjaxHelper.post() is no help here: it replaces the message of an API error with HTTP 400 by
 * "Something went wrong", and it never settles when there is no answer from the server at all.
 */
function send<R>(method: string, params: QueryParameters): Promise<R> {
  return new Promise<R>((resolve, reject) => {
    const helper = new AjaxHelper<R>();
    helper.abortable = false; // Matomo aborts requests when the URL changes
    helper.setFormat('json');
    helper.useCallbackInCaseOfError();
    helper.setErrorCallback((xhr: { status: number }) => {
      if (!xhr.status) {
        reject(new ConnectionLost(translate('FeinwerkRetroactiveGoals_ConnectionLost')));
      }
    });
    helper.addParams({ module: 'API', format: 'json', method }, 'get');
    helper.addParams(params, 'post');

    const fail = (failure: Failure) => {
      const text = failure.responseJSON?.message;
      reject(new Error(text ? decode(text) : translate('FeinwerkRetroactiveGoals_RequestFailed')));
    };
    helper.send().then((response) => {
      if ((response as { result?: string }).result === 'error') {
        fail({ responseJSON: response as { message?: string } });
      } else {
        resolve(response as R);
      }
    }, fail);
  });
}

async function call<R>(name: string, params: QueryParameters, isRepeatable = false): Promise<R> {
  for (let attempt = 0; ; attempt += 1) {
    try {
      // eslint-disable-next-line no-await-in-loop
      return await send<R>(`FeinwerkRetroactiveGoals.${name}`, params);
    } catch (failure) {
      const wait = WAIT_BEFORE_RETRY[attempt];
      if (!isRepeatable || !(failure instanceof ConnectionLost) || !wait) {
        throw failure;
      }
      // eslint-disable-next-line no-await-in-loop
      await new Promise((resolve) => { setTimeout(resolve, wait); });
    }
  }
}

export function startPreview(
  idSite: number,
  idGoal: number,
  startDate: string,
  endDate: string,
): Promise<Run> {
  return call('startPreview', {
    idSite, idGoal, startDate, endDate,
  });
}

type RunMethod = 'getRun' | 'continueRun' | 'addConversions' | 'undoRun' | 'deletePreview';

export function onRun(method: RunMethod, idSite: number, idRun: number): Promise<Run> {
  return call(method, { idSite, idRun }, ['getRun', 'continueRun'].includes(method));
}

export function getRuns(idSite: number): Promise<RunOverview[]> {
  return call('getRuns', { idSite, filter_limit: -1 });
}
