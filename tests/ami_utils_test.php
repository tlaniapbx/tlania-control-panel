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
 * Acciones de llamada de paloControlPanelUtils contra respuestas AMI grabadas de Asterisk 24:
 * mapeo de argumentos de Originate (CallerID en la cabecera CallerID),
 * cadena de marcación ausente, coincidencia exacta de canal en colgar, validación de resetQueueStats()
 * y QueueReset, getQueueStats() a partir de QueueStatus.
 *
 * Ejecutar: php tests/ami_utils_test.php
 */
require __DIR__.'/fixtures/ami/harness.php';
require_once 'paloControlPanelUtils.class.php';

// Utils con un AMI guionado; devuelve array($utils, $ami, $asteriskEnd)
function scripted_utils($fixture)
{
    list($ami, $asterisk) = ami_pair('ScriptedAMI');
    $ami->asteriskEnd = $asterisk;
    $ami->script = ami_script($fixture);
    $u = new paloControlPanelUtils();
    $u->setAMI($ami);
    return array($u, $ami, $asterisk);
}

function find_action($actions, $name)
{
    foreach ($actions as $a) if (isset($a['Action']) && $a['Action'] == $name) return $a;
    return NULL;
}

guarded('Originate mapping', function () {
    list($u, $ami, $ast) = scripted_utils('utils_originate.ami');
    check_equal(TRUE, $u->callExtension('100', '200'), 'callExtension succeeds');
    $o = find_action(parse_actions(asterisk_read($ast)), 'Originate');
    check(!is_null($o), 'Originate sent');
    check_equal('PJSIP/100', $o['Channel'] ?? NULL, 'Originate Channel is the AstDB dial string');
    check_equal('200', $o['Exten'] ?? NULL, 'Originate Exten is the target');
    check_equal('from-internal', $o['Context'] ?? NULL, 'Originate Context');
    check_equal('"Alice" <100>', $o['CallerID'] ?? NULL, 'CallerID goes in the CallerID header');
    check(!isset($o['Account']), 'nothing in the Account header');
    check_equal('true', $o['Async'] ?? NULL, 'Originate is async');
});

guarded('missing dial string', function () {
    list($u, $ami, $ast) = scripted_utils('utils_dial_missing.ami');
    check_equal(FALSE, $u->callExtension('555', '200'), 'callExtension fails without DEVICE/<ext>/dial');
    check(is_string($u->errMsg) && $u->errMsg !== '', 'errMsg set');
    check(is_null(find_action(parse_actions(asterisk_read($ast)), 'Originate')), 'no Originate with a NULL channel');
});

guarded('input validation', function () {
    $u = new paloControlPanelUtils();
    check_equal(FALSE, $u->callExtension("100\n", '200'), 'source with trailing newline rejected (/D)');
    check_equal(FALSE, $u->callExtension('100', "200\r\nAction: Command"), 'target with CR/LF rejected');
    check_equal(FALSE, $u->hangupExtension('1x'), 'hangup target validated');
    check_equal('Invalid target for call', $u->errMsg, 'errMsg names the invalid target');
});

guarded('hangup exact match', function () {
    list($u, $ami, $ast) = scripted_utils('utils_hangup.ami');
    check_equal(TRUE, $u->hangupExtension('10'), 'hangupExtension(10) succeeds');
    $h = find_action(parse_actions(asterisk_read($ast)), 'Hangup');
    check_equal('PJSIP/10-0000000c', $h['Channel'] ?? NULL, 'hangs up PJSIP/10-*, not PJSIP/100-*');

    list($u, $ami, $ast) = scripted_utils('utils_hangup_none.ami');
    check_equal(FALSE, $u->hangupExtension('10'), 'no channel of 10 when only 100 is up');
    check(is_null(find_action(parse_actions(asterisk_read($ast)), 'Hangup')), 'no Hangup sent for a prefix match');
});

guarded('resetQueueStats', function () {
    $u = new paloControlPanelUtils();
    foreach (array("8000\r\nAction: Command", '8000;rm', '', str_repeat('a', 65), "8000\n") as $bad) {
        $u->errMsg = '';
        check_equal(FALSE, $u->resetQueueStats($bad), 'invalid queue rejected: '.json_encode($bad));
        check($u->errMsg !== '', 'errMsg set for '.json_encode($bad));
    }
    list($u, $ami, $ast) = scripted_utils('utils_queue_reset.ami');
    check_equal(TRUE, $u->resetQueueStats('8000'), 'resetQueueStats(8000) succeeds');
    $r = find_action(parse_actions(asterisk_read($ast)), 'QueueReset');
    check_equal('8000', $r['Queue'] ?? NULL, 'QueueReset Queue header');
});

guarded('getQueueStats', function () {
    list($u, $ami, $ast) = scripted_utils('utils_queue_status.ami');
    $stats = $u->getQueueStats();
    check_equal(array(
        array(
            'Queue'     => '8000',
            'Completed' => 14,
            'Abandoned' => 3,
            'Members'   => array(
                array('Name' => 'Alice', 'Location' => '100', 'Status' => '2', 'Paused' => '1'),
                array('Name' => 'Bob', 'Location' => '101', 'Status' => '1', 'Paused' => '0'),
            ),
        ),
    ), $stats, 'queue stats shape, default queue and Agent/ member skipped, sorted by Location');
});

finish();
