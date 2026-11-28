<?php
/*
 * Tlania PBX
 * Open Source IP Telephony and Unified Communications
 * https://github.com/tlaniapbx
 * Based on Issabel 5
 *
 * Copyright (C) 2026 Evert Daniel Romero Garrido <tlaniapbx@gmail.com>
 *
 * This program is free software; you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation; either version 2 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU General Public License for more details.
 *
 * SPDX-FileCopyrightText: 2026 Evert Daniel Romero Garrido <tlaniapbx@gmail.com>
 * SPDX-License-Identifier: GPL-2.0-or-later
 */
/*
 * Prueba del punto de entrada web del módulo Panel de Operadora (control_panel/index.php).
 *
 * Covered:
 *  - toda acción POST rechaza un token CSRF ausente o incorrecto (403) y GET
 *    (405) antes de que se ejecute su manejador; las acciones de lectura rechazan POST;
 *  - privilegios de módulo por acción (callcontrol, editlayout) desde menu.xml;
 *  - resetQueueStats valida el nombre de la cola y llama a
 *    paloControlPanelUtils::resetQueueStats(); queueStats devuelve
 *    paloControlPanelUtils::getQueueStats();
 *  - libs/utilities.php y libs/config.php ya no existen;
 *  - página principal: token CSRF en VAR_INIT, JSON seguro dentro de <script>, descripciones
 *    del panel escapadas para HTML;
 *  - checkAreas() agrega Area1..Area9 una sola vez mediante paloDB (PDO SQLite).
 *
 * Las bibliotecas del módulo (paloControlPanelUtils, paloServerSentEvents...) se
 * reemplazan por simulaciones en un árbol temporal; paloDB proviene de la copia del framework
 * junto a este repositorio. No se necesita instalación de Tlania, Asterisk ni de base
 * de datos.
 *
 * Uso: php tests/web_actions_test.php
 *        CP_REPO=<otra copia> php tests/web_actions_test.php   (probar otro árbol)
 *        CP_FRAMEWORK=<directorio html del framework> php tests/web_actions_test.php
 * Imprime una línea PASS/FAIL por aserción; termina con 1 cuando alguna aserción falla.
 * Los archivos temporales viven en un directorio nuevo bajo el directorio temporal del sistema y se
 * eliminan al salir.
 */

error_reporting(E_ALL);
// Mantiene el reporte en búfer: en la CLI, la salida envía las cabeceras y congela
// http_response_code(), que leen las verificaciones siguientes.
ob_start();
$php_messages = array();
set_error_handler(function ($errno, $errstr, $errfile, $errline) {
    if (!(error_reporting() & $errno)) return true;
    $GLOBALS['php_messages'][] = "$errstr at ".basename($errfile).":$errline";
    return true;
});

$repo = getenv('CP_REPO') ? rtrim(getenv('CP_REPO'), '/') : dirname(__DIR__);
$framework = getenv('CP_FRAMEWORK')
    ? rtrim(getenv('CP_FRAMEWORK'), '/')
    : dirname(dirname(__DIR__)).'/tlania-framework/framework/html';
$module = "$repo/control_panel";

$failures = 0;
function check($name, $ok, $detail = '')
{
    global $failures;
    echo ($ok ? 'PASS' : 'FAIL').": $name".((!$ok && $detail !== '') ? "\n  $detail" : '')."\n";
    if (!$ok) $failures++;
}

/* Ejecuta un grupo de verificaciones; un error no capturado hace fallar el grupo, no la ejecución. */
function section($name, callable $fn)
{
    $GLOBALS['php_messages'] = array();
    try {
        $fn();
    } catch (Throwable $e) {
        check("$name: checks ran without errors", FALSE,
            get_class($e).': '.$e->getMessage().' at '.basename($e->getFile()).':'.$e->getLine());
    }
    check("$name: no PHP warnings or notices", count($GLOBALS['php_messages']) == 0,
        implode("\n  ", $GLOBALS['php_messages']));
}

function rrmdir($dir)
{
    if (!is_dir($dir) || is_link($dir)) { @unlink($dir); return; }
    foreach (scandir($dir) as $f) if ($f != '.' && $f != '..') rrmdir("$dir/$f");
    rmdir($dir);
}

