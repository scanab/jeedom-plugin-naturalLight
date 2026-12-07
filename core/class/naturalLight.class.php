<?php
/* This file is part of Jeedom.
*
* Jeedom is free software: you can redistribute it and/or modify
* it under the terms of the GNU General Public License as published by
* the Free Software Foundation, either version 3 of the License, or
* (at your option) any later version.
*
* Jeedom is distributed in the hope that it will be useful,
* but WITHOUT ANY WARRANTY; without even the implied warranty of
* MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE. See the
* GNU General Public License for more details.
*
* You should have received a copy of the GNU General Public License
* along with Jeedom. If not, see <http://www.gnu.org/licenses/>.
*/

/* * ***************************Includes********************************* */
require_once __DIR__  . '/../../../../core/php/core.inc.php';
require_once dirname(__FILE__) . '/../../vendor/autoload.php';

// Polyfill for PHP 4 - PHP 7, safe to utilize with PHP 8
if (!function_exists('str_contains')) {
  function str_contains (string $haystack, string $needle)
  {
      return empty($needle) || strpos($haystack, $needle) !== false;
  }
}

class NaturalLightException extends Exception {}

class naturalLight extends eqLogic
{
  /*     * *************************Attributs****************************** */

  /*     * ***********************Methode static*************************** */

  /*
  * Fonction exécutée automatiquement toutes les minutes par Jeedom
  */
  public static function cron(): void {
    log::add(__CLASS__, 'info', '*** ' . __FUNCTION__ . ' ***');

    $eqLogics = eqLogic::byType(__CLASS__, true);
    $sunElevation = null;
    $temp_color = null;
    $sunCalculationAttempted = false;
    $needsSun = false;
    foreach ($eqLogics as $eqlogic) {
      if (!$eqlogic instanceof naturalLight || $eqlogic->getIsEnable() != 1) {
        continue;
      }
      $sunCommand = $eqlogic->getCmd(null, 'sun_elevation');
      if (
        ($eqlogic->getConfiguration('temperature_enable') &&
          (!$eqlogic->getConfiguration('temperature_auto_disable', 0) || !$eqlogic->isTemperatureAutoDisabled())) ||
        (is_object($sunCommand) && $sunCommand->getIsHistorized())
      ) {
        $needsSun = true;
        break;
      }
    }
    if ($needsSun) {
      $sunCalculationAttempted = true;
      try {
        $sunElevation = self::computeSunElevation();
        $temp_color = self::computeTempColorBySunElevation($sunElevation);
      } catch (Throwable $ex) {
        log::add(__CLASS__, 'error', 'Impossible de calculer la position du soleil : ' . $ex->getMessage());
      }
    }

    foreach ($eqLogics as $eqlogic) {
      if ($eqlogic->getIsEnable() == 1) {
        log::add(__CLASS__, 'info', ' > cron sur ' . $eqlogic->getHumanName());
        if ($eqlogic instanceof naturalLight) {
          $eqlogic->computeLamp($sunElevation, $temp_color, false, $sunCalculationAttempted);
        }
      }
    }
  }

  /**
   * Fonction appelée par Listener
   */
  public static function pullRefresh($_option): void {
    $eqLogic = self::byId($_option['id']);
    if (is_object($eqLogic) && $eqLogic instanceof naturalLight && $eqLogic->getIsEnable() == 1) {
      log::add(__CLASS__, 'info', ' > pullRefresh action sur : ' . $eqLogic->getHumanName());

      $lamp_state = $eqLogic->getLampState();
      if ($lamp_state) {
        $eqLogic->computeLamp();
      } else {
        $autoDisableBrightnessCmd = $eqLogic->getBrightnessAutoDisableCmd(false);
        if (is_object($autoDisableBrightnessCmd)) {
          $autoDisableBrightnessCmd->event(1);
        }
        $autoDisableTemperatureCmd = $eqLogic->getTemperatureAutoDisableCmd(false);
        if (is_object($autoDisableTemperatureCmd)) {
          $autoDisableTemperatureCmd->event(1);
        }
      }
    }
  }

  public static function enableBrightnessAuto($_option): void {
    $eqLogic = self::byId($_option['id']);
    if (is_object($eqLogic) && $eqLogic instanceof naturalLight && $eqLogic->getIsEnable() == 1 && $eqLogic->getLampState()) {
      if ($eqLogic->isBrightnessAutoDisabled()) {
        return;
      }
      log::add(__CLASS__, 'info', ' > enableBrightnessAuto action sur : ' . $eqLogic->getHumanName());

      $currentValue = $eqLogic->getBrightnessStateInfoCmd()->execCmd();
      $calculatedValue = $eqLogic->getNaturalLightCmd('brightness')->execCmd();
      log::add(__CLASS__, 'debug', '  currentValue=' . $currentValue . ' calculatedValue=' . $calculatedValue);
      if (!$eqLogic->valuesMatch($currentValue, $calculatedValue)) {
        $eqLogic->getBrightnessAutoDisableCmd()->event(0);
      }
    }
  }
  public static function enableTemperatureAuto($_option): void {
    $eqLogic = self::byId($_option['id']);
    if (is_object($eqLogic) && $eqLogic instanceof naturalLight && $eqLogic->getIsEnable() == 1 && $eqLogic->getLampState()) {
      if ($eqLogic->isTemperatureAutoDisabled()) {
        return;
      }
      log::add(__CLASS__, 'info', ' > enableTemperatureAuto action sur : ' . $eqLogic->getHumanName());

      $currentValue = $eqLogic->getTemperatureStateInfoCmd()->execCmd();
      $calculatedValue = $eqLogic->getNaturalLightCmd('temperature_color')->execCmd();
      log::add(__CLASS__, 'debug', '  currentValue=' . $currentValue . ' calculatedValue=' . $calculatedValue);
      if (!$eqLogic->valuesMatch($currentValue, $calculatedValue)) {
        $eqLogic->getTemperatureAutoDisableCmd()->event(0);
      }
    }
  }

  private function valuesMatch($actual, $expected): bool {
    if (is_numeric($actual) && is_numeric($expected)) {
      // Some lamp feedback rounds its value by one step.
      return abs((float)$actual - (float)$expected) <= 1;
    }
    if (!is_scalar($actual) || !is_scalar($expected)) {
      return false;
    }
    return (string)$actual === (string)$expected;
  }

  /*     * *********************Méthodes d'instance************************* */

  private function getTemperatureStateInfoCmd($throwEx = true) {
    $cmdTemperatureColor = $this->getCmdFromConfiguration('temperature_color', $throwEx);
    if (!is_object($cmdTemperatureColor)) {
      return null;
    }
    $cmdTemperatureColorInfo = $cmdTemperatureColor->getCmdValue();
    if ($throwEx && (!is_object($cmdTemperatureColorInfo) || $cmdTemperatureColorInfo->getType() != 'info')) {
      throw new NaturalLightException("temperature_color_info non renseigné");
    }
    return $cmdTemperatureColorInfo;
  }

