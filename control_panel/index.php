<?php

/*
 * Tlania PBX
 * Open Source IP Telephony and Unified Communications
 * https://github.com/tlaniapbx
 * Based on Issabel 5
 *
 * Modifications Copyright (C) 2026 Evert Daniel Romero Garrido <tlaniapbx@gmail.com>
 * Modified for Tlania: first modification 2026-11-16, last modification 2026-11-21.
 *
 * SPDX-FileCopyrightText: Copyright (c) 2006 Palosanto Solutions S. A.
 * SPDX-FileCopyrightText: The Initial Developer of the Original Code is PaloSanto Solutions
 * SPDX-FileCopyrightText: 2026 Evert Daniel Romero Garrido <tlaniapbx@gmail.com>
 * SPDX-License-Identifier: GPL-2.0-only
 */
/*
  vim: set expandtab tabstop=4 softtabstop=4 shiftwidth=4:
  Codificación: UTF-8
  +----------------------------------------------------------------------+
  | Issabel version 1.6-3                                               |
  | http://www.issabel.org                                               |
  +----------------------------------------------------------------------+
  | Copyright (c) 2006 Palosanto Solutions S. A.                         |
  +----------------------------------------------------------------------+
  | The contents of this file are subject to the General Public License  |
  | (GPL) Version 2 (the "License"); you may not use this file except in |
  | compliance with the License. You may obtain a copy of the License at |
  | http://www.opensource.org/licenses/gpl-license.php                   |
  |                                                                      |
  | Software distributed under the License is distributed on an "AS IS"  |
  | basis, WITHOUT WARRANTY OF ANY KIND, either express or implied. See  |
  | the License for the specific language governing rights and           |
  | limitations under the License.                                       |
  +----------------------------------------------------------------------+
  | The Initial Developer of the Original Code is PaloSanto Solutions    |
  +----------------------------------------------------------------------+
  $Id: index.php,v 1.1 2007/01/09 23:49:36 alex Exp $
*/

/* Clave de sesión del token CSRF; también es el campo POST que lo lleva. */
if (!defined('CONTROL_PANEL_CSRF_KEY')) define('CONTROL_PANEL_CSRF_KEY', 'control_panel_csrf');

/* Áreas que el front-end espera en la tabla area (Area4..Area9 no están en el
 * esquema control_panel_design que incluye tlania-pbx). */
if (!defined('CONTROL_PANEL_MAX_AREA')) define('CONTROL_PANEL_MAX_AREA', 9);

function _moduleContent(&$smarty, $module_name)
{
    require_once "modules/$module_name/configs/default.conf.php";

    load_language_module($module_name);

    global $arrConf;
    global $arrConfModule;
    $arrConf = array_merge($arrConf,$arrConfModule);

    //ruta de la carpeta de plantillas personalizadas
    $base_dir = dirname($_SERVER['SCRIPT_FILENAME']);
    $templates_dir = (isset($arrConf['templates_dir']))?$arrConf['templates_dir']:'themes';
    $local_templates_dir = "$base_dir/modules/$module_name/".$templates_dir.'/'.$arrConf['theme'];

    // Valores estáticos comunes a todas las operaciones
    $smarty->assign('module_name', $module_name);

    $method = isset($_SERVER['REQUEST_METHOD']) ? strtoupper($_SERVER['REQUEST_METHOD']) : 'GET';
    $action = controlPanelRequestAction($method);
    if (is_null($action))
        return handleHTML_mainReport($smarty, $module_name, $local_templates_dir);

    // El método, el token CSRF y el privilegio del módulo se verifican antes de cualquier manejador
    // (y de cualquier biblioteca de AMI o de base de datos).
    $denied = controlPanelCheckRequest($action, $method,
        controlPanelCsrfFromRequest(),
        function ($privilege) use ($module_name) {
            return controlPanelHasPrivilege($module_name, $privilege);
        });
    if (!is_null($denied)) {
        http_response_code($denied[0]);
        if ($denied[0] == 405) header('Allow: '.controlPanelActions()[$action]['method']);
        return controlPanelJSON(array('status' => 'error', 'message' => $denied[1]));
    }
    return call_user_func('handleJSON_'.$action, $smarty, $module_name, $local_templates_dir);
}

