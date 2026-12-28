<?php

use Money\Money;
use Money\Currency;

class projectFinance
{
  /**
   * What a payments row adds up to: amount x quantity, or for a transport line (type 5, fork) the price per km
   * (payments_amount) x the km driven, rounded to the currency's smallest unit. Everything that totals or caches
   * payments uses this, so data.php and projectsFinanceCache always agree.
   */
  public static function paymentTotal($payment, $currencyCode)
  {
    $amount = new Money($payment['payments_amount'], new Currency($currencyCode));
    if ($payment['payments_type'] == 5) return $amount->multiply(number_format((float) ($payment['payments_distanceKm'] ?? 0), 1, '.', ''));
    return $amount->multiply($payment['payments_quantity']);
  }
  /**
   * What a job adds to its parent's "Jobs" (fork): from its latest finance cache row, the equipment total after
   * discounts plus sales, staff, additional hires and transport - before payments received, and without its own
   * sub-jobs. The migration works this out the same way in SQL.
   */
  public static function subJobContribution($cache)
  {
    if (!$cache) return 0;
    return (int) $cache['projectsFinanceCache_equipmentSubTotal'] - (int) $cache['projectsFinanceCache_equiptmentDiscounts'] + (int) $cache['projectsFinanceCache_salesTotal']
      + (int) $cache['projectsFinanceCache_staffTotal'] + (int) $cache['projectsFinanceCache_externalHiresTotal'] + (int) $cache['projectsFinanceCache_transportTotal']
      + (int) ($cache['projectsFinanceCache_servicesTotal'] ?? 0);
  }
  /** A job's latest finance cache row (fork), or null */
  public static function latestCache($projectId)
  {
    global $DBLIB;
    $DBLIB->where("projects_id", $projectId);
    $DBLIB->orderBy("projectsFinanceCache_timestamp", "DESC");
    $DBLIB->orderBy("projectsFinanceCache_id", "DESC");
    return $DBLIB->getOne("projectsFinanceCache");
  }
  /**
   * A job's sub-jobs with what each adds to its finances (fork): those not deleted whose type has finance switched
   * on, in the order they start, each with "contribution" (its total), "paid" (payments recorded on it) and
   * "viaParent" (what it was paid through the main job, see allocation()), in minor units. They count towards the
   * main job: its outstanding amount is what they have left to pay, on top of its own.
   * @return array{jobs: array, total: int, paid: int, viaParent: int}
   */
  public static function subJobs($parentId)
  {
    global $DBLIB;
    $DBLIB->where("projects.projects_parent_project_id", $parentId);
    $DBLIB->where("projects.projects_deleted", 0);
    $DBLIB->where("projectsTypes.projectsTypes_config_finance", 1);
    $DBLIB->join("projectsTypes", "projects.projectsTypes_id=projectsTypes.projectsTypes_id", "LEFT");
    $DBLIB->join("projectsStatuses", "projects.projectsStatuses_id=projectsStatuses.projectsStatuses_id", "LEFT");
    $DBLIB->orderBy("projects.projects_dates_deliver_start", "ASC");
    $DBLIB->orderBy("projects.projects_id", "ASC");
    $jobs = $DBLIB->get("projects", null, ["projects.projects_id", "projects.projects_number", "projects.projects_name", "projects.projects_dates_deliver_start", "projects.projects_dates_deliver_end", "projectsStatuses.projectsStatuses_name", "projectsStatuses.projectsStatuses_foregroundColour", "projectsStatuses.projectsStatuses_backgroundColour"]);
    $sums = ["total" => 0, "paid" => 0, "viaParent" => 0];
    foreach ($jobs as $index => $job) {
      $cache = self::latestCache($job['projects_id']);
      $jobs[$index]['contribution'] = self::subJobContribution($cache);
      $jobs[$index]['paid'] = $cache ? (int) $cache['projectsFinanceCache_paymentsReceived'] : 0;
      $jobs[$index]['viaParent'] = $cache ? max(0, (int) $cache['projectsFinanceCache_allocated']) : 0;
      $sums['total'] += $jobs[$index]['contribution'];
      $sums['paid'] += $jobs[$index]['paid'];
      $sums['viaParent'] += $jobs[$index]['viaParent'];
    }
    return ["jobs" => $jobs] + $sums;
  }
  /**
   * What of a main job's payments counts as paid on its sub-jobs: whatever is left after its own total, given to the
   * sub-jobs in the order they start (oldest first), each up to what it has outstanding - so they are settled one
   * after the other rather than all being left partly paid.
   * @param array $subJobs subJobs()['jobs']
   * @return array<int, int> sub-job id => minor units, only those that get something
   */
  public static function allocation(int $ownTotal, int $received, array $subJobs): array
  {
    $surplus = $received - max(0, $ownTotal);
    $allocation = [];
    foreach ($subJobs as $job) {
      $take = min($surplus, $job['contribution'] - $job['paid']);
      if ($take <= 0) continue;
      $allocation[(int) $job['projects_id']] = $take;
      $surplus -= $take;
    }
    return $allocation;
  }
  /**
   * Brings a main job and its sub-jobs up to date with each other (fork): how much of the main job's payments goes to
   * which sub-job (projectsFinanceCache_allocated), and what the sub-jobs then have left to pay
   * (projectsFinanceCache_subJobsTotal), with each grand total. Called whenever a job's totals or the set of sub-jobs
   * may have changed; given a sub-job it does its main job.
   */
  public static function refreshSubJobsTotal($jobId)
  {
    global $DBLIB;
    if (!$jobId) return true;
    $jobId = self::parentOf($jobId) ?: $jobId;
    $cache = self::latestCache($jobId);
    if (!$cache) return true; // Worked out when the job is first opened
    $allocation = self::allocation(self::subJobContribution($cache), (int) $cache['projectsFinanceCache_paymentsReceived'], self::subJobs($jobId)['jobs']);
    // All of them, so one that has left the sum (deleted, a type without finance) keeps nothing
    $DBLIB->where("projects_parent_project_id", $jobId);
    foreach (array_column($DBLIB->get("projects", null, ["projects_id"]), 'projects_id') as $subId) {
      $row = self::latestCache($subId);
      if ($row and !self::saveAllocation($row, $allocation[$subId] ?? 0, (int) $row['projectsFinanceCache_subJobsTotal'])) return false;
    }
    $subJobs = self::subJobs($jobId);
    return self::saveAllocation($cache, -array_sum($allocation), $subJobs['total'] - $subJobs['paid'] - $subJobs['viaParent']);
  }
  private static function saveAllocation(array $cache, int $allocated, int $subJobsTotal)
  {
    global $DBLIB;
    if ($allocated === (int) $cache['projectsFinanceCache_allocated'] and $subJobsTotal === (int) $cache['projectsFinanceCache_subJobsTotal']) return true;
    $DBLIB->where("projectsFinanceCache_id", $cache['projectsFinanceCache_id']);
    return $DBLIB->update("projectsFinanceCache", [
      "projectsFinanceCache_allocated" => $allocated,
      "projectsFinanceCache_subJobsTotal" => $subJobsTotal,
      "projectsFinanceCache_grandTotal" => self::subJobContribution($cache) + $subJobsTotal - (int) $cache['projectsFinanceCache_paymentsReceived'] - $allocated,
    ]);
  }
  /** The parent of a job (fork), or null */
  public static function parentOf($projectId)
  {
    global $DBLIB;
    $DBLIB->where("projects_id", $projectId);
    return $DBLIB->getValue("projects", "projects_parent_project_id") ?: null;
  }
  /**
   * The calendar days a resource spans (fork): from its start's day to its end's day, both counted. One ending at
   * midnight doesn't count the day it ends on (a shift 08:00 - 00:00 is one day).
   */
  public static function resourceDays($start, $end)
  {
    $first = new DateTime(date("Y-m-d", strtotime($start)));
    $last = new DateTime(date("Y-m-d", strtotime($end) - 1));
    return max(1, (int) $first->diff($last)->format('%r%a') + 1);
  }
  /**
   * The calendar days (Y-m-d) covered by any of these times (v2), each once: a booking for several periods is charged
   * for the days it is there on, not for the gaps between them
   * @param array $times [["start" => ..., "end" => ...], ...]
   */
  public static function coveredDays(array $times)
  {
    $days = [];
    foreach ($times as $time) {
      $day = new DateTime(date("Y-m-d", strtotime($time['start'])));
      for ($i = self::resourceDays($time['start'], $time['end']); $i > 0; $i--) {
        $days[$day->format("Y-m-d")] = true;
        $day->modify("+1 day");
      }
    }
    ksort($days);
    return array_keys($days);
  }
  /**
   * The stretches of days a booking is there (v2), so three days within a month aren't written as the whole month
   * @return array [[first day, last day], ...]
   */
  public static function dayRanges($booking)
  {
    require_once __DIR__ . '/../Booking/ResourcePeriods.php';
    $ranges = [];
    foreach (self::coveredDays(ResourcePeriods::times($booking)) as $day) {
      $last = count($ranges) - 1;
      if ($last >= 0 and date("Y-m-d", strtotime($ranges[$last][1] . " +1 day")) === $day) $ranges[$last][1] = $day;
      else $ranges[] = [$day, $day];
    }
    return $ranges;
  }
  /** The days a booking is charged for (v2): see coveredDays() and ResourcePeriods::times() */
  public static function bookingDays($booking)
  {
    require_once __DIR__ . '/../Booking/ResourcePeriods.php';
    return count(self::coveredDays(ResourcePeriods::times($booking)));
  }
  /**
   * A crew resource's price (fork): its day rate x the number of people x the days it covers. Only a booking with a
   * role and a day rate costs anything, and not when it's cancelled or deleted. The migration's rollback works
   * this out the same way in SQL.
   */
  public static function crewResourcePrice($resource, $currencyCode)
  {
    $zero = new Money(0, new Currency($currencyCode));
    if (!$resource or empty($resource['crewRoles_id']) or $resource['projectsResources_dayRate'] === null) return $zero;
    if (($resource['projectsResources_status'] ?? '') === 'cancelled' or !empty($resource['projectsResources_deleted'])) return $zero;
    $units = max(1, (int) $resource['projectsResources_quantity']) * self::bookingDays($resource);
    return (new Money((int) $resource['projectsResources_dayRate'], new Currency($currencyCode)))->multiply($units);
  }
  /** The ways a resource other than crew can be priced (v2), and what each is called */
  const PRICE_METHODS = ["none" => "No price", "flat" => "Flat amount", "hour" => "Per hour", "day" => "Per day", "km" => "Per km"];
  /**
   * What a resource booking costs the client: crew by its day rate (crewResourcePrice), anything else by its price
   * method and rate - once (flat), per hour or per day it is there, or per km. Nothing when cancelled or deleted.
   */
  public static function resourcePrice($resource, $currencyCode)
  {
    if (!empty($resource['crewRoles_id'])) return self::crewResourcePrice($resource, $currencyCode);
    $zero = new Money(0, new Currency($currencyCode));
    if (($resource['projectsResources_status'] ?? '') === 'cancelled' or !empty($resource['projectsResources_deleted'])) return $zero;
    $rate = $resource['projectsResources_rate'] ?? null;
    if ($rate === null) return $zero;
    $units = self::resourceUnits($resource);
    return $units === null ? $zero : (new Money((int) $rate, new Currency($currencyCode)))->multiply($units);
  }
  /** How many of its rate a priced booking is charged (v2): 1, the hours, the days or the km; null without a price */
  public static function resourceUnits($resource)
  {
    require_once __DIR__ . '/../Booking/ResourcePeriods.php';
    switch ($resource['projectsResources_priceMethod'] ?? null) {
      case 'flat':
        return "1";
      case 'hour':
        $seconds = 0;
        foreach (ResourcePeriods::times($resource) as $time) $seconds += max(0, strtotime($time['end']) - strtotime($time['start']));
        return number_format($seconds / 3600, 2, '.', '');
      case 'day':
        return (string) self::bookingDays($resource);
      case 'km':
        return number_format((float) ($resource['projectsResources_km'] ?? 0), 1, '.', '');
    }
    return null;
  }
  /**
   * Parses a business's instances_dayRateMultipliers JSON into a list of ["from" => int, "to" => int, "multiplier" => numeric string]
   * Anything malformed is dropped, so a bad value can only ever fall back to charging one day rate per day
   */
  public static function parseDayRateMultipliers($json)
  {
    if ($json === null or $json === '') return [];
    $rules = json_decode($json, true);
    if (!is_array($rules)) return [];
    $parsed = [];
    foreach ($rules as $rule) {
      if (!is_array($rule) or !isset($rule['from'], $rule['to'], $rule['multiplier'])) continue;
      if (!is_numeric($rule['from']) or !is_numeric($rule['to']) or !is_numeric($rule['multiplier'])) continue;
      $parsed[] = ["from" => intval($rule['from']), "to" => intval($rule['to']), "multiplier" => (string) $rule['multiplier']];
    }
    return $parsed;
  }
  /**
   * The number of day rates to charge for $days days, from a business's multipliers (or null if none applies)
   */
  public static function dayRateMultiplierFor($days, $rules)
  {
    foreach ($rules as $rule) {
      if ($days >= $rule['from'] and $days <= $rule['to']) return $rule['multiplier'];
    }
    return null;
  }
  private function instanceDayRateMultipliers($instances_id)
  {
    global $DBLIB;
    if ($instances_id === null) return [];
    $DBLIB->where("instances_id", $instances_id);
    $instance = $DBLIB->getone("instances", ["instances_dayRateMultipliers"]);
    if (!$instance) return [];
    return self::parseDayRateMultipliers($instance['instances_dayRateMultipliers']);
  }
  /**
   * If a day rate multiplier in $rules covers the number of days being charged, "days" becomes the number of day rates to
   * charge for them (which may not be a whole number), and "durationDays" keeps the number of days it was worked out from
   */
  private function applyDayRateMultiplier($maths, $rules)
  {
    $multiplier = self::dayRateMultiplierFor($maths['days'], $rules);
    if ($multiplier === null) return $maths;
    return array_merge($maths, ["days" => $multiplier, "durationDays" => $maths['days'], "dayRateMultiplier" => $multiplier]);
  }
  /**
   * $instances_id is the business the project belongs to, whose day rate multipliers apply - or pass them as $rules if they're already loaded
   */
  public function durationMathsByDates($start, $end, $instances_id = null, $rules = null)
  {
    $start = strtotime(date("d F Y 00:00:00", strtotime($start)));
    $end = strtotime(date("d F Y 23:59:59", strtotime($end)));
    $diff = ceil(($end - $start) / 86400);
    if ($diff < 1) $diff = 1;
    return $this->applyDayRateMultiplier(["days" => $diff, "weeks" => 0, "calendarDays" => $diff], $rules ?? $this->instanceDayRateMultipliers($instances_id));
  }
  /**
   * A custom duration: $days are the days the equipment is used for, so they go through the multipliers too, and weeks are charged a week rate each
   */
  public function durationMathsByCustom($days, $weeks, $calendarDays, $instances_id, $rules = null)
  {
    return $this->applyDayRateMultiplier(["days" => $days, "weeks" => $weeks, "calendarDays" => $calendarDays], $rules ?? $this->instanceDayRateMultipliers($instances_id));
  }
  const DURATION_FIELDS = ["instances_id", "projects_dates_finances_days", "projects_dates_finances_weeks", "projects_dates_deliver_start", "projects_dates_deliver_end"];
  public function durationMaths($projects_id)
  {
    global $DBLIB;
    $DBLIB->where("projects_id", $projects_id);
    $project = $DBLIB->getone("projects", self::DURATION_FIELDS);
    if (!$project) return false;
    return $this->durationMathsForProject($project);
  }
  /**
   * $project is a projects row with the DURATION_FIELDS, and $rules its business's day rate multipliers if they're already loaded
   */
  public function durationMathsForProject($project, $rules = null)
  {
    $rules = $rules ?? $this->instanceDayRateMultipliers($project['instances_id']);
    if ($project['projects_dates_finances_days'] !== NULL and $project['projects_dates_finances_weeks'] !== NULL) {
      $rawDays = $this->durationMathsByDates($project['projects_dates_deliver_start'], $project['projects_dates_deliver_end'], null, []);
      return $this->durationMathsByCustom($project['projects_dates_finances_days'], $project['projects_dates_finances_weeks'], $rawDays['days'], null, $rules);
    } else {
      return $this->durationMathsByDates($project['projects_dates_deliver_start'], $project['projects_dates_deliver_end'], null, $rules);
    }
  }
}