  private function getBrightnessStateInfoCmd($throwEx = true) {
    $cmdBrightness = $this->getCmdFromConfiguration('brightness', $throwEx);
    if (!is_object($cmdBrightness)) {
      return null;
    }
    $cmdBrightnessInfo = $cmdBrightness->getCmdValue();
    if ($throwEx && (!is_object($cmdBrightnessInfo) || $cmdBrightnessInfo->getType() != 'info')) {
      throw new NaturalLightException("brightness_info non renseigné");
    }
    return $cmdBrightnessInfo;
  }

  private function getStateInfoCmd($throwEx = true) {
    return $this->getCmdFromConfiguration('lamp_state', $throwEx);
  }

  private function getTemperatureAutoDisableCmd($throwEx = true) {
    return $this->getNaturalLightCmd('temperature_auto', $throwEx);
  }

  private function getBrightnessAutoDisableCmd($throwEx = true) {
    return $this->getNaturalLightCmd('brightness_auto', $throwEx);
  }

  private function getNaturalLightCmd(string $logicalId, bool $throwEx = true) {
    $cmd = $this->getCmd(null, $logicalId);
    if ($throwEx && !is_object($cmd)) {
      throw new NaturalLightException("Cmd $logicalId absente");
    }
    return $cmd;
  }

  private function isTemperatureAutoDisabled(): bool {
    try {
      return !$this->getTemperatureAutoDisableCmd()->execCmd();
    } catch (Throwable $ex) {
      log::add(__CLASS__, 'error', 'État de la pause température indisponible : ' . $ex->getMessage());
      return true;
    }
  }

  private function isBrightnessAutoDisabled(): bool {
    try {
      return !$this->getBrightnessAutoDisableCmd()->execCmd();
    } catch (Throwable $ex) {
      log::add(__CLASS__, 'error', 'État de la pause luminosité indisponible : ' . $ex->getMessage());
      return true;
    }
  }
  
  private function getCmdFromConfiguration(string $configurationKey = '', bool $throwEx = true) {
    if ($configurationKey == null || $configurationKey == '') {
      throw new NaturalLightException(__METHOD__ . " : La clé de configuration doit être renseignée");
    }
    $cmd_id = $this->getConfiguration($configurationKey);
    $cmd_id = str_replace('#', '', $cmd_id);
    $cmd = cmd::byId($cmd_id);
    if ($throwEx && !is_object($cmd)) {
      throw new NaturalLightException(__METHOD__ . " : La clé de configuration $configurationKey n'est pas ou mal renseignée");
    }
    return $cmd;
  }
  
  /**
   * @return listener
   */
  private function getStateListener() {
    return listener::byClassAndFunction(__CLASS__, 'pullRefresh', array('id' => $this->getId()));
  }

  private function getBrightnessListener() {
    return listener::byClassAndFunction(__CLASS__, 'enableBrightnessAuto', array('id' => $this->getId()));
  }

  private function getTemperatureListener() {
    return listener::byClassAndFunction(__CLASS__, 'enableTemperatureAuto', array('id' => $this->getId()));
  }

  private function removeListeners(): void {
    $listener = $this->getStateListener();
    if (is_object($listener)) {
      $listener->remove();
    }
    $listener = $this->getBrightnessListener();
    if (is_object($listener)) {
      $listener->remove();
    }
    $listener = $this->getTemperatureListener();
    if (is_object($listener)) {
      $listener->remove();
    }
  }

  private function setListeners(): void {
    if ($this->getIsEnable() == 0) {
      $this->removeListeners();
      return;
    }

    $cmd = $this->getStateInfoCmd();
    $listener = $this->getStateListener();
    if (!is_object($listener)) {
      $listener = new listener();
      $listener->setClass(__CLASS__);
      $listener->setFunction('pullRefresh');
      $listener->setOption(array('id' => $this->getId()));
    }
    $listener->emptyEvent();
    $listener->addEvent($cmd->getId());
    $listener->save();

    $listener = $this->getTemperatureListener();
    if (!$this->getConfiguration('temperature_enable') || $this->getConfiguration('temperature_auto_disable', 0) == 0) {
      if (is_object($listener)) {
        $listener->remove();
      }
    } else {
      $cmd = $this->getTemperatureStateInfoCmd();
      if (!is_object($listener)) {
        $listener = new listener();
        $listener->setClass(__CLASS__);
        $listener->setFunction('enableTemperatureAuto');
        $listener->setOption(array('id' => $this->getId()));
      }
      $listener->emptyEvent();
      $listener->addEvent($cmd->getId());
      $listener->save();
    }

    $listener = $this->getBrightnessListener();
    if (!$this->getConfiguration('brightness_enable') || $this->getConfiguration('brightness_auto_disable', 0) == 0) {
      if (is_object($listener)) {
        $listener->remove();
      }
    } else {
      $cmd = $this->getBrightnessStateInfoCmd();
      if (!is_object($listener)) {
        $listener = new listener();
        $listener->setClass(__CLASS__);
        $listener->setFunction('enableBrightnessAuto');
        $listener->setOption(array('id' => $this->getId()));
      }
      $listener->emptyEvent();
      $listener->addEvent($cmd->getId());
      $listener->save();
    }
  }

  // Fonction exécutée automatiquement avant la sauvegarde (création ou mise à jour) de l'équipement
  public function preSave(): void
  {
    log::add(__CLASS__, 'debug', '*** save ***');
    log::add(__CLASS__, 'info', 'save sur : ' . $this->getHumanName());

    // Mise à jour sous info
    $cmdLampe = $this->getLampTemperatureCommand(true);
    if ($cmdLampe != null) {
      log::add(__CLASS__, 'debug', '  cmdLampe renseigné');

      // valeur temperature_enable par défaut
      if ($this->getConfiguration('temperature_enable') == '') {
        log::add(__CLASS__, 'debug', '  temperature_enable non renseigné');
        $this->setConfiguration('temperature_enable', 1);
        log::add(__CLASS__, 'debug', '  Value devient=' . $this->getConfiguration('temperature_enable'));
      } else {
        log::add(__CLASS__, 'debug', '  Value=' . $this->getConfiguration('temperature_enable'));
      }
      $this->setMinMaxValueConfigurationTemperatureColor($cmdLampe);
    }
    unset($cmdLampe);
    if (
      $this->getConfiguration('temperature_enable') &&
      $this->getConfiguration('temperature_auto_disable', 0)
    ) {
      $this->getTemperatureStateInfoCmd();
    }

    $cmdLampe = $this->getLampBrightnessCommand(true);
    if ($cmdLampe != null) {
      // // Activation
      // $this->setConfiguration('brightness_enable', 1);
      // valeur min-max
      $this->setMinMaxValueConfigurationBrightness($cmdLampe);
      // heure soir
      if ($this->getConfiguration('eveningHour') == '') {
        $this->setConfiguration('eveningHour', '21:00');
      }
      // durée soir
      if ($this->getConfiguration('eveningDuration') == '') {
        $this->setConfiguration('eveningDuration', '60');
      }
      // heure matin
      if ($this->getConfiguration('morningHour') == '') {
        $this->setConfiguration('morningHour', '06:30');
      }
      // durée matin
      if ($this->getConfiguration('morningDuration') == '') {
        $this->setConfiguration('morningDuration', '60');
      }

      // Vérifier si heures correctes
      // Vérifier Heure matin < Heure soir
    }
    unset($cmdLampe);
    if (
      $this->getConfiguration('brightness_enable') &&
      $this->getConfiguration('brightness_auto_disable', 0)
    ) {
      $this->getBrightnessStateInfoCmd();
    }
  }

