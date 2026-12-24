<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Plugins\FeinwerkRetroactiveGoals\Fast;

/**
 * The visits of a run in which its goal may have been reached, the latest first.
 */
class CandidateList
{
    /** @var int */
    private $position = 0;

    /**
     * @param string $asOf UTC; the list says nothing about visits with their last action at this time or later
     * @param array[] $visits idvisit, visit_last_action_time
     * @param bool $isComplete whether there are no more before the last one
     * @param int[] $idActions the pages, titles or names that match, for the next question
     */
    public function __construct(
        public readonly string $asOf,
        private readonly array $visits,
        public readonly bool $isComplete,
        public readonly array $idActions
    ) {
    }

    /** Whether everything the list says nothing about has been read already. */
    public function covers(string $cursorTime, int $cursorIdVisit): bool
    {
        return $cursorTime < $this->asOf || ($cursorTime === $this->asOf && $cursorIdVisit === 0);
    }

    /**
     * The next visits after the one read last, as LogReader::getVisits() gives them. The position only moves on: a run
     * never goes back.
     *
     * @return array[] idvisit, visit_last_action_time
     */
    public function after(string $cursorTime, int $cursorIdVisit, int $limit): array
    {
        while (isset($this->visits[$this->position])) {
            $time = $this->visits[$this->position]['visit_last_action_time'];
            if ($time < $cursorTime || ($time === $cursorTime && (int) $this->visits[$this->position]['idvisit'] < $cursorIdVisit)) {
                break;
            }
            $this->position++;
        }
        return array_slice($this->visits, $this->position, $limit);
    }
}
