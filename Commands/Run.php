<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Plugins\FeinwerkRetroactiveGoals\Commands;

use Piwik\API\Request;
use Piwik\Container\StaticContainer;
use Piwik\Plugin\ConsoleCommand;
use Piwik\Plugins\FeinwerkRetroactiveGoals\Dao\RunRepository;
use Piwik\Plugins\FeinwerkRetroactiveGoals\Run\RunPresenter;
use Piwik\Plugins\FeinwerkRetroactiveGoals\Run\RunService;

/**
 * Previews, adds and undoes past conversions without a time limit, for large websites.
 */
class Run extends ConsoleCommand
{
    protected function configure()
    {
        $this->setName('feinwerkretroactivegoals:run');
        $this->setDescription('Finds past conversions of a goal (preview), adds them to the reports or removes them again.');
        $this->addRequiredValueOption('idsite', null, 'ID of the website');
        $this->addRequiredValueOption('idgoal', null, 'ID of the goal, for a new preview');
        $this->addRequiredValueOption('start', null, 'First day, YYYY-MM-DD, for a new preview');
        $this->addRequiredValueOption('end', null, 'Last day, YYYY-MM-DD, for a new preview');
        $this->addRequiredValueOption('run', null, 'ID of an existing run to continue, instead of a new preview');
        $this->addNoValueOption('add', null, 'Add the conversions of the preview');
        $this->addNoValueOption('undo', null, 'Remove the conversions of the run given with --run');
        $this->setHelp('Examples:
  ./console feinwerkretroactivegoals:run --idsite=1 --idgoal=3 --start=2026-01-01 --end=2026-03-31
  ./console feinwerkretroactivegoals:run --idsite=1 --run=7 --add
  ./console feinwerkretroactivegoals:run --idsite=1 --run=7 --undo');
    }

    protected function doExecute(): int
    {
        $input = $this->getInput();
        $idSite = (int) $input->getOption('idsite');
        $idRun = (int) $input->getOption('run');
        $add = $input->getOption('add');
        $undo = $input->getOption('undo');

        if (!$idSite || ($add && $undo) || ($undo && !$idRun)) {
            $this->getOutput()->writeln('<error>Please give --idsite and either --idgoal, --start and --end or --run; --undo needs --run and does not go with --add.</error>');
            return self::FAILURE;
        }

        if (!$idRun) {
            $preview = Request::processRequest('FeinwerkRetroactiveGoals.startPreview', [
                'idSite' => $idSite,
                'idGoal' => (int) $input->getOption('idgoal'),
                'startDate' => (string) $input->getOption('start'),
                'endDate' => (string) $input->getOption('end'),
                'format' => 'original',
            ], []);
            $idRun = $preview['idrun'];
            $this->getOutput()->writeln("Run $idRun: searching {$preview['visits_total']} visits");
            if (!$this->work($idSite, $idRun)) {
                return self::FAILURE;
            }
        } elseif (!$add && !$undo && !$this->work($idSite, $idRun)) {
            return self::FAILURE;
        }

        if ($add || $undo) {
            Request::processRequest(
                'FeinwerkRetroactiveGoals.' . ($add ? 'addConversions' : 'undoRun'),
                ['idSite' => $idSite, 'idRun' => $idRun, 'format' => 'original'],
                []
            );
            if (!$this->work($idSite, $idRun)) {
                return self::FAILURE;
            }
        }
        $this->report($idSite, $idRun);
        return self::SUCCESS;
    }

    private function work(int $idSite, int $idRun): bool
    {
        $run = StaticContainer::get(RunRepository::class)->find($idSite, $idRun);
        if ($run === null) {
            $this->getOutput()->writeln("<error>The website $idSite has no run $idRun.</error>");
            return false;
        }
        while (StaticContainer::get(RunService::class)->advance($run, 10)) {
            $this->getOutput()->writeln("  {$run->status}: {$run->visitsChecked} of {$run->visitsTotal} visits");
        }
        if ($run->error !== null) {
            $this->getOutput()->writeln("<error>Stopped: {$run->error}</error> Start the command again with --run=$idRun to go on.");
            return false;
        }
        return true;
    }

    private function report(int $idSite, int $idRun): void
    {
        $run = StaticContainer::get(RunRepository::class)->find($idSite, $idRun);
        $data = StaticContainer::get(RunPresenter::class)->details($run);
        $this->getOutput()->writeln("Run $idRun, goal '{$data['goal_name']}', {$data['start_date']} to {$data['end_date']}: {$data['status']}");
        $this->renderTable(['Day', 'Conversions', 'Visits', 'Revenue'], array_map(static function (array $day): array {
            return [$day['date'], $day['conversions'], $day['visits'], $day['revenue']];
        }, $data['days']));
        $this->getOutput()->writeln("Total: {$data['conversions']} conversions in {$data['visits']} visits, revenue {$data['revenue']}");
        foreach ($data['skipped_days'] as $day) {
            $this->getOutput()->writeln("Left out: {$day['conversions']} conversions on {$day['date']}, Matomo no longer has all data of its week, month or year");
        }
        foreach ($data['kept_days'] as $day) {
            $this->getOutput()->writeln("Not removed: {$day['conversions']} conversions on {$day['date']}, Matomo no longer has all data of its week, month or year");
        }
        if ($data['can_add']) {
            $this->getOutput()->writeln("Nothing is changed yet. To add these conversions, run the command with --idsite=$idSite --run=$idRun --add");
        }
    }
}