/**
 * Acciones de este módulo. Las acciones GET solo leen; toda acción POST requiere
 * el token CSRF y, cuando se indica, el privilegio del módulo (menu.xml).
 */
function controlPanelActions()
{
    return array(
        'pbxStatus'             =>  array('method' => 'GET',  'privilege' => NULL),
        'queueStats'            =>  array('method' => 'GET',  'privilege' => NULL),
        'pbxStatusShutdown'     =>  array('method' => 'POST', 'privilege' => NULL),
        'updateExtensionPanel'  =>  array('method' => 'POST', 'privilege' => 'editlayout'),
        'updatePanelDesc'       =>  array('method' => 'POST', 'privilege' => 'editlayout'),
        'updatePanelSize'       =>  array('method' => 'POST', 'privilege' => 'editlayout'),
        'callExtension'         =>  array('method' => 'POST', 'privilege' => 'callcontrol'),
        'hangupExtension'       =>  array('method' => 'POST', 'privilege' => 'callcontrol'),
        'voicemailExtension'    =>  array('method' => 'POST', 'privilege' => 'callcontrol'),
        'resetQueueStats'       =>  array('method' => 'POST', 'privilege' => 'callcontrol'),
    );
}

/* Acción solicitada: del cuerpo POST en peticiones POST, de la query string en las demás. */
function controlPanelRequestAction($method)
{
    $src = ($method == 'POST') ? $_POST : $_GET;
    if (!isset($src['action']) || !is_string($src['action']) || $src['action'] === '')
        return NULL;
    return $src['action'];
}

/**
 * Verifica una petición de acción.
 *
 * @param string    $action         acción solicitada
 * @param string    $method         método HTTP (mayúsculas)
 * @param mixed     $csrfToken      token enviado por el cliente, o NULL
 * @param callable  $hasPrivilege   función (string $privilege): bool
 *
 * @return array|null   NULL cuando se permite; si no, array(estado HTTP, mensaje)
 */
function controlPanelCheckRequest($action, $method, $csrfToken, $hasPrivilege)
{
    $actions = controlPanelActions();
    if (!is_string($action) || !isset($actions[$action]))
        return array(400, _tr('Unimplemented method'));
    $rule = $actions[$action];
    if ($method !== $rule['method'])
        return array(405, _tr('Method not allowed'));
    if ($rule['method'] == 'POST' && !controlPanelCsrfValid($csrfToken))
        return array(403, _tr('Invalid or missing security token, reload the page'));
    if (!is_null($rule['privilege']) && !call_user_func($hasPrivilege, $rule['privilege']))
        return array(403, _tr('You are not authorized to perform this action'));
    return NULL;
}

/* Token por sesión que toda acción POST debe devolver. */
function controlPanelCsrfToken()
{
    if (!isset($_SESSION[CONTROL_PANEL_CSRF_KEY]) || !is_string($_SESSION[CONTROL_PANEL_CSRF_KEY])
        || strlen($_SESSION[CONTROL_PANEL_CSRF_KEY]) < 32) {
        $_SESSION[CONTROL_PANEL_CSRF_KEY] = bin2hex(random_bytes(32));
    }
    return $_SESSION[CONTROL_PANEL_CSRF_KEY];
}

function controlPanelCsrfValid($token)
{
    return is_string($token) && $token !== ''
        && isset($_SESSION[CONTROL_PANEL_CSRF_KEY]) && is_string($_SESSION[CONTROL_PANEL_CSRF_KEY])
        && $_SESSION[CONTROL_PANEL_CSRF_KEY] !== ''
        && hash_equals($_SESSION[CONTROL_PANEL_CSRF_KEY], $token);
}

/* Token enviado por la petición: campo POST control_panel_csrf o cabecera X-CSRF-Token. */
function controlPanelCsrfFromRequest()
{
    if (isset($_POST[CONTROL_PANEL_CSRF_KEY]) && is_string($_POST[CONTROL_PANEL_CSRF_KEY]))
        return $_POST[CONTROL_PANEL_CSRF_KEY];
    if (isset($_SERVER['HTTP_X_CSRF_TOKEN']) && is_string($_SERVER['HTTP_X_CSRF_TOKEN']))
        return $_SERVER['HTTP_X_CSRF_TOKEN'];
    return NULL;
}