  // Fonction exécutée automatiquement après la sauvegarde (création ou mise à jour) de l'équipement
  public function postSave(): void
  {
    // log::add(__CLASS__, 'debug', 'fonction: ' . __FUNCTION__);

    // sun_elevation
    $sunElevation = $this->getCmd(null, 'sun_elevation');
    if (!is_object($sunElevation)) {
      $sunElevation = new naturalLightCmd();
      $sunElevation->setLogicalId('sun_elevation');
      $sunElevation->setName(__('Sun Elevation', __FILE__));
      $sunElevation->setIsVisible(1);
      $sunElevation->setIsHistorized(0);
      $sunElevation->setUnite('°');
    }
    $sunElevation->setEqLogic_id($this->getId());
    $sunElevation->setType('info');
    $sunElevation->setSubType('numeric');
    $sunElevation->setGeneric_type('GENERIC_INFO');

    $sunElevation->save();
    unset($sunElevation);

    // temperature_color
    $temperatureColor = $this->getCmd(null, 'temperature_color');
    if (!is_object($temperatureColor)) {
      $temperatureColor = new naturalLightCmd();
      $temperatureColor->setLogicalId('temperature_color');
      $temperatureColor->setName(__('Temperature color', __FILE__));
      $temperatureColor->setIsVisible(1);
      $temperatureColor->setIsHistorized(0);
    }
    $temperatureColor->setEqLogic_id($this->getId());
    $temperatureColor->setType('info');
    $temperatureColor->setSubType('numeric');
    $temperatureColor->setGeneric_type('GENERIC_INFO');

    $temperatureColor->save();
    unset($temperatureColor);

    // refresh
    $refresh = $this->getCmd(null, 'refresh');
    if (!is_object($refresh)) {
      $refresh = new naturalLightCmd();
      $refresh->setLogicalId('refresh');
      $refresh->setIsVisible(1);
      $refresh->setName(__('Rafraichir', __FILE__));
      $refresh->setOrder(0);
    }
    $refresh->setEqLogic_id($this->getId());
    $refresh->setType('action');
    $refresh->setSubType('other');
    $refresh->save();
    unset($refresh);

    // resume automatic control
    $resume = $this->getCmd(null, 'resume');
    if (!is_object($resume)) {
      $resume = new naturalLightCmd();
      $resume->setLogicalId('resume');
      $resume->setIsVisible(1);
      $resume->setName(__('Reprendre l’automatisation', __FILE__));
      $resume->setOrder(1);
    }
    $resume->setEqLogic_id($this->getId());
    $resume->setType('action');
    $resume->setSubType('other');
    $resume->save();
    unset($resume);

    // brightness
    $brightness = $this->getCmd(null, 'brightness');
    if (!is_object($brightness)) {
      $brightness = new naturalLightCmd();
      $brightness->setLogicalId('brightness');
      $brightness->setName(__('Luminosité', __FILE__));
      $brightness->setIsVisible(1);
      $brightness->setIsHistorized(0);
    }
    $brightness->setEqLogic_id($this->getId());
    $brightness->setType('info');
    $brightness->setSubType('numeric');
    $brightness->setGeneric_type('GENERIC_INFO');

    $brightness->save();
    unset($brightness);

    $autoDisableTemperatureCmd = $this->getTemperatureAutoDisableCmd(false);
    if ($this->getConfiguration('temperature_auto_disable', 0) == 0) {
      if (is_object($autoDisableTemperatureCmd)) {
        $autoDisableTemperatureCmd->remove();
      }
    } else {
      if (!is_object($autoDisableTemperatureCmd)) {
        $autoDisableTemperatureCmd = new naturalLightCmd();
        $autoDisableTemperatureCmd->setLogicalId('temperature_auto');
        $autoDisableTemperatureCmd->setName(__('Temperature Auto', __FILE__));
        $autoDisableTemperatureCmd->setIsVisible(1);
        $autoDisableTemperatureCmd->setIsHistorized(0);
      }
      $autoDisableTemperatureCmd->setEqLogic_id($this->getId());
      $autoDisableTemperatureCmd->setType('info');
      $autoDisableTemperatureCmd->setSubType('binary');
      $autoDisableTemperatureCmd->save();
      $autoDisableValue = $autoDisableTemperatureCmd->execCmd();
      if ($autoDisableValue === '' || $autoDisableValue === null) {
        $autoDisableTemperatureCmd->event(1);
      }
    }
    unset($autoDisableTemperatureCmd);

    $autoDisableBrightnessCmd = $this->getBrightnessAutoDisableCmd(false);
    if ($this->getConfiguration('brightness_auto_disable', 0) == 0) {
      if (is_object($autoDisableBrightnessCmd)) {
        $autoDisableBrightnessCmd->remove();
      }
    } else {
      if (!is_object($autoDisableBrightnessCmd)) {
        $autoDisableBrightnessCmd = new naturalLightCmd();
        $autoDisableBrightnessCmd->setLogicalId('brightness_auto');
        $autoDisableBrightnessCmd->setName(__('Brightness Auto', __FILE__));
        $autoDisableBrightnessCmd->setIsVisible(1);
        $autoDisableBrightnessCmd->setIsHistorized(0);
      }
      $autoDisableBrightnessCmd->setEqLogic_id($this->getId());
      $autoDisableBrightnessCmd->setType('info');
      $autoDisableBrightnessCmd->setSubType('binary');
      $autoDisableBrightnessCmd->save();
      $autoDisableValue = $autoDisableBrightnessCmd->execCmd();
      if ($autoDisableValue === '' || $autoDisableValue === null) {
        $autoDisableBrightnessCmd->event(1);
      }
    }
    unset($autoDisableBrightnessCmd);

    // Vérification
    log::add(__CLASS__, 'debug', '  Vérification');
    $isValid = $this->checkAllConfiguration();
    // if (!$isValid) {
    //   throw new Exception('Paramétrage invalide. Voir les logs');
    // }

    // Listener ajouté sur la lampe, uniquement si elle est paramétrée
    $lamp_state = $this->getConfiguration('lamp_state');
    if (empty($lamp_state)) {
      $this->removeListeners();
      return;
    }

    try {
      $this->setListeners();
    } catch (Throwable $ex) {
      log::add(__CLASS__, 'error', 'Impossible de configurer les listeners : ' . $ex->getMessage());
    }
  }

  // Fonction exécutée automatiquement avant la suppression de l'équipement
  public function preRemove(): void
  {
    $this->removeListeners();
  }

  // Fonction exécutée automatiquement après la suppression de l'équipement
  public function postRemove(): void
  {
  }