/* ---- árbol temporal: modules/control_panel con bibliotecas simuladas ---- */
$scratch = sys_get_temp_dir().'/cp_web_test_'.bin2hex(random_bytes(6));
mkdir("$scratch/modules/control_panel/libs", 0700, TRUE);
mkdir("$scratch/modules/control_panel/configs", 0700, TRUE);
mkdir("$scratch/libs", 0700, TRUE);
mkdir("$scratch/db", 0700, TRUE);
register_shutdown_function(function () use ($scratch) { rrmdir($scratch); });
copy("$module/configs/default.conf.php", "$scratch/modules/control_panel/configs/default.conf.php");

$fakeLibs = array(
    'paloInterfaceSSE.class.php'        => '<?php',
    'paloControlPanelStatus.class.php'  => '<?php class paloControlPanelStatus {}',
    'paloServerSentEvents.class.php'    => <<<'PHP'
<?php
class paloServerSentEvents
{
    function __construct($m, $c) { $GLOBALS['cp_calls'][] = array('sse', $c); }
    function handle() { $GLOBALS['cp_calls'][] = array('sse_handle'); }
    static function generarEstadoHash($module_name, $estado)
    {
        $_SESSION[$module_name]['estadoClienteHash'] = md5(serialize($estado));
        return $_SESSION[$module_name]['estadoClienteHash'];
    }
}
PHP
    ,
    'paloControlPanelUtils.class.php'   => <<<'PHP'
<?php
class paloControlPanelUtils
{
    var $errMsg = '';
    private function rec($m, $a) { $GLOBALS['cp_calls'][] = array_merge(array($m), $a); return TRUE; }
    function loadAreaProperties() { $this->rec(__FUNCTION__, array()); return $GLOBALS['cp_areas']; }
    function updateExtensionPanel($p, $e) { return $this->rec(__FUNCTION__, func_get_args()); }
    function updatePanelDesc($p, $d) { return $this->rec(__FUNCTION__, func_get_args()); }
    function updatePanelSize($g, $w) { return $this->rec(__FUNCTION__, func_get_args()); }
    function callExtension($s, $t) { return $this->rec(__FUNCTION__, func_get_args()); }
    function hangupExtension($t) { return $this->rec(__FUNCTION__, func_get_args()); }
    function callExtensionVoicemail($s) { return $this->rec(__FUNCTION__, func_get_args()); }
    function resetQueueStats($q) { return $this->rec(__FUNCTION__, func_get_args()); }
    function getQueueStats() { $this->rec(__FUNCTION__, array()); return $GLOBALS['cp_queue_stats']; }
}
PHP
);
foreach ($fakeLibs as $f => $src) file_put_contents("$scratch/modules/control_panel/libs/$f", $src);
// El index.php original carga la clase JSON del framework a nivel de archivo.
file_put_contents("$scratch/libs/paloSantoJSON.class.php",
    '<?php class Services_JSON { function encode($v) { return json_encode($v); } }');

/* ---- simulaciones del framework ---- */
require_once "$framework/libs/paloSantoDB.class.php";
function _tr($s) { return $s; }
function load_language_module($m) { }
class paloACL
{
    function __construct($db) { }
    function hasModulePrivilege($user, $module, $privilege)
    {
        $GLOBALS['cp_privcheck'][] = array($user, $module, $privilege);
        return $user === 'operator' && $module === 'control_panel'
            && in_array($privilege, $GLOBALS['cp_granted'], TRUE);
    }
}
class FakeSmarty
{
    var $vars = array();
    var $fetched = NULL;
    function assign($k, $v = NULL)
    {
        if (is_array($k)) { foreach ($k as $kk => $vv) $this->vars[$kk] = $vv; }
        else $this->vars[$k] = $v;
    }
    function get_template_vars($k = NULL) { return is_null($k) ? $this->vars : (isset($this->vars[$k]) ? $this->vars[$k] : NULL); }
    function fetch($tpl) { $this->fetched = $tpl; return 'HTML'; }
}