/* Privilegio del módulo (menu.xml) del usuario autenticado. */
function controlPanelHasPrivilege($module_name, $privilege)
{
    global $arrConf;

    $user = (isset($_SESSION['tlania_user']) && is_string($_SESSION['tlania_user']))
        ? $_SESSION['tlania_user'] : '';
    if ($user === '') return FALSE;
    // paloACL::__construct recibe la DB por referencia: pasar una variable
    $pDBACL = new paloDB($arrConf['tlania_dsn']['acl']);
    $pACL = new paloACL($pDBACL);
    return (bool)$pACL->hasModulePrivilege($user, $module_name, $privilege);
}

/* Valor de un parámetro POST si es una cadena que coincide con $regexp; si no, NULL. */
function controlPanelPostParam($name, $regexp)
{
    if (!isset($_POST[$name]) || !is_string($_POST[$name])) return NULL;
    return (preg_match($regexp, $_POST[$name]) === 1) ? $_POST[$name] : NULL;
}

/* Nombre de cola aceptado por resetQueueStats. */
function controlPanelValidQueue($queue)
{
    return is_string($queue) && preg_match('/^[A-Za-z0-9_-]{1,64}$/D', $queue) === 1;
}

/* Nombre del panel: Extension, Area1, Queues... */
function controlPanelValidPanel($panel)
{
    return is_string($panel) && preg_match('/^[A-Za-z0-9]{1,32}$/D', $panel) === 1;
}

/* Descripción del panel: texto imprimible, sin caracteres de control relevantes para el marcado. */
function controlPanelValidDescription($description)
{
    // 1-100 caracteres UTF-8 (un UTF-8 inválido no coincide con /u); sin
    // llaves: la descripción se coloca en una plantilla text/x-handlebars, donde
    // el escape HTML no impide que "{{...}}" se compile
    return is_string($description)
        && preg_match('/^[^\x00-\x1F\x7F{}]{1,100}$/uD', $description) === 1;
}

/* JSON para un bloque <script>: ni </script>, ni comillas ni & pueden escapar de él. */
function controlPanelJSForScript($value)
{
    return json_encode($value,
        JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT
        | JSON_INVALID_UTF8_SUBSTITUTE);
}

function controlPanelJSON($respuesta)
{
    header('Content-Type: application/json');
    return json_encode($respuesta, JSON_INVALID_UTF8_SUBSTITUTE);
}

function controlPanelResult($ok, $errMsg)
{
    return controlPanelJSON($ok
        ? array('status' => 'success', 'message' => '(no message)')
        : array('status' => 'error', 'message' => (string)$errMsg));
}

function controlPanelInvalidParameters()
{
    return controlPanelJSON(array(
        'status'    =>  'error',
        'message'   =>  _tr('Invalid or missing parameters'),
    ));
}

function controlPanelUtils($module_name)
{
    require_once "modules/$module_name/libs/paloControlPanelUtils.class.php";
    return new paloControlPanelUtils();
}

