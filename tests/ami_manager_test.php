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
 * AGI_AsteriskManager2 en PHP 8: inyección de cabeceras CR/LF rechazada antes de que
 * se escriba nada, callbacks de arreglo despachados (sin TypeError de function_exists()),
 * salida de Command de Asterisk >= 14 analizada, paquetes divididos entre
 * lecturas, respuestas consumidas en orden, espera acotada de una respuesta.
 *
 * Ejecutar: php tests/ami_manager_test.php
 */
require __DIR__.'/fixtures/ami/harness.php';

class EventSink
{
    public $events = array();
    function onEvent($e, $params, $server, $port) { $this->events[] = $params; }
}

guarded('CR/LF rejection', function () {
    list($ami, $ast) = ami_pair();
    $bad = array(
        array('Hangup', array('Channel' => "PJSIP/100\r\nAction: Originate")),
        array('Hangup', array('Channel' => "PJSIP/100\nAction: Originate")),
        array('Hangup', array('Channel' => "PJSIP/100\rX")),
        array('QueueReset', array("Queue\r\nAction" => '8000')),
        array("Hangup\r\nAction: Command", array()),
    );
    foreach ($bad as $i => $req) {
        $r = $ami->send_request($req[0], $req[1]);
        check_equal('Error', is_array($r) ? $r['Response'] : NULL, "request $i with CR/LF returns Response: Error");
    }
    check_equal('', asterisk_read($ast), 'nothing written to Asterisk for rejected requests');
    check_equal('Error', $ami->Hangup("PJSIP/1\r\nAction: Logoff")['Response'], 'wrapper methods go through the same check');
});

guarded('event dispatch to array callback', function () {
    list($ami, $ast) = ami_pair();
    $sink = new EventSink();
    $ami->add_event_handler('Newchannel', array($sink, 'onEvent'));
    asterisk_write($ast, "Event: Newchannel\r\nChannel: PJSIP/100-00000001\r\nUniqueid: 1.1\r\n\r\n".
        "Event: Hangup\r\nChannel: PJSIP/100-00000001\r\n\r\n");
    for ($i = 0; $i < 5; $i++) { $ami->procesarActividad(0); $ami->procesarPaquetes(); }
    check_equal(1, count($sink->events), 'handled event dispatched once, unhandled one dropped');
    check_equal('PJSIP/100-00000001', $sink->events[0]['Channel'] ?? NULL, 'event fields parsed');
    check_equal(FALSE, $ami->process_event(array('Event' => 'Hangup')), 'no handler returns FALSE without TypeError');
});

guarded('packet split across reads', function () {
    list($ami, $ast) = ami_pair();
    $sink = new EventSink();
    $ami->add_event_handler('ContactStatus', array($sink, 'onEvent'));
    asterisk_write($ast, "Event: ContactStatus\r\nURI: sip:100@[2001:db8::1]:5060\r\nContactSt");
    $ami->procesarActividad(0); $ami->procesarPaquetes();
    check_equal(0, count($sink->events), 'incomplete packet is kept in the buffer');
    asterisk_write($ast, "atus: Reachable\r\nEndpointName: 100\r\n\r\n");
    $ami->procesarActividad(0); $ami->procesarPaquetes();
    check_equal('Reachable', $sink->events[0]['ContactStatus'] ?? NULL, 'packet completed by the next read');
    check_equal('sip:100@[2001:db8::1]:5060', $sink->events[0]['URI'] ?? NULL, 'value with colons kept whole');
});

guarded('Command output and response order', function () {
    list($ami, $ast) = ami_pair();
    // Dos respuestas ya en cola: cada acción consume una, en orden
    asterisk_write($ast,
        "Response: Success\r\nMessage: Command output follows\r\nOutput: Value: PJSIP/100\r\n\r\n".
        "Response: Success\r\nMessage: Command output follows\r\nOutput: line one\r\nOutput: \r\nOutput: line three\r\n\r\n");
    check_equal('PJSIP/100', $ami->database_get('DEVICE', '100/dial'), 'database_get parses Output: Value:');
    $r = $ami->Command('core show channels concise');
    check_equal('Follows', $r['Response'] ?? NULL, 'Command response marked Follows');
    check_equal("line one\n\nline three\n", $r['data'] ?? NULL, 'Output lines joined, empty line kept');
    check_equal(2, count(parse_actions(asterisk_read($ast))), 'two actions written');
});

guarded('legacy Follows response', function () {
    list($ami, $ast) = ami_pair();
    asterisk_write($ast, "Response: Follows\r\nPrivilege: Command\r\nValue: SIP/100\n--END COMMAND--\r\n\r\n");
    check_equal('SIP/100', $ami->database_get('DEVICE', '100/dial'), 'old --END COMMAND-- format still parsed');
});

guarded('bounded wait', function () {
    list($ami, $ast) = ami_pair();
    $ami->responseTimeout = 1;
    $t = microtime(TRUE);
    check_equal(NULL, $ami->send_request('Ping'), 'no response returns NULL');
    check(microtime(TRUE) - $t < 3, 'wait_response gives up after responseTimeout');
});

guarded('late reply never answers the next action', function () {
    list($ami, $ast) = ami_pair();
    $ami->responseTimeout = 1;
    // la primera acción agota su espera; su respuesta llega tarde
    check_equal(NULL, $ami->send_request('Ping'), 'first action times out');
    $sent = parse_actions(asterisk_read($ast));
    $id1 = $sent[0]['ActionID'] ?? '';
    check($id1 !== '', 'every action carries an ActionID');
    $id2 = preg_replace_callback('/(\d+)$/', function ($m) { return (string)($m[1] + 1); }, $id1);
    asterisk_write($ast, "Response: Success\r\nActionID: $id1\r\nPing: Pong\r\n\r\n".
        "Response: Success\r\nActionID: $id2\r\nMessage: reply of the second action\r\n\r\n");
    $r = $ami->send_request('CoreStatus');
    check_equal('reply of the second action', $r['Message'] ?? NULL, 'the second action gets its own reply, not the late one');
    $sent = parse_actions(asterisk_read($ast));
    check_equal($id2, $sent[0]['ActionID'] ?? NULL, 'ActionIDs are sequential per connection');
    // se conserva un ActionID dado por el llamador
    asterisk_write($ast, "Response: Success\r\nActionID: mine-7\r\nMessage: ok\r\n\r\n");
    $r = $ami->send_request('Ping', array('ActionID' => 'mine-7'));
    check_equal('ok', $r['Message'] ?? NULL, 'caller ActionID kept and matched');
});

guarded('source checks', function () {
    $src = file_get_contents(PANEL_LIBS.'/AGI_AsteriskManager2.class.php');
    check(!preg_match('/assert\s*\(\s*[\'"]/', $src), 'no assert() with a string argument');
    check(strpos($src, '/tmp/') === FALSE, 'no fixed /tmp debug file');
});

finish();