  /**
   * Check complet
   * @return true si le paramétrage est correct, false sinon
   */
  public function checkAllConfiguration() : bool {
    // Vérification
    $isValid = $this->checkLampState();
    // if (!$isValid) {
    //   throw new Exception('Paramétrage invalide. Voir les logs');
    // }
    $isValid &= $this->checkTemperatureConfiguration();
    // if (!$isValid) {
    //   throw new Exception('Paramétrage invalide. Voir les logs');
    // }
    $isValid &= $this->checkBrightnessConfiguration();
    // if (!$isValid) {
    //   throw new Exception('Paramétrage invalide. Voir les logs');
    // }

    return $isValid;
  }

  /**
   * Vérifier le paramétrage lié à l'état de la lampe
   * En cas de non validité, le log indique l'erreur
   * @return true si le paramétrage est correct, false sinon
   */
  public function checkLampState() : bool {
    log::add(__CLASS__, 'debug', 'fonction: ' . __FUNCTION__);

    $isValid = true;
    $messages = [];

    // lamp_state
    $cmdLampState = $this->getConfiguration('lamp_state');
    if ($cmdLampState == '') {
      array_push($messages, 'Commande non renseignée');
      $isValid = false;
    } else {
      $cmdLampState = str_replace('#', '', $cmdLampState);
      $cmdLampState = cmd::byId($cmdLampState);
      if (!is_object($cmdLampState)) {
        array_push($messages, 'Commande invalide');
        $isValid = false;
      } else {
        $genericType = $cmdLampState->getGeneric_type() ?? '(empty)';
        if ($genericType != 'LIGHT_STATE' && $genericType != 'LIGHT_STATE_BOOL') {
          array_push($messages, 'Mauvais type générique : ' . $genericType);
          $isValid = false;
        }
      }
    }

    // Gestion des erreurs
    foreach($messages as $message) {
      log::add(__CLASS__, 'warning', '  Lampe état : ' . $message);
    }
    return $isValid;
  }

  /**
   * Vérifier le paramétrage lié à la couleur température
   * En cas de non validité, le log indique l'erreur
   * @return true si le paramétrage est correct, false sinon
   */
  public function checkTemperatureConfiguration() : bool {
    // log::add(__CLASS__, 'debug', 'fonction: ' . __FUNCTION__);

    $isValid = true;
    $messages = [];

    // temperature_enable
    $isActivated = $this->getConfiguration('temperature_enable');
    if (!$isActivated) {
      return true;
    }
    
    // temperature_color
    $cmdTempColor = $this->getConfiguration('temperature_color');
    if ($cmdTempColor == '') {
      array_push($messages, 'Commande non renseignée');
      $isValid = false;
    } else {
      $cmdTempColor = str_replace('#', '', $cmdTempColor);
      $cmdTempColor = cmd::byId($cmdTempColor);
      if (!is_object($cmdTempColor)) {
        array_push($messages, 'Commande invalide');
        $isValid = false;
      } else {
        $genericType = $cmdTempColor->getGeneric_type() ?? '(empty)';
        if ($genericType != 'LIGHT_SET_COLOR_TEMP') {
          array_push($messages, 'Mauvais type générique : ' . $genericType);
          $isValid = false;
        }
      }
    }

    // minValue
    $minValue = $this->getConfiguration('minValue');
    $minValueDefault = $this->getConfiguration('minValueDefault');
    if ($minValue == '') {
      array_push($messages, 'minValue non renseignée');
      $isValid = false;
    } elseif ( !is_numeric($minValue)){
      array_push($messages, 'minValue doit être un nombre');
      $isValid = false;
    } elseif ($minValue < 0) {
      array_push($messages, 'minValue doit être un nombre positif');
      $isValid = false;
    } elseif (isset($minValueDefault) &&
             is_numeric($minValueDefault) &&
             $minValue < $minValueDefault) {
      array_push($messages, 'minValue doit être un supérieure à la valeur minValueDefault');
      $isValid = false;
    }

    // maxValue
    $maxValue = $this->getConfiguration('maxValue');
    $maxValueDefault = $this->getConfiguration('maxValueDefault');
    if ($maxValue == '') {
      array_push($messages, 'maxValue non renseignée');
      $isValid = false;
    } elseif ( !is_numeric($maxValue)){
      array_push($messages, 'maxValue doit être un nombre');
      $isValid = false;
    } elseif ($maxValue < 0) {
      array_push($messages, 'maxValue doit être un nombre positif');
      $isValid = false;
    } elseif (isset($maxValueDefault) &&
              is_numeric($maxValueDefault) &&
              $maxValue > $maxValueDefault) {
      array_push($messages, 'maxValue doit être un inférieure à la valeur maxValueDefault');
      $isValid = false;
    }

    // minValue & maxValue
    if ($isValid && $minValue >= $maxValue) {
      array_push($messages, 'minValue doit être inférieur à maxValue');
      $isValid = false;
    }

    // Gestion des erreurs
    foreach($messages as $message) {
      log::add(__CLASS__, 'warning', '  Température Lampe : ' . $message);
    }
    return $isValid;
  }

