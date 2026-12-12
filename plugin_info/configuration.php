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

require_once dirname(__FILE__) . '/../../../core/php/core.inc.php';
include_file('core', 'authentification', 'php');
if (!isConnect()) {
  include_file('desktop', '404', 'php');
  die();
}

$manifest = file_get_contents(__DIR__ . '/info.json');
$metadata = $manifest === false ? null : json_decode($manifest, true);
$version = $metadata['pluginVersion'] ?? null;
if (!is_string($version) || trim($version) === '') {
  echo '<div class="alert alert-danger">{{Impossible de lire la version du plugin Natural Light dans info.json.}}</div>';
  return;
}

$update = update::byTypeAndLogicalId('plugin', 'naturalLight');
if (is_object($update) && $update->getConfiguration('version', 'stable') === 'beta') {
  $version .= ' (beta)';
}
?>
<div>
  <strong>{{Version du plugin :}}</strong>
  <span class="label label-primary"><?= htmlspecialchars($version, ENT_QUOTES, 'UTF-8') ?></span>
</div>
