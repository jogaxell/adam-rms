<?php
require_once __DIR__ . '/configStructureArray.php';

class ConfigValueNotSet extends Exception
{
}

class Config
{
  protected MysqliDb $DBLIB;
  public array $CONFIG_STRUCTURE;
  public array $CONFIG_MISSING_VALUES;
  protected array $DBCACHE;
  protected array $GETCACHE = []; // Values get() has already worked out during this request that aren't in DBCACHE (those not in the database, which come from the environment or a default)
  public function __construct()
  {
    global $DBLIB, $configStructureArray;
    $this->DBLIB = $DBLIB;
    $this->CONFIG_STRUCTURE = $configStructureArray;
    $this->CONFIG_MISSING_VALUES = [];
    $this->_setupCache();
  }
  protected function _setupCache()
  {
    /**
     * Download all the config values that are not special requests, and cache them to improve performance by consolidating to one query
     */
    $this->DBCACHE = [];
    $this->GETCACHE = [];
    $downloadNow = [];
    foreach ($this->CONFIG_STRUCTURE as $key => $value) {
      if ($value['specialRequest'] === false) {
        $downloadNow[] = $key;
      }
    }
    $this->DBLIB->where("config_key", $downloadNow, "IN");
    try {
      $downloadNowResults = $this->DBLIB->get("config", null, ["config_key", "config_value"]);
    } catch (Exception $e) {
      // TODO use twig for this
      if (getenv('DEV_MODE') == "true") {
          echo "Could not connect to database: " . $e->getMessage() . "\n\n\nPlease doulbe check you have setup environment variables correctly for the database connection.";
          exit;
      } else {
          echo "Could not connect to database";
          exit;
      }
    }
    foreach ($downloadNowResults as $key => $value) {
      $this->DBCACHE[$value['config_key']] = $value['config_value'];
    }
    foreach ($downloadNow as $value) {
      if (!isset($this->DBCACHE[$value])) {
        try {
          $this->DBCACHE[$value] = $this->_checkDefaults($value);
        } catch (ConfigValueNotSet) {
          $this->CONFIG_MISSING_VALUES[] = $value;
        }
      }
    }
    // An environment variable beats the database (v2), so a docker compose file can ship a set-up server
    foreach ($downloadNow as $key) {
      $fromEnvironment = $this->environmentValue($key);
      if ($fromEnvironment !== null) {
        $this->DBCACHE[$key] = $fromEnvironment;
        $this->CONFIG_MISSING_VALUES = array_values(array_diff($this->CONFIG_MISSING_VALUES, [$key]));
      }
    }
    $this->DBCACHE['DEV'] = (getenv('DEV_MODE') == "true" ? true : false); //This is a bit of a special case, as it will always pull from ENV
  }

  /**
   * The environment variables a setting can be set by (v2): CONFIG_<KEY> for every setting, and the older name some
   * settings had before. The first one set wins.
   */
  public function environmentNames(string $key): array
  {
    $names = ["CONFIG_" . $key];
    $legacy = $this->CONFIG_STRUCTURE[$key]['envFallback'] ?? false;
    if (is_string($legacy) and $legacy !== '' and !in_array($legacy, $names, true)) $names[] = $legacy;
    return $names;
  }

  /** The environment variable that sets this setting right now, or null when it comes from the database or a default */
  public function lockedBy(string $key): ?string
  {
    foreach ($this->environmentNames($key) as $name) {
      if ($this->usableEnvironmentValue($key, getenv($name)) !== null) return $name;
    }
    return null;
  }

  /** The setting's value from the environment, or null */
  protected function environmentValue(string $key): ?string
  {
    foreach ($this->environmentNames($key) as $name) {
      $value = $this->usableEnvironmentValue($key, getenv($name));
      if ($value !== null) return $value;
    }
    return null;
  }