  /**
   * Vérifier le paramétrage lié à la luminosité
   * En cas de non validité, le log indique l'erreur
   * @return true si le paramétrage est correct, false sinon
   */
  public function checkBrightnessConfiguration() : bool {
    // log::add(__CLASS__, 'debug', 'fonction: ' . __FUNCTION__);

    $isValid = true;
    $messages = [];

    // temperature_enable
    $isActivated = $this->getConfiguration('brightness_enable');
    if (!$isActivated) {
      return true;
    }
    
    // brightness
    $cmdBrightnessColor = $this->getConfiguration('brightness');
    if ($cmdBrightnessColor == '') {
      array_push($messages, 'Commande non renseignée');
      $isValid = false;
    } else {
      $cmdBrightnessColor = str_replace('#', '', $cmdBrightnessColor);
      $cmdBrightnessColor = cmd::byId($cmdBrightnessColor);
      if (!is_object($cmdBrightnessColor)) {
        array_push($messages, 'Commande invalide');
        $isValid = false;
      } else {
        $genericType = $cmdBrightnessColor->getGeneric_type() ?? '(empty)';
        if ($genericType != 'LIGHT_SLIDER') {
          array_push($messages, 'Mauvais type générique : ' . $genericType);
          $isValid = false;
        }
      }
    }

    // minValue
    $minValue = $this->getConfiguration('minBrightnessValue');
    $minValueDefault = $this->getConfiguration('minBrightnessValueDefault');
    if ($minValue == '') {
      array_push($messages, 'minValue non renseignée');
      $isValid = false;
    } elseif ( !is_numeric($minValue)){
      array_push($messages, 'minValue doit être un nombre');
      $isValid = false;
    } elseif ($minValue < 0) {
      array_push($messages, 'minValue doit être un nombre positif');
      $isValid = false;
    } elseif (isset($minValueDefault) &&
             is_numeric($minValueDefault) &&
             $minValue < $minValueDefault) {
      array_push($messages, 'minValue doit être un supérieure à la valeur minValueDefault');
      $isValid = false;
    }

    // maxValue
    $maxValue = $this->getConfiguration('maxBrightnessValue');
    $maxValueDefault = $this->getConfiguration('maxBrightnessValueDefault');
    if ($maxValue == '') {
      array_push($messages, 'maxValue non renseignée');
      $isValid = false;
    } elseif ( !is_numeric($maxValue)){
      array_push($messages, 'maxValue doit être un nombre');
      $isValid = false;
    } elseif ($maxValue < 0) {
      array_push($messages, 'maxValue doit être un nombre positif');
      $isValid = false;
    } elseif (isset($maxValueDefault) &&
              is_numeric($maxValueDefault) &&
              $maxValue > $maxValueDefault) {
      array_push($messages, 'maxValue doit être un inférieure à la valeur maxValueDefault');
      $isValid = false;
    }

    // minValue & maxValue
    if ($isValid && $minValue >= $maxValue) {
      array_push($messages, 'minValue doit être inférieur à maxValue');
      $isValid = false;
    }

    // morningDuration
    $duration = $this->getConfiguration('morningDuration');
    if ($duration == '') {
      array_push($messages, 'durée matin doit être renseigné');
      $isValid = false;
    } elseif (!is_numeric($duration)) {
      array_push($messages, 'durée matin doit être un nombre');
      $isValid = false;
    } elseif ($duration < 0) {
      array_push($messages, 'durée matin doit être un nombre positif');
      $isValid = false;
    } elseif ($duration > 1440) {
      array_push($messages, 'durée matin doit être un nombre raisonnable');
      $isValid = false;
    }

    // eveningDuration
    $duration = $this->getConfiguration('eveningDuration');
    if ($duration == '') {
      array_push($messages, 'durée soir doit être renseigné');
      $isValid = false;
    } elseif (!is_numeric($duration)) {
      array_push($messages, 'durée soir doit être un nombre');
      $isValid = false;
    } elseif ($duration < 0) {
      array_push($messages, 'durée soir doit être un nombre positif');
      $isValid = false;
    } elseif ($duration > 1440) {
      array_push($messages, 'durée soir doit être un nombre raisonnable');
      $isValid = false;
    }

    if ($isValid) {
      try {
        $this->getBrightnessSchedule();
      } catch (Throwable $ex) {
        $messages[] = $ex->getMessage();
        $isValid = false;
      }
    }

    // Gestion des erreurs
    foreach($messages as $message) {
      log::add(__CLASS__, 'warning', '  Luminosité Lampe : ' . $message);
    }
    return $isValid;
  }

  public function computeLamp(?float $sunElevation = null, ?int $temp_color = null, bool $force = false, bool $sunCalculationAttempted = false): void {
    log::add(__CLASS__, 'debug', 'fonction: ' . __FUNCTION__);

    $cmdSunElevation = $this->getCmd(null, 'sun_elevation');
    $cmdTempColor = $this->getCmd(null, 'temperature_color');
    $cmdBrightness = $this->getCmd(null, 'brightness');
    $lampStateKnown = true;
    try {
      $cmdState = $this->getLampState();
    } catch (Throwable $ex) {
      log::add(__CLASS__, 'error', 'Impossible de lire l’état de la lampe : ' . $ex->getMessage());
      $cmdState = false;
      $lampStateKnown = false;
    }

    $brightnessEnabled = (bool)$this->getConfiguration('brightness_enable');
    $temperatureEnabled = (bool)$this->getConfiguration('temperature_enable');
    $brightnessPaused = !$force &&
      $this->getConfiguration('brightness_auto_disable', 0) &&
      $this->isBrightnessAutoDisabled();
    $temperaturePaused = !$force &&
      $this->getConfiguration('temperature_auto_disable', 0) &&
      $this->isTemperatureAutoDisabled();
    if (
      !$cmdState && $lampStateKnown &&
      (!is_object($cmdSunElevation) || !$cmdSunElevation->getIsHistorized()) &&
      (!is_object($cmdBrightness) || !$cmdBrightness->getIsHistorized()) &&
      (!is_object($cmdTempColor) || !$cmdTempColor->getIsHistorized())
    ) {
      return;
    }
    $needsSunElevation = ($temperatureEnabled && !$temperaturePaused) ||
      (is_object($cmdSunElevation) && $cmdSunElevation->getIsHistorized());

    if ($needsSunElevation && $sunElevation === null && !$sunCalculationAttempted) {
      try {
        $sunElevation = self::computeSunElevation();
      } catch (Throwable $ex) {
        log::add(__CLASS__, 'error', 'Impossible de calculer la position du soleil : ' . $ex->getMessage());
      }
    }
    if ($sunElevation !== null && is_object($cmdSunElevation)) {
      try {
        $cmdSunElevation->event($sunElevation);
      } catch (Throwable $ex) {
        log::add(__CLASS__, 'error', 'Impossible de mettre à jour l’élévation solaire : ' . $ex->getMessage());
      }
    }

    if ($brightnessEnabled && (!$brightnessPaused || $force)) {
      try {
        $brightness = $this->computeBrightness();
        $brightness = $this->computeBrightnessByLimit($brightness);
        $cmdBrightness->event($brightness);

        if ($this->evaluateCondition($this->getConfiguration('brightnessCondition'))) {
          if ($cmdState && $lampStateKnown) {
            $cmd = $this->getLampBrightnessCommand();
            $feedback = $cmd->getCmdValue();
            $currentValue = is_object($feedback) ? $feedback->execCmd() : null;
            if ($force || !is_object($feedback) || !$this->valuesMatch($brightness, $currentValue)) {
              log::add(__CLASS__, 'info', 'Envoie de la luminosité ' . $brightness . ' à la lampe');
              $cmd->execCmd(json_encode(array('slider' => $brightness, 'transition' => 300)));
            }
          }
        } else {
          log::add(__CLASS__, 'info', "La condition de brightness n'est pas vérifiée");
        }
      } catch (Throwable $ex) {
        log::add(__CLASS__, 'error', 'Erreur de gestion de la luminosité : ' . $ex->getMessage());
      }
    }

    if (!$temperatureEnabled || ($temperaturePaused && !$force)) {
      return;
    }
    if ($sunElevation === null) {
      log::add(__CLASS__, 'error', 'La température de couleur ne peut pas être calculée sans position solaire valide');
      return;
    }

    try {
      if ($temp_color === null) {
        $temp_color = self::computeTempColorBySunElevation($sunElevation);
      }
      if ($this->getConfiguration('maxValueDefault') == 100) {
        $temp_color = $this->computeTempColorForPercent($temp_color);
      }
      if (
        $this->getConfiguration('minValueDefault') > 500 &&
        $this->getConfiguration('maxValueDefault') > 500
      ) {
        $temp_color = $this->computeTempColorForKelvin($temp_color);
      }

      $temp_color = $this->computeTempColorByLimit($temp_color);
      $cmdTempColor->event($temp_color);

      if ($this->evaluateCondition($this->getConfiguration('temperatureCondition'))) {
        if ($cmdState && $lampStateKnown) {
          $cmd = $this->getLampTemperatureCommand();
          $feedback = $cmd->getCmdValue();
          $currentValue = is_object($feedback) ? $feedback->execCmd() : null;
          if ($force || !is_object($feedback) || !$this->valuesMatch($temp_color, $currentValue)) {
            log::add(__CLASS__, 'info', 'Envoie de la température couleur ' . $temp_color . ' à la lampe');
            $cmd->execCmd(json_encode(array('slider' => $temp_color, 'transition' => 300)));
          }
        }
      } else {
        log::add(__CLASS__, 'info', "La condition de température n'est pas vérifiée");
      }
    } catch (Throwable $ex) {
      log::add(__CLASS__, 'error', 'Erreur de gestion de la température de couleur : ' . $ex->getMessage());
    }
  }

