<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Plugins\FeinwerkRetroactiveGoals;

use Piwik\Option;
use Piwik\Piwik;
use Piwik\Plugin\Manager as PluginManager;
use Piwik\Plugins\FeinwerkRetroactiveGoals\Dao\RunRepository;
use Piwik\Plugins\FeinwerkRetroactiveGoals\Feedback\PluginFeedback;
use Piwik\Plugins\FeinwerkRetroactiveGoals\Matching\GoalDefinition;
use Piwik\Plugins\FeinwerkRetroactiveGoals\Run\Run;
use Piwik\Plugins\FeinwerkRetroactiveGoals\Run\RunPresenter;
use Piwik\Plugins\FeinwerkRetroactiveGoals\Run\RunService;
use Piwik\Plugins\Goals\API as GoalsAPI;
use Piwik\Plugins\LanguagesManager\LanguagesManager;
use Piwik\Version;

/**
 * Adds past conversions to a goal: Matomo counts a goal only from the moment it is created, this API finds the earlier
 * visits that already reached it.
 *
 * The usual order: `getGoals` and `getAvailablePeriod` show what is possible. `startPreview` starts the search,
 * `continueRun` works on it (call it until `is_working` is false or `error` is set, or wait for the hourly task). The
 * preview changes nothing. `addConversions` adds what the preview found, again followed by `continueRun`. `undoRun` removes exactly the
 * conversions of a run.
 *
 * @method static \Piwik\Plugins\FeinwerkRetroactiveGoals\API getInstance()
 */
class API extends \Piwik\Plugin\API
{
    private const SECONDS_PER_REQUEST = 3;

    /** @var RunService */
    private $service;
    /** @var RunRepository */
    private $runs;
    /** @var RunPresenter */
    private $presenter;

    public function __construct(RunService $service, RunRepository $runs, RunPresenter $presenter)
    {
        $this->service = $service;
        $this->runs = $runs;
        $this->presenter = $presenter;
    }

    /**
     * Lists the goals of a website and whether past conversions can be calculated for them. Needs write access.
     *
     * @param int $idSite ID of the website.
     * @return array[] One entry per goal: `idgoal` (int), `name` (string), `match_attribute` (string, what triggers the
     *                 goal), `is_supported` (bool) and `reason` (string or null, why not: `manually` = triggered by the
     *                 website's own code, which leaves no trace in earlier visits; `unknown` = a trigger or condition this
     *                 plugin does not know). Lists over HTTP are cut at 100 entries unless `filter_limit` says
     *                 otherwise (`-1` = all).
     */
    public function getGoals(int $idSite): array
    {
        Piwik::checkUserHasWriteAccess($idSite);

        return array_values(array_map(static function (array $goal): array {
            $reason = GoalDefinition::fromMatomo($goal)->unsupportedReason();
            return [
                'idgoal' => (int) $goal['idgoal'],
                'name' => $goal['name'],
                'match_attribute' => $goal['match_attribute'],
                'is_supported' => $reason === null,
                'reason' => $reason,
            ];
        }, GoalsAPI::getInstance()->getGoals($idSite)));
    }

    /**
     * Returns the days for which past conversions can be calculated: only days with complete raw data, in weeks and
     * months with complete raw data, so that no report loses numbers when Matomo processes it again. Single days in between
     * can still be left out, see `skipped_days` of `getRun`. Needs write access.
     *
     * @param int $idSite ID of the website.
     * @return array `start_date` (string, YYYY-MM-DD in the website's time zone, or null if there is no such day),
     *               `end_date` (string, today, or null) and `max_days` (int, days one run may cover at most).
     */
    public function getAvailablePeriod(int $idSite): array
    {
        Piwik::checkUserHasWriteAccess($idSite);

        return $this->service->getAvailablePeriod($idSite) + ['max_days' => RunService::MAX_DAYS];
    }

