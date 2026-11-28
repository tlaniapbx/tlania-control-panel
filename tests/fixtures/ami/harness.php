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
 * Funciones auxiliares compartidas para tests/ami_*_test.php. Las bibliotecas del panel se cargan
 * desde control_panel/libs (o desde $PANEL_LIBS_DIR, usado para ejecutar las mismas
 * pruebas contra otra revisión) con simulaciones del framework en la ruta de inclusión.
 * Un stream_socket_pair() hace las veces de la conexión TCP de AMI: la prueba
 * escribe paquetes grabados de Asterisk 24 en el extremo "asterisk" y lee de él las
 * acciones que envió el cliente.
 */
error_reporting(E_ALL);
ini_set('display_errors', 'stderr');
set_error_handler(function ($no, $str, $file, $line) {
    throw new ErrorException($str, 0, $no, $file, $line);
});

define('AMI_FIXTURES', __DIR__);
$libs = getenv('PANEL_LIBS_DIR');
if ($libs === FALSE || $libs === '') $libs = dirname(__DIR__, 3).'/control_panel/libs';
define('PANEL_LIBS', $libs);
set_include_path(__DIR__.'/stubs'.PATH_SEPARATOR.PANEL_LIBS.PATH_SEPARATOR.get_include_path());

require_once __DIR__.'/stubs/phpagi-asmanager.php';
require_once 'libs/misc.lib.php';
require_once 'AGI_AsteriskManager2.class.php';

/*
 * Cliente AMI cuyo Asterisk simulado responde cada acción solo después de enviarla:
 * la siguiente sección guionada (véase ami_script()) se escribe en el par de sockets
 * justo antes de que salga la petición, como respondería un servidor real.
 */
class ScriptedAMI extends AGI_AsteriskManager2
{
    public $script = array();
    public $asteriskEnd = NULL;
    public $unexpected = array();

    function send_request($action, $parameters=array(), $retry=true)
    {
        if (count($this->script) > 0 && strcasecmp($this->script[0][0], $action) == 0) {
            $step = array_shift($this->script);
            $text = $step[1];
            if (isset($parameters['ActionID'])) $text = str_replace('{ACTIONID}', $parameters['ActionID'], $text);
            asterisk_write($this->asteriskEnd, $text);
        } else {
            $this->unexpected[] = $action;
        }
        return parent::send_request($action, $parameters, $retry);
    }
}

$GLOBALS['arrConf'] = array('dsn_conn_database' => 'sqlite3:////nonexistent/control_panel_design.db');
$GLOBALS['ami_test_failures'] = 0;
$GLOBALS['ami_test_count'] = 0;

function check($cond, $label)
{
    $GLOBALS['ami_test_count']++;
    if ($cond) {
        echo "ok - $label\n";
    } else {
        $GLOBALS['ami_test_failures']++;
        echo "not ok - $label\n";
    }
}

function check_equal($expected, $actual, $label)
{
    $ok = ($expected === $actual);
    check($ok, $label);
    if (!$ok) echo "  expected: ".var_export($expected, TRUE)."\n  actual:   ".var_export($actual, TRUE)."\n";
}

function finish()
{
    $f = $GLOBALS['ami_test_failures'];
    echo ($f == 0 ? "PASS" : "FAIL")." ({$GLOBALS['ami_test_count']} checks, $f failed)\n";
    exit($f == 0 ? 0 : 1);
}

// Ejecuta $fn e informa una excepción o error no capturado como verificación fallida
function guarded($label, $fn)
{
    try {
        $fn();
    } catch (Throwable $e) {
        check(FALSE, "$label (".get_class($e).': '.$e->getMessage().')');
    }
}

/**
 * AGI_AsteriskManager2 conectado sobre un par de sockets. Devuelve
 * array($ami, $asteriskEnd).
 */
function ami_pair($class = 'AGI_AsteriskManager2')
{
    $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
    stream_set_blocking($pair[0], FALSE);
    stream_set_blocking($pair[1], FALSE);
    $ami = new $class();
    $ami->socket = $pair[0];
    $ami->server = 'localhost';
    $ami->port = 5038;
    if (property_exists($ami, 'responseTimeout')) $ami->responseTimeout = 2;
    return array($ami, $pair[1]);
}

// Texto de fixture con fines de línea LF convertido a CRLF de AMI; marcadores {NAME} reemplazados
function ami_fixture($name, $vars = array())
{
    $s = file_get_contents(AMI_FIXTURES.'/'.$name);
    foreach ($vars as $k => $v) $s = str_replace('{'.$k.'}', $v, $s);
    $s = str_replace("\r\n", "\n", $s);
    // Las líneas que empiezan con '#' son comentarios del fixture
    $s = preg_replace('/^#.*\n/m', '', $s);
    return str_replace("\n", "\r\n", $s);
}

/**
 * Fixture dividido en secciones introducidas por líneas "#> ActionName": devuelve
 * array(array(action, wire text), ...) en orden.
 */
function ami_script($name, $vars = array())
{
    $s = str_replace("\r\n", "\n", file_get_contents(AMI_FIXTURES.'/'.$name));
    $steps = array();
    foreach (preg_split('/^#> */m', $s) as $i => $part) {
        if ($i == 0) continue;
        $nl = strpos($part, "\n");
        $action = trim(substr($part, 0, $nl));
        $text = substr($part, $nl + 1);
        foreach ($vars as $k => $v) $text = str_replace('{'.$k.'}', $v, $text);
        $text = preg_replace('/^#.*\n/m', '', $text);
        $steps[] = array($action, str_replace("\n", "\r\n", $text));
    }
    return $steps;
}

function asterisk_write($end, $data)
{
    $total = 0;
    while ($total < strlen($data)) {
        $n = fwrite($end, substr($data, $total));
        if ($n === FALSE) throw new RuntimeException('write to socket pair failed');
        $total += $n;
    }
}

// Todo lo que el cliente ha escrito hasta ahora
function asterisk_read($end)
{
    $s = '';
    while (TRUE) {
        $r = array($end); $w = NULL; $e = NULL;
        if (stream_select($r, $w, $e, 0, 200000) < 1) break;
        $chunk = fread($end, 65536);
        if ($chunk === FALSE || $chunk === '') break;
        $s .= $chunk;
    }
    return $s;
}

// Acciones escritas por el cliente, como arreglos de cabeceras
function parse_actions($wire)
{
    $actions = array();
    foreach (preg_split("/\r\n\r\n/", $wire) as $block) {
        if (trim($block) === '') continue;
        $a = array();
        foreach (explode("\r\n", $block) as $line) {
            $p = strpos($line, ': ');
            if ($p !== FALSE) $a[substr($line, 0, $p)] = substr($line, $p + 2);
        }
        $actions[] = $a;
    }
    return $actions;
}
