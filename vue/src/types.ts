/*!
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

export interface GoalOption {
  idgoal: number;
  name: string;
  is_supported: boolean;
  reason: string | null;
}

export interface Period {
  start_date: string | null;
  end_date: string | null;
  max_days: number;
}

export interface Day {
  date: string;
  conversions: number;
  revenue: number;
}

export interface Example {
  idvisit: number;
  local_time: string;
  matched: string;
  revenue: number;
}

export interface RunOverview {
  idrun: number;
  idsite: number;
  idgoal: number;
  goal_name: string;
  start_date: string;
  end_date: string;
  status: string;
  is_working: boolean;
  visits_total: number;
  visits_checked: number;
  days_left: number | null;
  conversions: number;
  visits: number;
  newly_converted_visits: number;
  revenue: number;
  login: string;
  created_local_time: string;
  error: string | null;
  can_add: boolean;
  can_undo: boolean;
}

export interface DayWithout {
  date: string;
  conversions: number;
}

export interface Run extends RunOverview {
  days: Day[];
  skipped_days: DayWithout[];
  kept_days: DayWithout[];
  examples: Example[];
}