  /** An environment value checked like the settings form would check it; one that doesn't fit is ignored (and logged) */
  protected function usableEnvironmentValue(string $key, $value): ?string
  {
    if ($value === false or $value === null or $value === '') return null;
    $form = $this->CONFIG_STRUCTURE[$key]['form'];
    // true/false, yes/no and 1/0 for the many Enabled/Disabled settings
    if ($form['type'] === 'select' and isset($form['options']) and in_array("Enabled", $form['options'], true) and in_array("Disabled", $form['options'], true)) {
      $lower = strtolower(trim($value));
      if (in_array($lower, ["true", "yes", "1", "on", "enabled"], true)) $value = "Enabled";
      elseif (in_array($lower, ["false", "no", "0", "off", "disabled"], true)) $value = "Disabled";
    }
    if (strlen($value) < $form['minlength'] or strlen($value) > $form['maxlength']) {
      error_log("AdamRMS - the environment value for " . $key . " has the wrong length and is ignored");
      return null;
    }
    if ($form['type'] === 'select' and isset($form['verifyMatch'])) {
      $check = $form['verifyMatch']($value, $form['options'] ?? []);
      if (!$check['valid']) {
        error_log("AdamRMS - the environment value for " . $key . " isn't one of its options and is ignored");
        return null;
      }
      $value = (string) $check['value'];
    }
    return $value;
  }
  public function getConfigArray()
  {
    return $this->DBCACHE;
  }
  public function get($key)
  {
    if (isset($this->DBCACHE[$key])) return $this->DBCACHE[$key];
    if (array_key_exists($key, $this->GETCACHE)) return $this->GETCACHE[$key];
    if (!isset($this->CONFIG_STRUCTURE[$key])) throw new Exception("Unknown config key presented");
    $fromEnvironment = $this->environmentValue($key);
    if ($fromEnvironment !== null) return $this->GETCACHE[$key] = $fromEnvironment;

    $this->DBLIB->where("config_key", $key);
    $value = $this->DBLIB->getValue("config", "config_value");
    if ($value === false or $value === null) {
      try {
        $value = $this->_checkDefaults($key);
      } catch (ConfigValueNotSet) {
        $value = false;
      }
      $this->GETCACHE[$key] = $value;
      return $value;
    } else {
      $this->DBCACHE[$key] = $value;
      return $value;
    }
  }

  protected function _checkDefaults($key)
  {
    $fromEnvironment = $this->environmentValue($key);
    if ($fromEnvironment !== null) return $fromEnvironment;
    else if ($this->CONFIG_STRUCTURE[$key]['default'] !== false) return $this->CONFIG_STRUCTURE[$key]['default'];
    else throw new ConfigValueNotSet("No value set for required config key $key");
  }

  public function formArrayBuild()
  {
    $formArray = [];
    foreach ($this->CONFIG_STRUCTURE as $key => $value) {
      $formArray[$key] = [
        "form" => $value['form'],
      ];
      $formArray[$key]['form']['default'] = $value['form']['default']();
      // Set by an environment variable: shown, but can't be changed here (v2)
      $formArray[$key]['locked'] = $this->lockedBy($key);
      $formArray[$key]['environmentNames'] = $this->environmentNames($key);
      try {
        $formArray[$key]['value'] = $this->get($key);
      } catch (ConfigValueNotSet) {
        $formArray[$key]['value'] = null;
      }
    }
    return $formArray;
  }
  /** Checks and saves a submitted settings form. $only limits it to the settings on that page (v2) */
  public function formArrayProcess($formInput, ?array $only = null)
  {
    $changesToMake = [];
    $errors = [];
    foreach ($this->CONFIG_STRUCTURE as $key => $value) {
      if ($only !== null and !in_array($key, $only, true)) continue; // Not on this page
      if ($this->lockedBy($key) !== null) continue; // The environment decides
      if (!empty($value['form']['hidden'])) continue; // Not on any form, so can't be set from one
      if (isset($formInput[$key])) {
        try {
          $currentValue = $this->get($key);
        } catch (ConfigValueNotSet) {
          $currentValue = null;
        }
        if ($value['form']['type'] === 'secret' and $currentValue !== null and $currentValue !== false and strlen($formInput[$key]) < 1) {
          continue;
        }
        if ($formInput[$key] !== $currentValue) {
          unset($matchVerify);
          if ($value['form']['required'] || strlen($formInput[$key]) > 0) {
            // Only run validation if this is a required field
            if (strlen($formInput[$key]) < $value['form']['minlength']) {
              $errors[$key] = "Value too short";
              continue;
            } else if (strlen($formInput[$key]) > $value['form']['maxlength']) {
              $errors[$key] = "Value too long";
              continue;
            }
            $matchVerify = $value['form']['verifyMatch']($formInput[$key], $value['form']['options']);
            if (!$matchVerify['valid']) {
              $errors[$key] = $matchVerify['error'];
              continue;
            }
          }
          if (isset($matchVerify)) $changesToMake[] = ["config_key" => $key, "config_value" => $matchVerify['value']];
          else $changesToMake[] = ["config_key" => $key, "config_value" => $formInput[$key]];
        }
      } else if ($value['form']['required']) {
        $errors[$key] = "Value required";
      }
    }
    if (count($errors) > 0) return $errors;
    foreach ($changesToMake as $key => $value) {
      $update = $this->DBLIB->replace("config", $value);
      if (!$update) throw new Exception("Failed to update config value in database");
    }
    $this->_setupCache();
    return true;
  }
}
