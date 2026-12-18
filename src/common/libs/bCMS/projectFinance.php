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
   * A free text line's prices (fork): "price" is the unit price x the quantity, "discountPrice" that less the
   * discount, each rounded to the currency's smallest unit (half away from zero). The quantity and discount are
   * exact decimals (2 places), so data.php, the finance cache and the migration's rollback all agree.
   */
  public static function freeLineTotals($line, $currencyCode)
  {
    $price = (new Money((int) $line['projectsFreeLines_unitPrice'], new Currency($currencyCode)))->multiply(number_format((float) $line['projectsFreeLines_quantity'], 2, '.', ''));
    $discountHundredths = (int) round(((float) $line['projectsFreeLines_discount']) * 100);
    $discountPrice = $discountHundredths > 0 ? $price->multiply(number_format((10000 - $discountHundredths) / 10000, 4, '.', '')) : $price;
    return ["price" => $price, "discountPrice" => $discountPrice];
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
      + (int) $cache['projectsFinanceCache_staffTotal'] + (int) $cache['projectsFinanceCache_externalHiresTotal'] + (int) $cache['projectsFinanceCache_transportTotal'];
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
   * on, each with "contribution" (minor units). @return ["jobs" => [...], "total" => int]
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
    $jobs = $DBLIB->get("projects", null, ["projects.projects_id", "projects.projects_number", "projects.projects_name", "projects.projects_dates_deliver_start", "projects.projects_dates_deliver_end", "projectsStatuses.projectsStatuses_name"]);
    $total = 0;
    foreach ($jobs as $index => $job) {
      $jobs[$index]['contribution'] = self::subJobContribution(self::latestCache($job['projects_id']));
      $total += $jobs[$index]['contribution'];
    }
    return ["jobs" => $jobs, "total" => $total];
  }
  /**
   * Brings a job's "Jobs" total in its latest finance cache row up to date with its sub-jobs (fork), moving its grand
   * total by the same amount. Called whenever a sub-job's totals or the set of sub-jobs may have changed.
   */
  public static function refreshSubJobsTotal($parentId)
  {
    global $DBLIB;
    if (!$parentId) return true;
    $cache = self::latestCache($parentId);
    if (!$cache) return true; // Worked out when the job is first opened
    $difference = self::subJobs($parentId)['total'] - (int) $cache['projectsFinanceCache_subJobsTotal'];
    if ($difference === 0) return true;
    $DBLIB->where("projectsFinanceCache_id", $cache['projectsFinanceCache_id']);
    return $DBLIB->update("projectsFinanceCache", ["projectsFinanceCache_subJobsTotal" => $DBLIB->inc($difference), "projectsFinanceCache_grandTotal" => $DBLIB->inc($difference)]);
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
   * A crew resource's price (fork): its day rate x the number of people x the days it spans. Only a booking with a
   * role and a day rate costs anything, and not when it's cancelled or deleted. The migration's rollback works
   * this out the same way in SQL.
   */
  public static function crewResourcePrice($resource, $currencyCode)
  {
    $zero = new Money(0, new Currency($currencyCode));
    if (!$resource or empty($resource['crewRoles_id']) or $resource['projectsResources_dayRate'] === null) return $zero;
    if (($resource['projectsResources_status'] ?? '') === 'cancelled' or !empty($resource['projectsResources_deleted'])) return $zero;
    $units = max(1, (int) $resource['projectsResources_quantity']) * self::resourceDays($resource['projectsResources_start'], $resource['projectsResources_end']);
    return (new Money((int) $resource['projectsResources_dayRate'], new Currency($currencyCode)))->multiply($units);
  }
  /**
   * Totals of some assets of one type (fork, as api/projects/data.php works them out per type): status (the
   * shared one, or false when they differ), price, discounted price, mass, count, how many are picked.
   */
  public static function typeTotals($assets, $currencyCode)
  {
    $totals = ["status" => null, "discountPrice" => new Money(0, new Currency($currencyCode)), "price" => new Money(0, new Currency($currencyCode)), "mass" => 0.0];
    foreach ($assets as $asset) {
      if ($totals['status'] === null) $totals['status'] = $asset['assetsAssignmentsStatus_name'];
      elseif ($totals['status'] != $asset['assetsAssignmentsStatus_name']) $totals['status'] = false;
      $totals['discountPrice'] = $totals['discountPrice']->add($asset['discountPrice']);
      $totals['price'] = $totals['price']->add($asset['price']);
      $totals['mass'] += ($asset['assets_mass'] == null ? $asset['assetTypes_mass'] : $asset['assets_mass']);
    }
    $totals['quantityBooking'] = (isset($assets[0]) and $assets[0]['assetTypes_quantityBooking'] == 1);
    $totals['count'] = count($assets);
    $totals['picked'] = count(array_filter($assets, fn($asset) => $asset['assetsAssignments_bound'] == 1));
    return $totals;
  }
  /**
   * A project's material list in sections (fork): the assets and free text lines in no group first, then each
   * booking group in its order (also when empty). Each section has its asset types (keyed "s<section>t<type>",
   * each with only that section's assets and their totals), its free text lines, and totals over both.
   *
   * @param array $types this business's assets by type, as api/projects/data.php builds assetsAssigned
   */
  public static function bookingSections($types, $groups, $freeLines, $currencyCode)
  {
    $zero = new Money(0, new Currency($currencyCode));
    $sections = [0 => ["key" => "s0", "group" => null, "types" => [], "freeLines" => []]];
    foreach ($groups as $group) $sections[(int) $group['projectsBookingGroups_id']] = ["key" => "s" . (int) $group['projectsBookingGroups_id'], "group" => $group, "types" => [], "freeLines" => []];
    foreach ($types as $typeId => $type) {
      foreach ($type['assets'] as $asset) {
        $section = isset($sections[(int) ($asset['projectsBookingGroups_id'] ?? 0)]) ? (int) $asset['projectsBookingGroups_id'] : 0;
        $key = $sections[$section]['key'] . "t" . $typeId;
        $sections[$section]['types'][$key]['assets'][] = $asset;
      }
    }
    foreach ($freeLines as $line) {
      $section = isset($sections[(int) ($line['projectsBookingGroups_id'] ?? 0)]) ? (int) $line['projectsBookingGroups_id'] : 0;
      $sections[$section]['freeLines'][] = $line;
    }
    foreach ($sections as $id => $section) {
      $totals = ["price" => $zero, "discountPrice" => $zero, "mass" => 0.0, "assets" => 0, "freeLines" => count($section['freeLines'])];
      $sections[$id]['categories'] = [];
      foreach ($section['types'] as $key => $type) {
        $sections[$id]['types'][$key]['totals'] = self::typeTotals($type['assets'], $currencyCode);
        // Sums per category in this section, for its category headings
        $categoryId = $type['assets'][0]['assetCategories_id'];
        if (!isset($sections[$id]['categories'][$categoryId])) $sections[$id]['categories'][$categoryId] = ["count" => 0, "mass" => 0.0, "price" => $zero, "discountPrice" => $zero];
        $sections[$id]['categories'][$categoryId]['count'] += count($type['assets']);
        $sections[$id]['categories'][$categoryId]['mass'] += $sections[$id]['types'][$key]['totals']['mass'];
        $sections[$id]['categories'][$categoryId]['price'] = $sections[$id]['categories'][$categoryId]['price']->add($sections[$id]['types'][$key]['totals']['price']);
        $sections[$id]['categories'][$categoryId]['discountPrice'] = $sections[$id]['categories'][$categoryId]['discountPrice']->add($sections[$id]['types'][$key]['totals']['discountPrice']);
        $totals['price'] = $totals['price']->add($sections[$id]['types'][$key]['totals']['price']);
        $totals['discountPrice'] = $totals['discountPrice']->add($sections[$id]['types'][$key]['totals']['discountPrice']);
        $totals['mass'] += $sections[$id]['types'][$key]['totals']['mass'];
        $totals['assets'] += count($type['assets']);
      }
      foreach ($section['freeLines'] as $line) {
        $totals['price'] = $totals['price']->add($line['price']);
        $totals['discountPrice'] = $totals['discountPrice']->add($line['discountPrice']);
        $totals['mass'] += (float) $line['mass'];
      }
      $sections[$id]['totals'] = $totals;
    }
    return array_values($sections);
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
  /**
   * Updates a project's finance cache when an assignment moves from one asset to another of the same type.
   * Either asset can have its own rates, value and mass, so the old asset's are taken off and the new one's added.
   * @param int $projects_id The project the assignment belongs to
   * @param array $assignment assetsAssignments_customPrice and assetsAssignments_discount of the assignment
   * @param array $oldAsset assets_dayRate, assets_weekRate, assets_value and assets_mass of the asset it moves from
   * @param array $newAsset The same fields for the asset it moves to
   * @param array $assetType assetTypes_dayRate, assetTypes_weekRate, assetTypes_value and assetTypes_mass of their type
   * @return bool Whether the finance cache saved
   */
  public function swapAssignmentAsset($projects_id, $assignment, $oldAsset, $newAsset, $assetType)
  {
    global $AUTH;
    $currency = new Currency($AUTH->data['instance']['instances_config_currency']);
    $priceMaths = $this->durationMaths($projects_id);
    $projectFinanceCacher = new projectFinanceCacher($projects_id);
    foreach ([[$oldAsset, true], [$newAsset, false]] as [$asset, $subtract]) {
      $projectFinanceCacher->adjust('projectsFinanceCache_mass', ($asset['assets_mass'] !== null ? $asset['assets_mass'] : $assetType['assetTypes_mass']), $subtract);
      $projectFinanceCacher->adjust('projectsFinanceCache_value', new Money(($asset['assets_value'] !== null ? $asset['assets_value'] : $assetType['assetTypes_value']), $currency), $subtract);
      if ($assignment['assetsAssignments_customPrice'] == null) { // A custom price stays the same whichever asset it's for
        $price = new Money(null, $currency);
        $price = $price->add((new Money(($asset['assets_dayRate'] !== null ? $asset['assets_dayRate'] : $assetType['assetTypes_dayRate']), $currency))->multiply($priceMaths['days']));
        $price = $price->add((new Money(($asset['assets_weekRate'] !== null ? $asset['assets_weekRate'] : $assetType['assetTypes_weekRate']), $currency))->multiply($priceMaths['weeks']));
        $projectFinanceCacher->adjust('projectsFinanceCache_equipmentSubTotal', $price, $subtract);
        if ($assignment['assetsAssignments_discount'] > 0) $projectFinanceCacher->adjust('projectsFinanceCache_equiptmentDiscounts', $price->subtract($price->multiply(1 - ($assignment['assetsAssignments_discount'] / 100))), $subtract);
      }
    }
    return $projectFinanceCacher->save();
  }
}
class projectFinanceCacher
{
  //This class assumes that the projectid has been validated as within the instance
  private $data, $projectid;
  private $changesMade = false;
  public function __construct($projectid)
  {
    global $AUTH;
    //Reset the data
    $this->projectid = $projectid;
    $this->data = [
      "projectsFinanceCache_equipmentSubTotal" => new Money(null, new Currency($AUTH->data['instance']['instances_config_currency'])),
      "projectsFinanceCache_equiptmentDiscounts" => new Money(null, new Currency($AUTH->data['instance']['instances_config_currency'])),
      "projectsFinanceCache_salesTotal" => new Money(null, new Currency($AUTH->data['instance']['instances_config_currency'])),
      "projectsFinanceCache_staffTotal" => new Money(null, new Currency($AUTH->data['instance']['instances_config_currency'])),
      "projectsFinanceCache_externalHiresTotal" => new Money(null, new Currency($AUTH->data['instance']['instances_config_currency'])),
      "projectsFinanceCache_transportTotal" => new Money(null, new Currency($AUTH->data['instance']['instances_config_currency'])),
      "projectsFinanceCache_paymentsReceived" => new Money(null, new Currency($AUTH->data['instance']['instances_config_currency'])),
      "projectsFinanceCache_value" => new Money(null, new Currency($AUTH->data['instance']['instances_config_currency'])),
      "projectsFinanceCache_mass" => 0.0
    ];
  }
  public function save()
  {
    //Process the changes at the end of the script
    global $DBLIB;
    if ($this->changesMade) {
      $dataToUpload = [];
      foreach ($this->data as $key => $value) {
        //Put it into a format for mysql
        if ($key != 'projectsFinanceCache_mass') $value = $value->getAmount();
        if ($value != 0) $dataToUpload[$key] = $DBLIB->inc($value);
      }
      $dataToUpload['projectsFinanceCache_timestampUpdated'] = date("Y-m-d H:i:s");
      $dataToUpload['projectsFinanceCache_equiptmentTotal'] = $DBLIB->inc($this->data["projectsFinanceCache_equipmentSubTotal"]->subtract($this->data['projectsFinanceCache_equiptmentDiscounts'])->getAmount());
      $dataToUpload['projectsFinanceCache_grandTotal'] = $DBLIB->inc((($this->data["projectsFinanceCache_equipmentSubTotal"]->subtract($this->data['projectsFinanceCache_equiptmentDiscounts']))->add($this->data['projectsFinanceCache_salesTotal'], $this->data['projectsFinanceCache_staffTotal'], $this->data["projectsFinanceCache_externalHiresTotal"], $this->data["projectsFinanceCache_transportTotal"])->subtract($this->data['projectsFinanceCache_paymentsReceived']))->getAmount());
      $DBLIB->where("projects_id", $this->projectid);
      $DBLIB->orderBy("projectsFinanceCache_timestamp", "DESC");
      $DBLIB->orderBy("projectsFinanceCache_id", "DESC");
      $saved = $DBLIB->update("projectsFinanceCache", $dataToUpload, 1); //Update the most recent cache datapoint
      // A sub-job's totals are part of its parent's (fork)
      if ($saved) $saved = projectFinance::refreshSubJobsTotal(projectFinance::parentOf($this->projectid));
      return $saved;
    } else return true;
  }
  public function adjust($key, $value, $subtract = false)
  {
    if ($key == 'projectsFinanceCache_mass' and ($value !== 0 or $value !== null)) {
      $this->changesMade = true;
      if ($subtract) $value = -1 * $value;
      $this->data[$key] += $value;
    } else {
      $this->changesMade = true;
      //Ensure value is a Money object
      if (!($value instanceof Money)) {
        global $AUTH;
        $value = new Money($value, new Currency($AUTH->data['instance']['instances_config_currency']));
      }
      if ($subtract) {
        $this->data[$key] = $this->data[$key]->subtract($value);
      } else {
        $this->data[$key] = $this->data[$key]->add($value);
      }
    }
  }
  public function adjustPayment($paymentType, $value, $subtract = false)
  {
    switch ($paymentType) {
      case 1:
        $key = 'projectsFinanceCache_paymentsReceived';
        break;
      case 2:
        $key = 'projectsFinanceCache_salesTotal';
        break;
      case 3:
        $key = 'projectsFinanceCache_externalHiresTotal';
        break;
      case 4:
        $key = 'projectsFinanceCache_staffTotal';
        break;
      case 5: // Transport (fork)
        $key = 'projectsFinanceCache_transportTotal';
        break;
      default:
        return false;
    }
    return $this->adjust($key, $value, $subtract);
  }
}