    /**
     * Starts a preview: a search for visits that reached the goal without a conversion. It changes nothing in Matomo's
     * data. Continue with `continueRun`. It replaces your earlier previews for the same goal and days, also one that
     * is still running. Needs write access.
     *
     * @param int $idSite ID of the website.
     * @param int $idGoal ID of the goal, one that `getGoals` lists as supported.
     * @param string $startDate First day, YYYY-MM-DD in the website's time zone, not before `start_date` of
     *                          `getAvailablePeriod`. The last 30 days are quick and often enough; a later preview that
     *                          goes further back counts nothing twice.
     * @param string $endDate Last day, YYYY-MM-DD, today at the latest. For today only actions up to two minutes ago count.
     * @return array The new run, in the shape `getRun` returns.
     */
    public function startPreview(int $idSite, int $idGoal, string $startDate, string $endDate): array
    {
        Piwik::checkUserHasWriteAccess($idSite);

        $goal = GoalsAPI::getInstance()->getGoal($idSite, $idGoal);
        if (empty($goal)) {
            throw new BadRequest("idGoal: the website $idSite has no goal $idGoal.");
        }
        $run = $this->service->startPreview($idSite, $goal, trim($startDate), trim($endDate), (string) Piwik::getCurrentUserLogin());

        return $this->presenter->details($run);
    }

    /**
     * Works on a run for about three seconds and returns its new state. A step that has begun is finished first, which can
     * take longer on large websites. Call it again as long as `is_working` is true and `error` is null. After an error stop calling it: the reason is in `error`, and the hourly task tries the step
     * again. Without any calls that task goes on with the run too. A preview that was discarded, or replaced by a newer one
     * of the same user for the same goal and days, answers with HTTP 400 'has no run'. Needs write access for a preview,
     * admin access while conversions are added or removed.
     *
     * @param int $idSite ID of the website.
     * @param int $idRun ID of the run.
     * @return array The run, in the shape `getRun` returns.
     */
    public function continueRun(int $idSite, int $idRun): array
    {
        Piwik::checkUserHasWriteAccess($idSite);
        $run = $this->find($idSite, $idRun);
        if (!in_array($run->status, [Run::PREVIEW, Run::PREVIEWED], true)) {
            Piwik::checkUserHasAdminAccess($idSite);
        }
        $this->service->advance($run, self::SECONDS_PER_REQUEST);

        return $this->presenter->details($this->find($idSite, $idRun)); // it can be discarded meanwhile
    }

    /**
     * Returns the state and the numbers of a run. Needs write access.
     *
     * @param int $idSite ID of the website.
     * @param int $idRun ID of the run.
     * @return array `idrun`, `idsite`, `idgoal` (int), `goal_name` (string, at the time of the preview), `start_date`,
     *               `end_date` (YYYY-MM-DD), `status` (`preview` = searching, `previewed` = waits for `addConversions`,
     *               `adding`, `recalculating` = asks Matomo to process the reports again, `done`, `undoing`,
     *               `recalculating_undo`, `undone`), `is_working` (bool, `continueRun` has something to do),
     *               `visits_total`, `visits_checked` (int, progress of the search), `days_left` (int, days to go in
     *               `undoing` and both `recalculating` states, otherwise null), `conversions`, `visits` (int, visits
     *               with these conversions), `newly_converted_visits` (int, visits without any conversion before),
     *               `revenue` (float, in the website's currency), `login` (who started it), `created`, `added`, `undone`
     *               (UTC, YYYY-MM-DD HH:MM:SS, or null), `created_local_time` (in the website's time zone), `error` (string or null, why the
     *               current step stopped, the details only for super users; `is_working` stays true then, because the hourly task tries it again), `can_add`, `can_undo` (bool, for the current state, not the user's rights), `days` (per
     *               day with conversions: `date`, `conversions`, `visits`, `newly_converted_visits`, `revenue`),
     *               `skipped_days` (`date`, `conversions`: the reports do not show them, because Matomo no longer has all
     *               data of the week, month or year of that day; they were left out, or added before Matomo deleted data),
     *               `kept_days` (`date`, `conversions`: the reports still count them after the undo, for the same reason;
     *               such a day is no longer in `skipped_days`) and `examples`
     *               (the latest ten: `idvisit`, `server_time` in UTC, `local_time` in the website's time zone, `matched` =
     *               the URL, title or event name that reached the goal, for a goal on the visit duration the address of the page,
     *               download or outlink of the action that did, or its search term or title where it has none, `revenue`; empty if the visits log is disabled).
     */
    public function getRun(int $idSite, int $idRun): array
    {
        Piwik::checkUserHasWriteAccess($idSite);

        return $this->presenter->details($this->find($idSite, $idRun));
    }

