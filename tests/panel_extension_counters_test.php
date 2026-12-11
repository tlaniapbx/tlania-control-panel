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
 * Los botones «Extensiones en línea» y «Extensiones fuera de línea» del Panel del Operador salían
 * sin número: los contadores solo se llenaban con un setInterval de 5 s, así que durante los
 * primeros segundos (y hasta 5 s después de cada cambio) se veían vacíos o atrasados, y el total
 * se acumulaba con cada «create» sin restar las extensiones borradas (validación beta.1, MX-1).
 * Reglas:
 *   - Al procesar una respuesta de estado y dibujarse el panel, los contadores ya tienen número,
 *     sin esperar a ningún temporizador.
 *   - Los contadores salen de las extensiones dibujadas: una extensión borrada deja de contarse y
 *     un cambio de registro se refleja al dibujarse.
 *   - Comportamiento previo: cuentan las extensiones de todas las listas (también las movidas a
 *     un área) y la de en línea son las que tienen la clase pbxactive.
 * Ejecuta el javascript.js real con Node, con jQuery, Ember y el DOM simulados.
 * Uso: php tests/panel_extension_counters_test.php   (exit 1 si alguna verificación falla)
 */
$repo = dirname(__DIR__);
$fails = 0;
function check($cond, $msg, $detail = '') {
    global $fails;
    echo ($cond ? 'PASS' : 'FAIL').": $msg".($cond || $detail === '' ? '' : " ($detail)")."\n";
    if (!$cond) $fails++;
}

$jsPath = "$repo/control_panel/themes/default/js/javascript.js";

$harness = <<<'NODE'
const fs = require('fs'), vm = require('vm');
const src = fs.readFileSync(process.argv[2], 'utf8');

// DOM mínimo: los dos contadores y las extensiones dibujadas (en la lista principal o en un área).
const counters = { '.Count-Registered': { textContent: '' }, '.Count-NotRegistered': { textContent: '' } };
let drawn = [];    // { channel, area, registered }
const asElements = (list) => list.map((e) => ({ classList: { contains: (c) => c === 'pbxactive' && e.registered } }));
const document = {
  addEventListener() {},
  querySelector: (sel) => counters[sel] || null,
  querySelectorAll(sel) {
    if (/ExtensionStyle\.pbxactive|\.pbxactive/.test(sel)) return asElements(drawn.filter((e) => e.registered));
    if (/ExtensionStyle/.test(sel)) return asElements(drawn);
    if (sel === '#Extensions-List') {
      // Una lista por área, como en panel.tpl; cada una devuelve las suyas.
      const areas = [...new Set(drawn.map((e) => e.area))];
      return areas.map((a) => ({ querySelectorAll: (s) => asElements(drawn.filter((e) => e.area === a && (!/pbxactive/.test(s) || e.registered))) }));
    }
    return [];
  },
};

// Temporizadores: se registran pero nunca se disparan (la regla es no depender de ellos).
const timers = [];
const setInterval = (fn, ms) => { timers.push(ms); return timers.length; };
const setTimeout = setInterval;

// Ember simulado: clases con extend/create y la cola afterRender del ciclo de dibujo.
const afterRender = [];
const mkClass = (defs) => ({
  extend: (...parts) => mkClass(Object.assign({}, defs, ...parts.map((p) => (p && p.__defs) || p))),
  create: (props) => Object.assign({ get(k) { return this[k]; }, set(k, v) { this[k] = v; } }, defs, props),
  __defs: defs,
});
const Ember = {
  Application: { create: () => ({ Router: { map() {} } }) },
  Object: mkClass({}), ArrayController: mkClass({}), ObjectController: mkClass({}), Controller: mkClass({}),
  View: mkClass({}), Route: mkClass({}), Mixin: { create: (d) => ({ __defs: d }) },
  run: {
    scheduleOnce(queue, target, fn) { if (queue === 'afterRender' && !afterRender.includes(fn)) afterRender.push(fn); },
    schedule(queue, target, fn) { if (queue === 'afterRender') afterRender.push(fn); },
    next() {},
  },
};
let readyFn = null;
const $ = (x) => ({ ready(fn) { readyFn = fn; } });
$.ajax = () => ({}); $.extend = Object.assign; $.param = () => ''; $.get = () => ({});

