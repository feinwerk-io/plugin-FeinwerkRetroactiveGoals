<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Plugins\FeinwerkRetroactiveGoals\Run;

/**
 * What a run found or added: numbers per day, the latest examples, the days it left out and those its undo left out.
 */
class Summary
{
    private const EXAMPLES = 10;

    /** @var array<string, array{conversions: int, visits: int, newly_converted: int, revenue: float}> by day */
    private $days = [];
    /** @var array<string, int> conversions that the reports do not show, by day: left out, or added too late */
    private $skipped = [];
    /** @var array<string, int> conversions that the reports still show after the undo, by day */
    private $kept = [];
    /** @var array[] without texts from the visits: those are deleted with the visit, this summary is not */
    private $examples = [];

    public function add(string $day, int $conversions, int $visits, int $newlyConverted, float $revenue): void
    {
        $sum = $this->days[$day] ?? ['conversions' => 0, 'visits' => 0, 'newly_converted' => 0, 'revenue' => 0.0];
        $this->days[$day] = [
            'conversions' => $sum['conversions'] + $conversions,
            'visits' => $sum['visits'] + $visits,
            'newly_converted' => $sum['newly_converted'] + $newlyConverted,
            'revenue' => round($sum['revenue'] + $revenue, 2),
        ];
    }

    public function skip(string $day): void
    {
        $this->skipped[$day] = ($this->skipped[$day] ?? 0) + 1;
    }

    /** Notes a day whose conversions were added, but whose reports can no longer show them. */
    public function skipAdded(string $day): void
    {
        $this->skipped[$day] = ($this->skipped[$day] ?? 0) + $this->days[$day]['conversions'];
    }

    /** Notes a day whose reports count its added conversions also after the undo. */
    public function keep(string $day): void
    {
        unset($this->skipped[$day]);
        $this->kept[$day] = $this->days[$day]['conversions'];
    }

    /**
     * Keeps the first examples, the search begins with the latest visits.
     */
    public function addExample(int $idVisit, int $idLinkVa, float $revenue): void
    {
        if (count($this->examples) < self::EXAMPLES) {
            $this->examples[] = ['idvisit' => $idVisit, 'idlink_va' => $idLinkVa, 'revenue' => $revenue];
        }
    }

    /** @return string[] days with conversions, in order */
    public function days(): array
    {
        $days = array_keys($this->days);
        sort($days);
        return $days;
    }

    public function total(string $field): float
    {
        return round(array_sum(array_column($this->days, $field)), 2);
    }

    public function toArray(): array
    {
        ksort($this->days);
        ksort($this->skipped);
        return ['days' => $this->days, 'skipped' => $this->skipped, 'kept' => $this->kept, 'examples' => $this->examples];
    }

    public static function fromArray(array $data): self
    {
        $self = new self();
        $self->days = $data['days'] ?? [];
        $self->skipped = $data['skipped'] ?? [];
        $self->kept = $data['kept'] ?? [];
        $self->examples = $data['examples'] ?? [];
        return $self;
    }
}