  /**
   * Initialisation minValue et maxValue 
   * de Température Couleur: void
   * en prenant les limites de la lampes
   * @param cmd Commande de la lampe pour Température Couleur
   */
  private function setMinMaxValueConfigurationTemperatureColor(cmd $cmdLampe): void {
    // log::add(__CLASS__, 'debug', 'fonction: ' . __FUNCTION__);

    if ($cmdLampe == null) {
      //log::add(__CLASS__, 'debug', '  commande Lamp pas encore renseignée');
      return;
    }

    // MinValue
    $minValue = $this->getConfiguration('minValue');
    $minValueDefault = $cmdLampe->getConfiguration('minValue');
    if ($minValue === '') {
      log::add(__CLASS__, 'debug', '  minValue non initialisé');
      log::add(__CLASS__, 'debug', '  minValue devient: ' . $minValueDefault);
      $this->setConfiguration('minValue', $minValueDefault);
    }
    $this->setConfiguration('minValueDefault', $minValueDefault);

    // MaxValue
    $maxValue = $this->getConfiguration('maxValue');
    $maxValueDefault = $cmdLampe->getConfiguration('maxValue');
    if ($maxValue === '') {
      log::add(__CLASS__, 'debug', '  maxValue non initialisé');
      log::add(__CLASS__, 'debug', '  maxValue devient: ' . $maxValueDefault);
      $this->setConfiguration('maxValue', $maxValueDefault);
    }
    $this->setConfiguration('maxValueDefault', $maxValueDefault);
  }

  /**
   * Initialisation minValue et maxValue
   * de  Luminosité 
   * en prenant les limites de la lampes
   * @param cmd Commande de la lampe pour Luminosité
   */
  private function setMinMaxValueConfigurationBrightness(cmd $cmdLampe): void{
    //log::add(__CLASS__, 'debug', 'fonction: ' . __FUNCTION__);

    if ($cmdLampe == null) {
      //log::add(__CLASS__, 'debug', '  commande Lamp pas encore renseignée');
      return;
    }

    // MinValue
    $minValue = $this->getConfiguration('minBrightnessValue');
    $minValueDefault = $cmdLampe->getConfiguration('minValue');
    if ($minValueDefault == 0) {
      // 0 signifie éteint
      $minValueDefault = 1;
    }
    if ($minValue === '') {
      log::add(__CLASS__, 'debug', '  minValue non initialisé');
      log::add(__CLASS__, 'debug', '  minValue devient: ' . $minValueDefault);
      $this->setConfiguration('minBrightnessValue', $minValueDefault);
    }
    $this->setConfiguration('minBrightnessValueDefault', $minValueDefault);

    // MaxValue
    $maxValue = $this->getConfiguration('maxBrightnessValue');
    $maxValueDefault = $cmdLampe->getConfiguration('maxValue');
    if ($maxValue === '') {
      log::add(__CLASS__, 'debug', '  maxValue non initialisé');
      log::add(__CLASS__, 'debug', '  maxValue devient: ' . $maxValueDefault);
      $this->setConfiguration('maxBrightnessValue', $maxValueDefault);
    }
    $this->setConfiguration('maxBrightnessValueDefault', $maxValueDefault);
  }

  /**
   * Calculer la hauteur du soleil
   * @return {float} Hauteur du soleil
   */
  private static function computeSunElevation(): float {
    log::add(__CLASS__, 'debug', 'fonction: ' . __FUNCTION__);

    $latitude = config::bykey('info::latitude');
    $longitude = config::bykey('info::longitude');
    $altitude = config::bykey('info::altitude');

    if ($altitude === '' || $altitude === null) {
      $altitude = 0;
    }
    if (
      !is_numeric($latitude) || !is_numeric($longitude) || !is_numeric($altitude) ||
      (float)$latitude < -90 || (float)$latitude > 90 ||
      (float)$longitude < -180 || (float)$longitude > 180
    ) {
      throw new NaturalLightException('Latitude, longitude ou altitude manquante ou invalide dans la configuration Jeedom');
    }

    $solarData = new SolarData\SolarData();
    $solarData->setObserverPosition($latitude, $longitude, $altitude);
    $solarData->setObserverDate(date('Y'), date('n'), date('j'));
    $solarData->setObserverTime(date('G'), date('i'), date('s'));
    //ARGS : difference in seconds between the Earth rotation time and the Terrestrial Time (TT)/
    $solarData->setDeltaTime(67);
    $solarData->setObserverTimezone(date('Z') / 3600);

    /* ARGS : Observer mean pressure in Millibar */
    $solarData->setObserverAtmosphericPressure(820);

    /* ARGS : Observer mean temperature in Celsius */
    $solarData->setObserverAtmosphericTemperature(11.0);

    $sunPosition = $solarData->calculate();
    $sunElevation = floatval(round($sunPosition->e0°, 2));
    log::add(__CLASS__, 'debug', '  sunElevation :' . $sunElevation);

    return floatval($sunElevation);
  }

  /**
   * Formule par rapport à l'élévation du soleil 
   *  Assez rouge en hiver car soleil par très haut
   *  https://keisan.casio.com/exec/system/1224682331
   * @param {int} $sunElevation Position du soleil en °
   * @return {int} Température de la couleur en mired
   */
  private static function computeTempColorBySunElevation($sunElevation): int {
    log::add(__CLASS__, 'debug', 'fonction: ' . __FUNCTION__);
    
    $correctedSunElevation = $sunElevation;
    if ($correctedSunElevation < 0) {
      $correctedSunElevation = 0;
    }
    if ($correctedSunElevation > 90) {
      $correctedSunElevation = 90;
    }
    // log::add(__CLASS__, 'debug', ' sunElevation corrigé :' . $correctedSunElevation);

    // Calcul de la température couleur
    $temp_color = intval(1000000 / (4791.67 - 3290.66 / (1 + 0.222 * $correctedSunElevation ** 0.81)));
    log::add(__CLASS__, 'debug', '  temp_color calculé sunPosition: ' . $temp_color);

    return $temp_color;
  }

  /**
   * Conversion dela Température Couleur de mired en pourcentage
   * @param temp_color Température couleur en mired
   * @return Température couleur en pourcentage
   */
  private function computeTempColorForPercent(int $temp_color): int {
    log::add(__CLASS__, 'debug', '  gestion en pourcentage');

    // plugin gérant la notion de pourcentage
    // ampoule Ikea : min=153 mired, max: 370 mired
    // $mini = 153;
    // $maxi = 370;
    // https://www.tanguayphotomag.biz/colour-temperature/mireds.html
    $maxi = 526;// 1900K 
    $mini = 154; // 6500K

    $temp_color = intval(100 * ($maxi - $temp_color) / ($maxi - $mini));
    log::add(__CLASS__, 'debug', '  temp_color corrigé :' . $temp_color . '%');

    return $temp_color;
  }