$arrConf = array(
    'tlania_dbdir' => "$scratch/db",
    'theme'         => 'default',
    'tlania_dsn'   => array('acl' => "sqlite3:///$scratch/db/acl.db"),
);
$TOKEN = str_repeat('ab', 32);
$_SERVER['SCRIPT_FILENAME'] = "$scratch/index.php";
chdir($scratch);
set_include_path($scratch.PATH_SEPARATOR.get_include_path());
require_once "$module/index.php";

/* Ejecuta _moduleContent() para una petición; devuelve el estado HTTP, la salida cruda,
 * el JSON decodificado y las llamadas que registraron las bibliotecas simuladas. */
function request($method, $get, $post = array(), $headerToken = NULL, $smarty = NULL)
{
    global $TOKEN;
    $_SERVER['REQUEST_METHOD'] = $method;
    $_GET = array_merge(array('menu' => 'control_panel', 'rawmode' => 'yes'), $get);
    $_POST = $post;
    $_REQUEST = array_merge($_GET, $_POST);
    unset($_SERVER['HTTP_X_CSRF_TOKEN']);
    if (!is_null($headerToken)) $_SERVER['HTTP_X_CSRF_TOKEN'] = $headerToken;
    $_SESSION = array('tlania_user' => 'operator', 'control_panel_csrf' => $TOKEN);
    $GLOBALS['cp_calls'] = array();
    $GLOBALS['cp_privcheck'] = array();
    http_response_code(200);
    if (is_null($smarty)) $smarty = new FakeSmarty();
    $out = _moduleContent($smarty, 'control_panel');
    return array(
        'code'  => http_response_code(),
        'out'   => $out,
        'json'  => json_decode((string)$out, TRUE),
        'calls' => $GLOBALS['cp_calls'],
    );
}

function handlerCalls($r)
{
    return array_values(array_filter($r['calls'], function ($c) {
        return !in_array($c[0], array('loadAreaProperties', 'sse'), TRUE);
    }));
}

$GLOBALS['cp_granted'] = array('callcontrol', 'editlayout');
$GLOBALS['cp_areas'] = array();
$GLOBALS['cp_queue_stats'] = array();

$postActions = array(
    'pbxStatusShutdown'     => array(NULL,          array()),
    'updateExtensionPanel'  => array('editlayout',  array('panel' => 'Area1', 'extension' => '101')),
    'updatePanelDesc'       => array('editlayout',  array('panel' => 'Area1', 'description' => 'Front desk')),
    'updatePanelSize'       => array('editlayout',  array('panelgroup' => 'left', 'width' => '600')),
    'callExtension'         => array('callcontrol', array('source' => '101', 'target' => '102')),
    'hangupExtension'       => array('callcontrol', array('target' => '101')),
    'voicemailExtension'    => array('callcontrol', array('source' => '101')),
    'resetQueueStats'       => array('callcontrol', array('queue' => '600')),
);

section('POST actions: CSRF and method', function () use ($postActions, $TOKEN) {
    foreach ($postActions as $action => $spec) {
        $params = array_merge(array('action' => $action), $spec[1]);

        $r = request('POST', array(), $params);
        check("$action: POST without token is 403", $r['code'] == 403, "got {$r['code']}");
        check("$action: POST without token runs nothing", count(handlerCalls($r)) == 0,
            json_encode($r['calls']));
        check("$action: POST without token answers a JSON error",
            is_array($r['json']) && $r['json']['status'] == 'error');

        $r = request('POST', array(), array_merge($params, array('control_panel_csrf' => str_repeat('cd', 32))));
        check("$action: POST with wrong token is 403", $r['code'] == 403, "got {$r['code']}");
        check("$action: POST with wrong token runs nothing", count(handlerCalls($r)) == 0);

        $r = request('POST', array(), $params, 'x'.$TOKEN);
        check("$action: POST with wrong header token is 403", $r['code'] == 403);

        $r = request('GET', $params);
        check("$action: GET is 405", $r['code'] == 405, "got {$r['code']}");
        check("$action: GET runs nothing", count(handlerCalls($r)) == 0);
        $r = request('GET', array_merge($params, array('control_panel_csrf' => $TOKEN)));
        check("$action: GET with the token in the query string is still 405", $r['code'] == 405);

        $r = request('POST', array(), array_merge($params, array('control_panel_csrf' => $TOKEN)));
        check("$action: POST with token succeeds", $r['code'] == 200
            && is_array($r['json']) && $r['json']['status'] == 'success', $r['out']);

        $r = request('POST', array(), $params, $TOKEN);
        check("$action: X-CSRF-Token header is accepted", $r['code'] == 200
            && is_array($r['json']) && $r['json']['status'] == 'success', $r['out']);
    }
});