function handleHTML_mainReport($smarty, $module_name, $local_templates_dir)
{
    require_once "modules/$module_name/libs/paloInterfaceSSE.class.php";
    require_once "modules/$module_name/libs/paloServerSentEvents.class.php";

    global $arrConf;

    checkAreas($arrConf['dsn_conn_database']);

    // Inicialización del estado del módulo
    paloServerSentEvents::generarEstadoHash($module_name, array());
    $pUtils = controlPanelUtils($module_name);
    $areaProp = $pUtils->loadAreaProperties();
    if (!is_array($areaProp)) $areaProp = array();
    foreach (array_keys($areaProp) as $k)
        $areaProp[$k]['description'] = _tr($areaProp[$k]['description']);

    // Ember.js requiere jQuery 1.7.2 o superior.
    modificarReferenciasLibreriasJS($smarty, $module_name);

    $smarty->assign(array(
        'title'                     =>  _tr('Control Panel'),
        'LBL_EDIT_NAME'             =>  _tr('Edit Name'),
        'LBL_SAVE_NAME'             =>  _tr('Save'),
        'icon'                      =>  'modules/'.$module_name.'/images/pbx_operator_panel.png',
        'LBL_NEW'                   =>  _tr('New'),
        'LBL_OLD'                   =>  _tr('Old'),
        'LBL_QUEUE_MEMBERS'         =>  _tr('Members'),
        'LBL_QUEUE_NO_MEMBERS'      =>  _tr('Not Attended'),
        'LBL_QUEUE_CALLERS'         =>  _tr('Callers'),
        'LBL_QUEUE_NO_CALLERS'      =>  _tr('No Callers'),
        'LBL_CONF_PARTICIPANTS'     =>  _tr('Participant(s)'),
        'LBL_PARKED'                =>  _tr('Parked'),
        'LBL_CONNECTED'             =>  _tr('Connected'),
        'LBL_CONNECTING'            =>  _tr('Connecting...'),
        'LBL_EXTENSIONS_ONLINE'     =>  _tr('Extensions Online'),
        'LBL_EXTENSIONS_OFFLINE'    =>  _tr('Extensions Offline'),
        'LBL_LINE'                  =>  _tr('Line'),
        'LBL_QUEUE'                 =>  _tr('Queue'),
        'ARRLANG_MAIN'              =>  controlPanelJSForScript(array(
            'LBL_HIDE_ALL'      =>  _tr('Hide All'),
            'LBL_SHOW_ALL'      =>  _tr('Show All'),
            'LBL_CONFIRM_HANGUP'=>  _tr('Hang up the active call of this extension?'),
            'LBL_CONFIRM_RESET' =>  _tr('Reset the statistics of this queue?'),
            'LBL_AGENTS'        =>  _tr('Agents'),
            'LBL_ANSWERED'      =>  _tr('Answered'),
            'LBL_ABANDONED'     =>  _tr('Abandoned'),
            'LBL_MEMBER_PAUSED'   =>  _tr('Paused'),
            'LBL_MEMBER_AVAILABLE'=>  _tr('Available'),
            'LBL_MEMBER_BUSY'     =>  _tr('Busy'),
            'LBL_MEMBER_INVALID'  =>  _tr('Invalid'),
            'LBL_MEMBER_UNAVAILABLE'=>  _tr('Unavailable'),
            'LBL_MEMBER_RINGING'  =>  _tr('Ringing'),
            'LBL_MEMBER_RINGINUSE'=>  _tr('Ringing (in use)'),
            'LBL_MEMBER_ONHOLD'   =>  _tr('On hold'),
        )),
        'VAR_INIT'                  =>  controlPanelJSForScript(array(
            'ESTADO_CLIENTE_HASH'   =>  isset($_SESSION[$module_name]['estadoClienteHash'])
                                        ? $_SESSION[$module_name]['estadoClienteHash'] : NULL,
            'ESTADO_PANELES'        =>  $areaProp,
            'TIMESTAMP_START'       =>  time(),
            'CSRF_TOKEN'            =>  controlPanelCsrfToken(),
        )),
    ));
    // Las descripciones del panel son editables por el usuario: se escapan para la plantilla HTML.
    foreach ($areaProp as $k => $tupla) {
        $smarty->assign('AREA_DESCR_'.strtoupper($k),
            htmlspecialchars((string)$tupla['description'], ENT_QUOTES, 'UTF-8'));
    }
    return $smarty->fetch($local_templates_dir.'/panel.tpl');
}

function handleJSON_pbxStatus($smarty, $module_name, $local_templates_dir)
{
    require_once "modules/$module_name/libs/paloInterfaceSSE.class.php";
    require_once "modules/$module_name/libs/paloServerSentEvents.class.php";
    require_once "modules/$module_name/libs/paloControlPanelStatus.class.php";

    $paloSSE = new paloServerSentEvents($module_name, 'paloControlPanelStatus');
    $paloSSE->handle();
    return '';
}

