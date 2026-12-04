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
 * El Panel del Operador mostraba en inglés «Connected», «Connecting...», «Extensions Online»,
 * «Extensions Offline», «Line1:», «Line2:», «Queue:», «Agents:», «Answered» y «Abandoned», y las
 * áreas 4 a 9 como «Area 4» sin acento (falla PBX-001 de la guía de capacitación).
 *
 * Uso: php tests/panel_spanish_test.php   (exit 1 si alguna verificación falla)
 */
$repo = dirname(__DIR__);
$fails = 0;
function check($cond, $msg) {
    global $fails;
    echo ($cond ? 'PASS' : 'FAIL').": $msg\n";
    if (!$cond) $fails++;
}

$arrLangModule = array();
include "$repo/control_panel/lang/es.lang";
$es = $arrLangModule;

// Lo que se ve de la plantilla: se quitan los comentarios {* *} y las variables {$...} de Smarty
$tpl = file_get_contents("$repo/control_panel/themes/default/panel.tpl");
$visible = preg_replace(array('/\{\*.*?\*\}/s', '/\{\$[A-Z_]+\}/'), '', $tpl);
foreach (array('Connected', 'Connecting...', 'Extensions Online', 'Extensions Offline', 'Line1:', 'Line2:', 'Queue:') as $s) {
    check(strpos($visible, $s) === false, "la plantilla ya no tiene fijo «{$s}»");
}

// «Línea 1:» es más ancho que «Line1:»: su columna no debe encimarse con el contador de la llamada
check(strpos($tpl, '<div class="line" style="width:40%; white-space:nowrap">') !== false
    && strpos($tpl, '<div class="RemoteExtension" style="width:60%">') !== false, 'la columna de «Línea» deja espacio al contador');

$index = file_get_contents("$repo/control_panel/index.php");
$js = file_get_contents("$repo/control_panel/themes/default/js/javascript.js");
foreach (array("'Agents:'", "'Answered'", "'Abandoned'") as $s) {
    check(strpos($js, $s) === false, "javascript.js ya no tiene fijo {$s}");
}
foreach (array('LBL_AGENTS', 'LBL_ANSWERED', 'LBL_ABANDONED') as $k) {
    check(strpos($js, "arrLang_main['$k']") !== false && strpos($index, "'$k'") !== false, "$k llega de index.php a javascript.js");
}

// Cada texto nuevo que index.php traduce tiene su versión en español
$want = array(
    'Connected' => 'Conectado', 'Connecting...' => 'Conectando...',
    'Extensions Online' => 'Extensiones en línea', 'Extensions Offline' => 'Extensiones fuera de línea',
    'Line' => 'Línea', 'Queue' => 'Cola', 'Agents' => 'Agentes',
    'Answered' => 'Contestadas', 'Abandoned' => 'Abandonadas',
);
foreach ($want as $en => $txt) {
    check(strpos($index, "_tr('$en')") !== false, "index.php traduce «{$en}»");
    check(isset($es[$en]) && $es[$en] === $txt, "es.lang: «{$en}» → «{$txt}»");
}
for ($i = 4; $i <= 9; $i++) {
    check(isset($es["Area $i"]) && $es["Area $i"] === "Área $i", "es.lang: «Area {$i}» → «Área {$i}»");
}

echo $fails === 0 ? "RESULT: all passed\n" : "RESULT: $fails failed\n";
exit($fails === 0 ? 0 : 1);