const ctx = { $, jQuery: $, Ember, Em: Ember, document, window: {}, navigator: {}, console,
  setInterval, setTimeout, clearInterval() {}, clearTimeout() {}, var_init: { TIMESTAMP_START: 0 }, JQ: {} };
vm.createContext(ctx);
vm.runInContext('Function.prototype.property = function () { return this; };'
  + 'Function.prototype.observes = function () { return this; };'
  + 'Function.prototype.on = function () { return this; };', ctx);
vm.runInContext(src, ctx);
readyFn();
const desktop = ctx.App.DesktopController.__defs;

// Controlador simulado: insertar/actualizar/borrar solo cambia lo dibujado.
const fakeList = { set() {} };
const self = {
  estadoClienteHash: null,
  get(k) { return k === 'estadoClienteHash' ? this.estadoClienteHash : fakeList; },
  set(k, v) { this[k] = v; },
  insertPBXObject(o) { if (o.objtype === 'phones') drawn.push({ channel: o.channel, area: o.current_area, registered: !!o.registered }); },
  updatePBXObject(o) { for (const e of drawn) if (e.channel === o.channel && 'registered' in o) e.registered = !!o.registered; },
  deletePBXObject(o) { drawn = drawn.filter((e) => e.channel !== o.channel); },
};
const respond = (changes) => desktop.manejarRespuestaStatus.call(self, { estadoClienteHash: 'h', pbxchanges: changes });
const render = () => { while (afterRender.length) afterRender.shift()(); };
const read = () => [counters['.Count-Registered'].textContent, counters['.Count-NotRegistered'].textContent].map(String);
const phone = (n, area, reg) => ({ changetype: 'create', objtype: 'phones', channel: 'PJSIP/' + n, current_area: area, registered: reg });

const res = {};
respond([phone(101, 'Extension', true), phone(102, 'Extension', false), phone(103, 'Area1', false)]);
render();
res.afterLoad = read();
respond([{ changetype: 'delete', objtype: 'phones', channel: 'PJSIP/102' }]);
render();
res.afterDelete = read();
respond([{ changetype: 'update', objtype: 'phones', channel: 'PJSIP/103', current_area: 'Area1', registered: true }]);
render();
res.afterRegister = read();
process.stdout.write(JSON.stringify(res));
NODE;

$node = trim((string)shell_exec('command -v node 2>/dev/null'));
if ($node === '') {
    echo "SKIP: node is not installed (the panel JavaScript is not executed)\n";
} else {
    $proc = proc_open(array($node, '-', $jsPath), array(0 => array('pipe', 'r'), 1 => array('pipe', 'w'), 2 => array('pipe', 'w')), $pipes);
    fwrite($pipes[0], $harness);
    fclose($pipes[0]);
    $out = stream_get_contents($pipes[1]);
    $err = stream_get_contents($pipes[2]);
    $rc = proc_close($proc);
    $res = json_decode($out, TRUE);
    check($rc === 0 && is_array($res), 'javascript.js runs under the jQuery and Ember stubs', trim($err));
    if (is_array($res)) {
        check($res['afterLoad'] === array('1', '2'),
            'counters show online and offline numbers once the first status response is drawn, without a timer',
            json_encode($res['afterLoad']));
        check($res['afterDelete'] === array('1', '1'),
            'a deleted extension is no longer counted', json_encode($res['afterDelete']));
        check($res['afterRegister'] === array('2', '0'),
            'an extension that registers (also inside an area) moves to the online counter when drawn',
            json_encode($res['afterRegister']));
    }
}

echo $fails === 0 ? "RESULT: all passed\n" : "RESULT: $fails failed\n";
exit($fails === 0 ? 0 : 1);
