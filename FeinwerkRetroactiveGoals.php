<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Plugins\FeinwerkRetroactiveGoals;

use Piwik\Common;
use Piwik\Container\StaticContainer;
use Piwik\Option;
use Piwik\Plugins\FeinwerkRetroactiveGoals\Dao\RunRepository;
use Piwik\Plugins\FeinwerkRetroactiveGoals\Dao\Tables;
use Piwik\Plugins\FeinwerkRetroactiveGoals\Feedback\PluginFeedback;
use Piwik\Plugins\FeinwerkRetroactiveGoals\Run\DueReports;

class FeinwerkRetroactiveGoals extends \Piwik\Plugin
{
    /** Texts of the page: the plugin's own ones without its name, and Matomo's */
    private const OWN_TEXTS = [
        'PluginName', 'Intro', 'NoGoal', 'NoSupportedGoal', 'NoRawData', 'LastDays',
        'AsFarAsPossible', 'OwnPeriod', 'AtMost', 'From', 'To', 'Range', 'StartPreview',
        'AvailableFrom', 'Reason_manually', 'Reason_visit_duration', 'Reason_unknown', 'TooLong',
        'RequestFailed', 'ConnectionLost', 'Stopped', 'TryAgain', 'ContinuesAlone', 'HourlyTasks', 'Working_preview', 'Working_adding',
        'Status_preview', 'Status_previewed', 'Status_adding', 'Status_recalculating', 'Status_done',
        'Status_undoing', 'Status_recalculating_undo', 'Status_undone', 'Added', 'Undone', 'KeptDays', 'ShowReport',
        'NothingFound', 'TryLonger', 'FoundIn', 'RateChanges', 'Add', 'CanUndo', 'OnlyAdmins', 'Discard', 'PerDay', 'PerWeek', 'PerMonth',
        'IncompletePeriod',
        'SkippedDays', 'NotInReports', 'Examples', 'ShowAll', 'Visit', 'Matched', 'ShowVisit', 'Runs', 'NoRuns', 'Started', 'Period', 'Status', 'Conversions', 'Actions', 'Show', 'Undo',
        'UndoGone', 'Remove', 'UndoConfirm', 'FeedbackQuestion_retroactive_goals', 'FeedbackYes', 'FeedbackNo', 'FeedbackThanks',
        'FeedbackThanksDown', 'FeedbackThanksDownLink', 'Support', 'SupportTitle',
    ];
    private const MATOMO_TEXTS = [
        'General_Cancel', 'General_ColumnRevenue', 'General_Goal', 'Goals_ManageGoals',
    ];

    public function registerEvents()
    {
        return [
            'Db.getTablesInstalled' => 'getTablesInstalled',
            'SitesManager.deleteSite.end' => 'deleteSite',
            'UsersManager.deleteUser' => 'deleteUser',
            'Translate.getClientSideTranslationKeys' => 'getClientSideTranslationKeys',
            'AssetManager.getStylesheetFiles' => 'getStylesheetFiles',
            'AssetManager.getJavaScriptFiles' => 'getJavaScriptFiles',
            'Template.beforeGoalListActionsHead' => 'addToGoalListHead',
            'Template.beforeGoalListActionsBody' => 'addToGoalListBody',
            'API.Goals.addGoal.end' => 'onGoalCreated',
            'Template.jsGlobalVariables' => 'offerForNewGoal',
        ];
    }

    public function install()
    {
        Tables::install();
        GoalPage::saveNewGoals([]);
    }

    public function uninstall()
    {
        Tables::uninstall();
        Option::delete(GoalPage::OPTION);
        Option::delete(DueReports::OPTION);
        Option::deleteLike(PluginFeedback::THROTTLE_OPTION_PREFIX . '%');
    }

    public function deleteUser($login)
    {
        Option::deleteLike(PluginFeedback::userOptionPattern((string) $login));
    }

    public function deleteSite($idSite)
    {
        StaticContainer::get(RunRepository::class)->deleteSite((int) $idSite);
    }

    public function getStylesheetFiles(&$files)
    {
        foreach (['retroactivegoals', 'promo', 'feinwerklogo', 'connectorinstaller'] as $file) {
            $files[] = "plugins/FeinwerkRetroactiveGoals/stylesheets/$file.css";
        }
    }

    public function getJavaScriptFiles(&$files)
    {
        // the tip line and the page that installs the Feinwerk Connector
        $files[] = 'plugins/FeinwerkRetroactiveGoals/javascripts/promo.js';
        $files[] = 'plugins/FeinwerkRetroactiveGoals/javascripts/connectorinstaller.js';
    }

    public function getClientSideTranslationKeys(&$keys)
    {
        foreach (self::OWN_TEXTS as $key) {
            $keys[] = 'FeinwerkRetroactiveGoals_' . $key;
        }
        array_push($keys, ...self::MATOMO_TEXTS);
    }

    public function addToGoalListHead(&$html)
    {
        $html .= GoalPage::head();
    }

    public function addToGoalListBody(&$html, $goal)
    {
        $html .= GoalPage::cell($goal);
    }

    public function onGoalCreated($idGoal, $call)
    {
        GoalPage::rememberNewGoal((int) ($call['parameters']['idSite'] ?? 0), (int) $idGoal);
    }

    public function offerForNewGoal(&$javaScript)
    {
        $javaScript .= GoalPage::offerForNewGoal();
    }

    public function getTablesInstalled(&$allTablesInstalled)
    {
        $allTablesInstalled[] = Common::prefixTable(Tables::RUN);
        $allTablesInstalled[] = Common::prefixTable(Tables::CONVERSION);
    }
}