section('per-action privileges', function () use ($postActions, $TOKEN) {
    foreach ($postActions as $action => $spec) {
        if (is_null($spec[0])) continue;
        $params = array_merge(array('action' => $action, 'control_panel_csrf' => $TOKEN), $spec[1]);
        $GLOBALS['cp_granted'] = array_values(array_diff(array('callcontrol', 'editlayout'), array($spec[0])));
        $r = request('POST', array(), $params);
        check("$action: refused without privilege {$spec[0]}", $r['code'] == 403
            && count(handlerCalls($r)) == 0, $r['out']);
        $GLOBALS['cp_granted'] = array($spec[0]);
        $r = request('POST', array(), $params);
        check("$action: allowed with privilege {$spec[0]} only", $r['code'] == 200
            && count(handlerCalls($r)) == 1, $r['out']);
        check("$action: privilege checked for the session user on control_panel",
            in_array(array('operator', 'control_panel', $spec[0]), $GLOBALS['cp_privcheck'], TRUE));
    }
    $GLOBALS['cp_granted'] = array('callcontrol', 'editlayout');
});

section('read actions', function () use ($TOKEN) {
    $GLOBALS['cp_queue_stats'] = array(array('Queue' => '600', 'Completed' => '3', 'Abandoned' => '1',
        'Members' => array(array('Name' => '<img src=x onerror=alert(1)>', 'Location' => '101',
            'Status' => '1', 'Paused' => '0'))));
    $r = request('GET', array('action' => 'queueStats'));
    check('queueStats: GET answers 200', $r['code'] == 200, "got {$r['code']}");
    check('queueStats: returns the queues of getQueueStats()', is_array($r['json'])
        && $r['json']['status'] == 'success' && $r['json']['queues'] == $GLOBALS['cp_queue_stats'], $r['out']);
    $r = request('POST', array(), array('action' => 'queueStats', 'control_panel_csrf' => $TOKEN));
    check('queueStats: POST is 405', $r['code'] == 405);

    $r = request('GET', array('action' => 'pbxStatus'));
    check('pbxStatus: GET runs the SSE handler', $r['code'] == 200
        && in_array(array('sse_handle'), $r['calls'], TRUE), json_encode($r['calls']));
    $r = request('POST', array(), array('action' => 'pbxStatus', 'control_panel_csrf' => $TOKEN));
    check('pbxStatus: POST is 405', $r['code'] == 405);
    // verificador: se usó HEAD para ejecutar el flujo SSE (un worker durante hasta 120 s)
    $r = request('HEAD', array('action' => 'pbxStatus'));
    check('pbxStatus: HEAD is 405 and does not stream', $r['code'] == 405
        && !in_array(array('sse_handle'), $r['calls'], TRUE), json_encode($r['calls']));
    // verificador: "{{" en una descripción es compilado por Handlebars
    check('description with Handlebars braces refused', !controlPanelValidDescription('{{view App.X}}')
        && !controlPanelValidDescription('a}b') && controlPanelValidDescription('Front desk (2)'));

    $r = request('GET', array('action' => 'nosuchaction'));
    check('unknown action: JSON error, nothing runs', is_array($r['json'])
        && $r['json']['status'] == 'error' && count(handlerCalls($r)) == 0);
    $r = request('POST', array(), array('action' => 'handleHTML_mainReport', 'control_panel_csrf' => $TOKEN));
    check('function names outside the action table are refused', is_array($r['json'])
        && $r['json']['status'] == 'error');
});

