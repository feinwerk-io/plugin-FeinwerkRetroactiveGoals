<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Plugins\FeinwerkRetroactiveGoals\Matching;

/**
 * The part of a goal that decides which actions convert it and with what revenue.
 */
class GoalDefinition
{
    public const URL = 'url';
    public const TITLE = 'title';
    public const DOWNLOAD = 'file';
    public const OUTLINK = 'external_website';
    public const EVENT_CATEGORY = 'event_category';
    public const EVENT_ACTION = 'event_action';
    public const EVENT_NAME = 'event_name';
    /** the visit lasts longer than the pattern says, in minutes */
    public const VISIT_DURATION = 'visit_duration';

    public const REASON_MANUAL = 'manually';
    public const REASON_UNKNOWN = 'unknown';

    private const PATTERN_TYPES = ['contains', 'exact', 'regex'];

    /** @var string */
    public $name;
    /** @var string */
    public $attribute;
    /** @var string */
    public $pattern;
    /** @var string */
    public $patternType;
    /** @var bool */
    public $caseSensitive;
    /** @var bool */
    public $allowMultiple;
    /** @var float */
    public $revenue;
    /** @var bool */
    public $eventValueAsRevenue;

    /**
     * @param array $goal a goal as Goals.getGoal returns it
     */
    public static function fromMatomo(array $goal): self
    {
        $self = new self();
        $self->name = (string) ($goal['name'] ?? '');
        $self->attribute = (string) ($goal['match_attribute'] ?? '');
        $self->pattern = (string) ($goal['pattern'] ?? '');
        $self->patternType = (string) ($goal['pattern_type'] ?? '');
        $self->caseSensitive = !empty($goal['case_sensitive']);
        $self->allowMultiple = !empty($goal['allow_multiple']);
        $self->revenue = (float) ($goal['revenue'] ?? 0);
        $self->eventValueAsRevenue = !empty($goal['event_value_as_revenue']);
        return $self;
    }

    public static function fromJson(string $json): self
    {
        $goal = json_decode($json, true);
        return self::fromMatomo(is_array($goal) ? $goal : []);
    }

    public function toJson(): string
    {
        return (string) json_encode($this->toMatomo(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    }

    /**
     * The fields as Matomo names them, for its own matching code.
     */
    public function toMatomo(): array
    {
        return [
            'name' => $this->name,
            'match_attribute' => $this->attribute,
            'pattern' => $this->pattern,
            'pattern_type' => $this->patternType,
            'case_sensitive' => $this->caseSensitive ? 1 : 0,
            'allow_multiple' => $this->allowMultiple ? 1 : 0,
            'revenue' => $this->revenue,
            'event_value_as_revenue' => $this->eventValueAsRevenue ? 1 : 0,
        ];
    }

    public function isEvent(): bool
    {
        return in_array($this->attribute, [self::EVENT_CATEGORY, self::EVENT_ACTION, self::EVENT_NAME], true);
    }

    public function isVisitDuration(): bool
    {
        return $this->attribute === self::VISIT_DURATION;
    }

    /**
     * Why earlier visits cannot be searched for this goal (one of the REASON_ constants), or null if they can.
     */
    public function unsupportedReason(): ?string
    {
        if ($this->attribute === 'manually') {
            return self::REASON_MANUAL;
        }
        if ($this->isVisitDuration()) {
            return $this->patternType === 'greater_than' && is_numeric($this->pattern) ? null : self::REASON_UNKNOWN;
        }
        $known = $this->isEvent()
            || in_array($this->attribute, [self::URL, self::TITLE, self::DOWNLOAD, self::OUTLINK], true);

        return $known && in_array($this->patternType, self::PATTERN_TYPES, true) ? null : self::REASON_UNKNOWN;
    }

    /**
     * Whether both definitions find the same conversions with the same revenue (the name plays no part).
     */
    public function countsLike(self $other): bool
    {
        return array_diff_key($this->toMatomo(), ['name' => 1]) === array_diff_key($other->toMatomo(), ['name' => 1]);
    }
}