  /**
   * Conversion dela Température Couleur de mired en Kelvin
   * @param temp_color Température couleur en Kelvin
   * @return Température couleur en Kelvin
   */
  private function computeTempColorForKelvin(int $temp_color): int {
    log::add(__CLASS__, 'debug', '  gestion en Kelvin');

    $temp_color = intval(1000000 / $temp_color);
    log::add(__CLASS__, 'debug', '  temp_color corrigé :' . $temp_color . 'K');

    return $temp_color;
  }

  private function computeTempColorByLimit($temp_color): int {
    // Recherche de la configuration
    $minValue = $this->getConfiguration('minValue');
    $maxValue = $this->getConfiguration('maxValue');

    // Calcul de la température couleur gérable par l'équipement
    if ($temp_color > $maxValue) {
      $temp_color = $maxValue;
    }
    if ($temp_color < $minValue) {
      $temp_color = $minValue;
    }
    log::add(__CLASS__, 'info', 'température couleur selon limites : ' . $temp_color);

    return $temp_color;
  }

  /**
   * Evaluation d'une condition
   * @param condition Condition à évaluer
   * @return True si la condition est vide ou valide, false sinon
   */
  private function evaluateCondition($condition): bool {
    log::add(__CLASS__, 'debug', '  condition : ' . $condition);
    if ($condition == '') {
      log::add(__CLASS__, 'info', 'pas de condition');
      return true;
    }

    try {
      $conditionResult = jeedom::evaluateExpression($condition);
      if (is_bool($conditionResult)) {
        return $conditionResult;
      }
      if (is_numeric($conditionResult)) {
        return (float)$conditionResult !== 0.0;
      }
      if (is_string($conditionResult)) {
        $normalized = strtolower(trim($conditionResult));
        if (in_array($normalized, array('true', 'false'), true)) {
          return $normalized === 'true';
        }
      }
      log::add(__CLASS__, 'warning', 'Condition invalide, automatisme ignoré : ' . $condition);
    } catch (Throwable $ex) {
      log::add(__CLASS__, 'warning', 'Impossible d’évaluer la condition, automatisme ignoré : ' . $ex->getMessage());
    }
    return false;
  }

  private function getScheduleMinute($value, string $label): int {
    $value = trim((string)$value);
    if (str_contains($value, '#')) {
      $value = jeedom::evaluateExpression($value);
      if (!is_scalar($value)) {
        throw new NaturalLightException("Heure $label invalide");
      }
      $value = trim((string)$value);
    }

    if (preg_match('/^\d{3,4}$/', $value)) {
      $value = str_pad($value, 4, '0', STR_PAD_LEFT);
      $value = substr($value, 0, 2) . ':' . substr($value, 2, 2);
    }
    if (!preg_match('/^([01]?\d|2[0-3]):([0-5]\d)$/', $value, $matches)) {
      throw new NaturalLightException("Heure $label invalide : $value (format attendu HH:MM)");
    }
    return ((int)$matches[1] * 60) + (int)$matches[2];
  }

  private function getScheduleDuration($value, string $label): int {
    if (!is_numeric($value) || (float)$value < 0 || (float)$value > 1440 || floor((float)$value) != (float)$value) {
      throw new NaturalLightException("Durée $label invalide : saisir un nombre entier de 0 à 1440 minutes");
    }
    return (int)$value;
  }

  private function getBrightnessSchedule(): array {
    $morningMinute = $this->getScheduleMinute($this->getConfiguration('morningHour'), 'du matin');
    $morningDuration = $this->getScheduleDuration($this->getConfiguration('morningDuration'), 'du matin');
    $eveningMinute = $this->getScheduleMinute($this->getConfiguration('eveningHour'), 'du soir');
    $eveningDuration = $this->getScheduleDuration($this->getConfiguration('eveningDuration'), 'du soir');

    if ($morningMinute >= $eveningMinute) {
      throw new NaturalLightException('L’heure du matin doit précéder l’heure du soir');
    }
    if ($morningDuration > $eveningMinute - $morningMinute) {
      throw new NaturalLightException('La transition du matin chevauche l’heure du soir');
    }
    if ($eveningDuration > ($morningMinute + 1440) - $eveningMinute) {
      throw new NaturalLightException('La transition du soir chevauche la transition du matin');
    }

    return array($morningMinute, $morningDuration, $eveningMinute, $eveningDuration);
  }

  /**
   * Calculer Luminosité selon la période de la journée
   */
  private function computeBrightness(?int $now = null): int
  {
    log::add(__CLASS__, 'debug', 'fonction: ' . __FUNCTION__);

    $previousTimezone = date_default_timezone_get();
    try {
      $configs = config::byKeys(array('timezone'));
      if (isset($configs['timezone']) && $configs['timezone'] != '') {
        date_default_timezone_set($configs['timezone']);
      }
      list($morningMinute, $morningDuration, $eveningMinute, $eveningDuration) = $this->getBrightnessSchedule();
      $minBrightness = (int)$this->getConfiguration('minBrightnessValue');
      $maxBrightness = (int)$this->getConfiguration('maxBrightnessValue');
      $now = $now ?? time();
      $today = date('Y-m-d', $now);
      $todayMorningTime = strtotime($today . ' ' . sprintf('%02d:%02d', intdiv($morningMinute, 60), $morningMinute % 60));
      $todayEveningTime = strtotime($today . ' ' . sprintf('%02d:%02d', intdiv($eveningMinute, 60), $eveningMinute % 60));
      $morningEndTime = strtotime('+' . $morningDuration . ' minutes', $todayMorningTime);

      if ($morningDuration > 0 && $now >= $todayMorningTime && $now < $morningEndTime) {
        $progress = ($now - $todayMorningTime) / ($morningDuration * 60);
        $brightness = (int)floor($minBrightness + ($maxBrightness - $minBrightness) * $progress);
      } else {
        if ($eveningDuration > 0) {
          $yesterday = date('Y-m-d', strtotime('-1 day', $todayEveningTime));
          foreach (array($today, $yesterday) as $day) {
            $eveningTime = strtotime($day . ' ' . sprintf('%02d:%02d', intdiv($eveningMinute, 60), $eveningMinute % 60));
            $eveningEndTime = strtotime('+' . $eveningDuration . ' minutes', $eveningTime);
            if ($now >= $eveningTime && $now < $eveningEndTime) {
              $progress = ($eveningEndTime - $now) / ($eveningDuration * 60);
              $brightness = (int)floor($minBrightness + ($maxBrightness - $minBrightness) * $progress);
              log::add(__CLASS__, 'debug', '  période: soirée');
              log::add(__CLASS__, 'debug', '  brightness: ' . $brightness);
              return $brightness;
            }
          }
        }

        $brightness = $now >= $morningEndTime && $now < $todayEveningTime
          ? $maxBrightness
          : $minBrightness;
      }

      log::add(__CLASS__, 'debug', '  brightness: ' . $brightness);
      return $brightness;
    } finally {
      date_default_timezone_set($previousTimezone);
    }
  }