section('resetQueueStats input', function () use ($TOKEN) {
    $bad = array('600;reboot', "600\r\nAction: Command", '600 x', '', str_repeat('q', 65),
        '../600', '600$', 'Ünicode');
    foreach ($bad as $q) {
        $r = request('POST', array(), array('action' => 'resetQueueStats', 'queue' => $q,
            'control_panel_csrf' => $TOKEN));
        check('resetQueueStats: rejects '.json_encode($q), is_array($r['json'])
            && $r['json']['status'] == 'error' && count(handlerCalls($r)) == 0, $r['out']);
    }
    $r = request('POST', array(), array('action' => 'resetQueueStats', 'queue' => array('600'),
        'control_panel_csrf' => $TOKEN));
    check('resetQueueStats: rejects an array', is_array($r['json']) && $r['json']['status'] == 'error');
    foreach (array('600', 'ventas_1', 'soporte-2', str_repeat('q', 64)) as $q) {
        $r = request('POST', array(), array('action' => 'resetQueueStats', 'queue' => $q,
            'control_panel_csrf' => $TOKEN));
        check("resetQueueStats: calls resetQueueStats('$q')",
            handlerCalls($r) == array(array('resetQueueStats', $q)), json_encode($r['calls']));
    }
});

section('other action parameters', function () use ($TOKEN) {
    $cases = array(
        array('callExtension', array('source' => "101\r\nAction: Hangup", 'target' => '102')),
        array('callExtension', array('source' => '101', 'target' => array('102'))),
        array('hangupExtension', array('target' => 'PJSIP/101')),
        array('updatePanelDesc', array('panel' => 'Area1', 'description' => "a\nb")),
        array('updatePanelDesc', array('panel' => 'Area1', 'description' => str_repeat('x', 101))),
        array('updatePanelDesc', array('panel' => "Area1' OR 1", 'description' => 'x')),
        array('updatePanelSize', array('panelgroup' => 'middle', 'width' => '600')),
        array('updatePanelSize', array('panelgroup' => 'left', 'width' => '-5')),
    );
    foreach ($cases as $c) {
        $r = request('POST', array(), array_merge(array('action' => $c[0], 'control_panel_csrf' => $TOKEN), $c[1]));
        check("{$c[0]}: rejects ".json_encode($c[1]), is_array($r['json'])
            && $r['json']['status'] == 'error' && count(handlerCalls($r)) == 0, $r['out']);
    }
    $r = request('POST', array(), array('action' => 'updatePanelDesc', 'panel' => 'Area1',
        'description' => 'Recepción <b>', 'control_panel_csrf' => $TOKEN));
    check('updatePanelDesc: stores UTF-8 text as given (escaped on output)',
        handlerCalls($r) == array(array('updatePanelDesc', 'Area1', 'Recepción <b>')), json_encode($r['calls']));
});

section('removed endpoints', function () use ($module) {
    check('libs/utilities.php is gone (unauthenticated shell command)', !file_exists("$module/libs/utilities.php"));
    check('libs/config.php is gone (AMI credentials reader)', !file_exists("$module/libs/config.php"));
    $php = '';
    foreach (glob("$module/{,libs/}*.php", GLOB_BRACE) as $f) $php .= file_get_contents($f);
    check('no PHP source references utilities.php or config.php',
        !preg_match('/utilities\.php|libs\/config\.php/', $php));
});