function handleJSON_pbxStatusShutdown($smarty, $module_name, $local_templates_dir)
{
    $_SESSION[$module_name]['finalizarEscucha'] = TRUE;
    return controlPanelResult(TRUE, NULL);
}

/* Estadísticas de colas (atendidas, abandonadas, miembros) leídas mediante AMI QueueStatus. */
function handleJSON_queueStats($smarty, $module_name, $local_templates_dir)
{
    $pUtils = controlPanelUtils($module_name);
    if (!method_exists($pUtils, 'getQueueStats')) {
        return controlPanelJSON(array(
            'status'    =>  'error',
            'message'   =>  _tr('Queue statistics are not available'),
        ));
    }
    $queues = $pUtils->getQueueStats();
    if (!is_array($queues))
        return controlPanelResult(FALSE, $pUtils->errMsg);
    return controlPanelJSON(array(
        'status'    =>  'success',
        'queues'    =>  array_values($queues),
    ));
}

/* Reinicia las estadísticas de una cola (AMI QueueReset). */
function handleJSON_resetQueueStats($smarty, $module_name, $local_templates_dir)
{
    $queue = isset($_POST['queue']) ? $_POST['queue'] : NULL;
    if (!controlPanelValidQueue($queue)) return controlPanelInvalidParameters();
    $pUtils = controlPanelUtils($module_name);
    return controlPanelResult($pUtils->resetQueueStats($queue), $pUtils->errMsg);
}

function handleJSON_updateExtensionPanel($smarty, $module_name, $local_templates_dir)
{
    $panel = controlPanelPostParam('panel', '/^[A-Za-z0-9]{1,32}$/D');
    $extension = controlPanelPostParam('extension', '/^[0-9*#]{1,40}$/D');
    if (is_null($panel) || is_null($extension)) return controlPanelInvalidParameters();
    $pUtils = controlPanelUtils($module_name);
    return controlPanelResult($pUtils->updateExtensionPanel($panel, $extension), $pUtils->errMsg);
}

function handleJSON_updatePanelDesc($smarty, $module_name, $local_templates_dir)
{
    $panel = isset($_POST['panel']) ? $_POST['panel'] : NULL;
    $description = isset($_POST['description']) ? $_POST['description'] : NULL;
    if (!controlPanelValidPanel($panel) || !controlPanelValidDescription($description))
        return controlPanelInvalidParameters();
    $pUtils = controlPanelUtils($module_name);
    return controlPanelResult($pUtils->updatePanelDesc($panel, $description), $pUtils->errMsg);
}

function handleJSON_updatePanelSize($smarty, $module_name, $local_templates_dir)
{
    $panelgroup = controlPanelPostParam('panelgroup', '/^(left|right)$/D');
    $width = controlPanelPostParam('width', '/^[0-9]{1,5}$/D');
    if (is_null($panelgroup) || is_null($width) || (int)$width < 1) return controlPanelInvalidParameters();
    $pUtils = controlPanelUtils($module_name);
    return controlPanelResult($pUtils->updatePanelSize($panelgroup, (int)$width), $pUtils->errMsg);
}

function handleJSON_callExtension($smarty, $module_name, $local_templates_dir)
{
    $source = controlPanelPostParam('source', '/^[0-9*#]{1,40}$/D');
    $target = controlPanelPostParam('target', '/^[0-9*#]{1,40}$/D');
    if (is_null($source) || is_null($target)) return controlPanelInvalidParameters();
    $pUtils = controlPanelUtils($module_name);
    return controlPanelResult($pUtils->callExtension($source, $target), $pUtils->errMsg);
}

function handleJSON_hangupExtension($smarty, $module_name, $local_templates_dir)
{
    $target = controlPanelPostParam('target', '/^[0-9*#]{1,40}$/D');
    if (is_null($target)) return controlPanelInvalidParameters();
    $pUtils = controlPanelUtils($module_name);
    return controlPanelResult($pUtils->hangupExtension($target), $pUtils->errMsg);
}