  private function computeBrightnessByLimit($brightness): int {
    log::add(__CLASS__, 'debug', 'fonction: ' . __FUNCTION__);
    
    // Recherche de la configuration
    $minBrightnessValue = $this->getConfiguration('minBrightnessValue');
    $maxBrightnessValue = $this->getConfiguration('maxBrightnessValue');

    // Calcul de la température couleur gérable par l'équipement
    if ($brightness > $maxBrightnessValue) {
      $brightness = $maxBrightnessValue;
    }
    if ($brightness < $minBrightnessValue) {
      $brightness = $minBrightnessValue;
    }
    log::add(__CLASS__, 'info', '  brightness corrigé: ' . $brightness);

    return $brightness;
  }

  /**
   * Récupérer la commande lié à la température couleur de la lampe
   */
  public function getLampTemperatureCommand(bool $initialisation = false): ?cmd
  {
    // log::add(__CLASS__, 'debug', 'fonction: ' . __FUNCTION__);

    $cmd = null;
    // Obtenir la commande Temperature Couleur
    $temperature_color = $this->getConfiguration('temperature_color');
    $temperature_color = str_replace('#', '', $temperature_color);
    if ($temperature_color != '') {
      $cmd = cmd::byId($temperature_color);
      if ($cmd == null) {
        log::add(__CLASS__, 'error', '  Mauvaise temperature_color :' . $temperature_color);
        throw new NaturalLightException('Mauvaise temperature_color');
      } else {
        log::add(__CLASS__, 'info', 'lampe: ' . $cmd->getEqLogic()->getHumanName() . '[' . $cmd->getName() . ']');

        // Vérification du type generique
        $genericType = $cmd->getGeneric_type() ?? '(empty)';
        if ($genericType != 'LIGHT_SET_COLOR_TEMP') {
          log::add(__CLASS__, 'debug', '  getGenericType: ' . $genericType);
          log::add(__CLASS__, 'warning', '  Mauvais type générique pour la commande : temperature_color');
          // throw new NaturalLightException('Mauvaise commande pour la lampe : temperature_color');
        }
      }
    } else {
      if (!$initialisation) {
        log::add(__CLASS__, 'error', '  temperature_color non renseigné');
        throw new NaturalLightException('temperature_color non renseigné');
      }
    }

    return $cmd;
  }

  /**
   * Récupérer la commande lié à la température couleur de la lampe
   */
  public function getLampBrightnessCommand(bool $initialisation = false): ?cmd {
    // log::add(__CLASS__, 'debug', 'fonction: ' . __FUNCTION__);

    $cmd = null;
    // Obtenir la commande Temperature Couleur
    $brightness = $this->getConfiguration('brightness');
    $brightness = str_replace('#', '', $brightness);
    if ($brightness != '') {
      $cmd = cmd::byId($brightness);
      if ($cmd == null) {
        log::add(__CLASS__, 'error', '  Mauvaise brightness :' . $brightness);
        throw new NaturalLightException('Mauvaise brightness');
      } else {
        log::add(__CLASS__, 'info', 'lampe: ' . $cmd->getEqLogic()->getHumanName() . '[' . $cmd->getName() . ']');

        // Vérification du type generique
        $genericType = $cmd->getGeneric_type() ?? '(empty)';
        if ($genericType != 'LIGHT_SLIDER') {
          log::add(__CLASS__, 'debug', '  getGenericType: ' . $genericType);
          log::add(__CLASS__, 'warning', '  Mauvais type générique pour la commande : brightness');
          //throw new NaturalLightException('Mauvaise commande pour la lampe : brightness');
        }
      }
    } else {
      if (!$initialisation) {
        log::add(__CLASS__, 'error', '  brightness non renseigné');
        throw new NaturalLightException('brightness non renseigné');
      }
    }

    return $cmd;
  }

  /**
   * Obtenir l'état de la lampe
   * allumée 1 ou On
   * Eteint 0 ou Off
   */
  private function getLampState(): bool {
    // Obtenir état de la lampe
    $state = false;
    $cmd = $this->getStateInfoCmd();
    //$lamp_state = $this->getConfiguration('lamp_state');
    //$lamp_state = str_replace('#', '', $lamp_state);
    //if ($lamp_state != '') {
    //  $cmd = cmd::byId($lamp_state);
    //  if ($cmd == null) {
    //    log::add(__CLASS__, 'error', ' Mauvaise lamp_state :' . $lamp_state);
    //    throw new Exception('Mauvaise lamp_state');
    //  } else {
    $state = $cmd->execCmd();
        log::add(__CLASS__, 'debug', '  lamp_state: ' . $cmd->getEqLogic()->getHumanName() . '[' . $cmd->getName() . ']:' . $state);
        if (is_numeric($state)) {
          log::add(__CLASS__, 'debug', '  lamp_state: bool');
          $state = boolval($state);
        } elseif (strcasecmp('on', $state) === 0) {
          log::add(__CLASS__, 'debug', '  lamp_state: on');
          $state = true;
        } elseif (strcasecmp('off', $state) === 0) {
          log::add(__CLASS__, 'debug', '  lamp_state: off');
          $state = false;
        } else {
          log::add(__CLASS__, 'debug', '  lamp_state: autre : off');
          $state = false;
        }
        log::add(__CLASS__, 'debug', '  lamp_state est donc: ' . ($state ? 'true' : 'false'));
    //  }
    //} else {
    //  log::add(__CLASS__, 'error', ' lamp_state non renseigné');
    //  throw new Exception('lamp_state non renseigné');
    //}

    return $state;
  }

  /*     * **********************Getteur Setteur*************************** */
}

class naturalLightCmd extends cmd {
  /*     * *************************Attributs****************************** */

  /*
  public static $_widgetPossibility = array();
  */

  /*     * ***********************Methode static*************************** */


  /*     * *********************Methode d'instance************************* */

  /*
  * Permet d'empêcher la suppression des commandes même si elles ne sont pas dans la nouvelle configuration de l'équipement envoyé en JS
    */
  public function dontRemoveCmd(): bool {
    return true;
  }

  // Exécution d'une commande
  public function execute($_options = array()): void {
    log::add('naturalLight', 'info', '*** ' . __FUNCTION__ . ' ***');

    $eqlogic = $this->getEqLogic();
    if ($this->getLogicalId() == 'refresh') {
      log::add('naturalLight', 'info', ' > refresh sur ' . $eqlogic->getHumanName());
      $eqlogic->computeLamp();
    } elseif ($this->getLogicalId() == 'resume') {
      log::add('naturalLight', 'info', ' > reprise de l’automatisation sur ' . $eqlogic->getHumanName());
      foreach (array('brightness_auto', 'temperature_auto') as $logicalId) {
        $autoCmd = $eqlogic->getCmd(null, $logicalId);
        if (is_object($autoCmd)) {
          $autoCmd->event(1);
        }
      }
      $eqlogic->computeLamp(null, null, true);
    }
  }

  /*     * **********************Getteur Setteur*************************** */
}