    /**
     * Lists all runs of a website, the latest first. Needs write access.
     *
     * @param int $idSite ID of the website.
     * @return array[] The runs as `getRun` describes them (`can_undo` is only a quick check here), without `days`, `skipped_days`, `kept_days` and `examples`. Lists
     *                 over HTTP are cut at 100 entries unless `filter_limit` (`-1` = all) and `filter_offset` say otherwise.
     */
    public function getRuns(int $idSite): array
    {
        Piwik::checkUserHasWriteAccess($idSite);

        return array_map([$this->presenter, 'overview'], $this->runs->findBySite($idSite));
    }

    /**
     * Adds the conversions of a finished preview to Matomo's data and has the reports of these days processed again.
     * Starts the work only, continue with `continueRun`. Can be undone with `undoRun`. Needs admin access.
     *
     * @param int $idSite ID of the website.
     * @param int $idRun ID of a run with the status `previewed`. The goal must not have changed since the preview.
     * @return array The run, in the shape `getRun` returns.
     */
    public function addConversions(int $idSite, int $idRun): array
    {
        Piwik::checkUserHasAdminAccess($idSite);
        $run = $this->find($idSite, $idRun);
        $this->service->addConversions($run);

        return $this->presenter->details($run);
    }

    /**
     * Removes exactly the conversions a run has added and has the reports of these days processed again. Starts the work
     * only, continue with `continueRun`. Conversions stay on days whose reports Matomo can no longer process, because it has
     * deleted data since: `kept_days` lists them. Needs admin access.
     *
     * @param int $idSite ID of the website.
     * @param int $idRun ID of a run with the status `done`, `adding` or `recalculating`.
     * @return array The run, in the shape `getRun` returns.
     */
    public function undoRun(int $idSite, int $idRun): array
    {
        Piwik::checkUserHasAdminAccess($idSite);
        $run = $this->find($idSite, $idRun);
        $this->service->undo($run);

        return $this->presenter->details($run);
    }

    /**
     * Discards a preview. Runs that have added conversions stay in the list. Needs write access.
     *
     * @param int $idSite ID of the website.
     * @param int $idRun ID of a run with the status `preview` or `previewed`.
     * @return array `idrun` (int), the discarded run.
     */
    public function deletePreview(int $idSite, int $idRun): array
    {
        Piwik::checkUserHasWriteAccess($idSite);
        $this->service->deletePreview($this->find($idSite, $idRun));

        return ['idrun' => $idRun];
    }

    /**
     * Sends one answer to the feedback question under the plugin's page to Feinwerk, from the Matomo server: thumb, plugin
     * and Matomo version, browser family and interface language, nothing about websites or visitors. At most one vote per
     * user in 10 seconds. Needs write access to at least one website.
     *
     * @param string $topic The question: `retroactive_goals`.
     * @param string $vote `up` or `down`.
     * @return array `sent` (bool, false if feedback is switched off, too frequent or could not be sent).
     */
    public function sendFeedback(string $topic, string $vote): array
    {
        Piwik::checkUserHasSomeWriteAccess();
        if (!PluginFeedback::enabled()) {
            return ['sent' => false];
        }
        try {
            $payload = PluginFeedback::payload(
                $topic,
                $vote,
                (string) PluginManager::getInstance()->getLoadedPlugin(PluginFeedback::PLUGIN)->getVersion(),
                Version::VERSION,
                (string) ($_SERVER['HTTP_USER_AGENT'] ?? ''),
                LanguagesManager::getLanguageCodeForCurrentUser()
            );
        } catch (\InvalidArgumentException $e) {
            throw new BadRequest('topic must be one of: ' . implode(', ', PluginFeedback::TOPICS) . '. vote must be up or down.');
        }
        $key = PluginFeedback::throttleOption(Piwik::getCurrentUserLogin(), $payload['topic']);
        $server = PluginFeedback::countVote((string) Option::get(PluginFeedback::SERVER_OPTION), time());
        if ($server === null || time() - (int) Option::get($key) < 10) {
            return ['sent' => false];
        }
        Option::set($key, (string) time());
        Option::set(PluginFeedback::SERVER_OPTION, $server);

        return ['sent' => (new PluginFeedback())->send($payload)];
    }

    private function find(int $idSite, int $idRun): Run
    {
        $run = $this->runs->find($idSite, $idRun);
        if ($run === null) {
            throw new BadRequest(
                "idRun: the website $idSite has no run $idRun. A preview is gone once it was discarded, a newer one replaced it or it is older than "
                . RunService::DAYS_KEEP_PREVIEWS . ' days: please start a new preview.'
            );
        }
        return $run;
    }
}