function handleJSON_voicemailExtension($smarty, $module_name, $local_templates_dir)
{
    $source = controlPanelPostParam('source', '/^[0-9*#]{1,40}$/D');
    if (is_null($source)) return controlPanelInvalidParameters();
    $pUtils = controlPanelUtils($module_name);
    return controlPanelResult($pUtils->callExtensionVoicemail($source), $pUtils->errMsg);
}

function modificarReferenciasLibreriasJS($smarty, $module_name)
{
    $sFramework = $smarty->get_template_vars('HEADER_LIBS_JQUERY');
    $sModulo = $smarty->get_template_vars('HEADER_MODULES');
    if (!is_string($sFramework) || !is_string($sModulo)) return;
    $listaLibsJS_framework = explode("\n", $sFramework);
    $listaLibsJS_modulo = explode("\n", $sModulo);

    /* Se busca la referencia a jQuery (se asume que sólo hay una biblioteca que
     * empieza con "jquery-") y se la quita. Las referencias a Ember.js y
     * Handlebars se reordenan para que Handlebars aparezca antes que Ember.js
     */
    $sEmberRef = $sHandleBarsRef = $sjQueryRef = NULL;
    foreach (array_keys($listaLibsJS_modulo) as $k) {
        if (strpos($listaLibsJS_modulo[$k], 'themes/default/js/jquery-') !== FALSE) {
            $sjQueryRef = $listaLibsJS_modulo[$k];
            unset($listaLibsJS_modulo[$k]);
        } elseif (strpos($listaLibsJS_modulo[$k], 'themes/default/js/handlebars-') !== FALSE) {
            $sHandleBarsRef = $listaLibsJS_modulo[$k];
            unset($listaLibsJS_modulo[$k]);
        } elseif (strpos($listaLibsJS_modulo[$k], 'themes/default/js/ember-') !== FALSE) {
            $sEmberRef = $listaLibsJS_modulo[$k];
            unset($listaLibsJS_modulo[$k]);
        }
    }
    if (!is_null($sEmberRef)) array_unshift($listaLibsJS_modulo, $sEmberRef);
    if (!is_null($sHandleBarsRef)) array_unshift($listaLibsJS_modulo, $sHandleBarsRef);

    $smarty->assign('HEADER_MODULES', implode("\n", $listaLibsJS_modulo));

    /* Se busca la referencia original al jQuery del framework, y se reemplaza
     * si es más vieja que el jQuery del módulo */
    $sRegexp = '/jquery-(\d[\d.]*?)(\.min)?\.js/'; $regs = NULL;
    if (is_null($sjQueryRef) || !preg_match($sRegexp, $sjQueryRef, $regs)) return;
    $sVersionModulo = $regs[1];
    foreach (array_keys($listaLibsJS_framework) as $k) {
        if (preg_match($sRegexp, $listaLibsJS_framework[$k], $regs)) {
            if (version_compare($sVersionModulo, $regs[1], '>'))
                $listaLibsJS_framework[$k] = $sjQueryRef;
        }
    }
    $smarty->assign('HEADER_LIBS_JQUERY', implode("\n", $listaLibsJS_framework));
}

/**
 * Agrega las áreas Area1..Area9 que faltan en la tabla area
 * (control_panel_design incluye solo Area1..Area3). Idempotente.
 *
 * @param string $dsn   DSN de paloDB de control_panel_design.db
 *
 * @return bool TRUE si tuvo éxito
 */
function checkAreas($dsn)
{
    $db = new paloDB($dsn);
    if ($db->errMsg != '') return FALSE;
    for ($i = 1; $i <= CONTROL_PANEL_MAX_AREA; $i++) {
        $tupla = $db->getFirstRowQuery('SELECT COUNT(*) AS n FROM area WHERE name = ?',
            TRUE, array("Area$i"));
        if (!is_array($tupla)) return FALSE;
        if ((int)$tupla['n'] > 0) continue;
        if (!$db->genQuery(
            'INSERT INTO area (name, height, width, description, no_column, color) '.
            'VALUES (?, 100, 1070, ?, 5, ?)', array("Area$i", "Area $i", '#E0FFEF')))
            return FALSE;
    }
    return TRUE;
}
?>