section('main page', function () use ($scratch, $TOKEN) {
    $GLOBALS['cp_areas'] = array(
        'Extension' => array('name' => 'Extension', 'width' => 608, 'description' => '</script><script>alert(1)</script>', 'color' => '#DEE4FA'),
        'Area1'     => array('name' => 'Area1', 'width' => 380, 'description' => '<b>"Desk"</b>', 'color' => '#FCF9D2'),
    );
    $smarty = new FakeSmarty();
    $smarty->vars['HEADER_LIBS_JQUERY'] = '<script src="libs/js/jquery/jquery-3.7.1.min.js"></script>';
    $smarty->vars['HEADER_MODULES'] = implode("\n", array(
        '<script src="modules/control_panel/themes/default/js/ember-1.5.1.min.js"></script>',
        '<script src="modules/control_panel/themes/default/js/handlebars-1.3.0.js"></script>',
        '<script src="modules/control_panel/themes/default/js/jquery-1.8.3.min.js"></script>',
        '<script src="modules/control_panel/themes/default/js/javascript.js"></script>',
    ));
    $r = request('GET', array(), array(), NULL, $smarty);
    check('main page renders panel.tpl', $r['out'] === 'HTML' && substr($smarty->fetched, -9) == 'panel.tpl');
    $varInit = isset($smarty->vars['VAR_INIT']) ? $smarty->vars['VAR_INIT'] : '';
    $vi = json_decode($varInit, TRUE);
    check('VAR_INIT carries the session CSRF token', is_array($vi) && isset($vi['CSRF_TOKEN'])
        && $vi['CSRF_TOKEN'] === $_SESSION['control_panel_csrf'], $varInit);
    check('VAR_INIT cannot close the <script> block', stripos($varInit, '</script') === FALSE
        && strpos($varInit, '<') === FALSE, $varInit);
    check('VAR_INIT keeps the panel description text', is_array($vi)
        && $vi['ESTADO_PANELES']['Extension']['description'] === '</script><script>alert(1)</script>');
    check('AREA_DESCR_* are HTML-escaped',
        isset($smarty->vars['AREA_DESCR_AREA1'])
        && $smarty->vars['AREA_DESCR_AREA1'] === '&lt;b&gt;&quot;Desk&quot;&lt;/b&gt;',
        isset($smarty->vars['AREA_DESCR_AREA1']) ? $smarty->vars['AREA_DESCR_AREA1'] : '(unset)');
    check('module jQuery 1.8.3 does not replace the framework jQuery',
        strpos($smarty->vars['HEADER_LIBS_JQUERY'], 'jquery-3.7.1') !== FALSE
        && strpos($smarty->vars['HEADER_MODULES'], 'jquery-1.8.3') === FALSE);
    check('Handlebars loads before Ember', strpos($smarty->vars['HEADER_MODULES'], 'handlebars')
        < strpos($smarty->vars['HEADER_MODULES'], 'ember-'));

    $smarty = new FakeSmarty();     // el framework no asignó listas JS
    request('GET', array(), array(), NULL, $smarty);
    check('main page works without HEADER_* template variables', $smarty->fetched !== NULL);
});

section('checkAreas', function () use ($scratch) {
    $dbfile = "$scratch/db/control_panel_design.db";
    $pdo = new PDO("sqlite:$dbfile");
    $pdo->exec('CREATE TABLE area (id INTEGER PRIMARY KEY, name varchar(80), height INTEGER, '.
        'width INTEGER, description varchar(100), no_column INTEGER, color VARCHAR(7))');
    foreach (array('Extension', 'Area1', 'Area2', 'Area3', 'Queues', 'Trunks') as $n)
        $pdo->exec("INSERT INTO area (name, height, width, description, no_column) VALUES ('$n', 100, 380, '$n', 2)");
    $pdo = NULL;

    checkAreas("sqlite3:///$dbfile");
    checkAreas("sqlite3:///$dbfile");
    $pdo = new PDO("sqlite:$dbfile");
    $names = $pdo->query("SELECT name FROM area WHERE name LIKE 'Area%' ORDER BY id")->fetchAll(PDO::FETCH_COLUMN);
    check('checkAreas adds Area4..Area9 once', $names == array('Area1', 'Area2', 'Area3',
        'Area4', 'Area5', 'Area6', 'Area7', 'Area8', 'Area9'), json_encode($names));
    check('checkAreas leaves the other areas alone',
        (int)$pdo->query('SELECT COUNT(*) FROM area')->fetchColumn() == 12);
    $row = $pdo->query("SELECT description, color FROM area WHERE name = 'Area9'")->fetch(PDO::FETCH_ASSOC);
    check('new areas get a description and color', $row == array('description' => 'Area 9', 'color' => '#E0FFEF'),
        json_encode($row));
});

// ejecución real: paloACL::__construct(&$pDB) con un temporal registraba un aviso en
// cada POST con verificación de privilegio
check('index.php passes paloACL a DB variable, not a temporary',
    !preg_match('/new\s+paloACL\s*\(\s*new\b/', file_get_contents(dirname(__DIR__).'/control_panel/index.php')));

echo ($failures == 0) ? "ALL PASS\n" : "$failures FAILED\n";
exit($failures == 0 ? 0 : 1);
