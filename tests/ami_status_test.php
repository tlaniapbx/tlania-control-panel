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
 * paloControlPanelStatus contra tráfico AMI grabado de Asterisk 24: enumeración
 * de arranque (PJSIPShowContacts, CoreShowChannels, QueueStatus,
 * ConfbridgeListRooms/ConfbridgeList, ParkedCalls) y eventos de ejecución
 * (ContactStatus, BridgeEnter/BridgeLeave, ParkedCall/UnParkedCall,
 * ConfbridgeJoin/Leave, QueueCallerJoin/Leave).
 *
 * Ejecutar: php tests/ami_status_test.php
 */
require __DIR__.'/fixtures/ami/harness.php';
require_once 'AGI_AsteriskManager2.class.php';
require_once 'paloControlPanelStatus.class.php';

$GLOBALS['AMI_TEST_DB'] = array(
    array('FROM devices', array(
        array('channel' => 'PJSIP/100', 'tech' => 'pjsip', 'extension' => '100', 'description' => 'Alice'),
        array('channel' => 'PJSIP/101', 'tech' => 'pjsip', 'extension' => '101', 'description' => 'Bob'),
        array('channel' => 'PJSIP/102', 'tech' => 'pjsip', 'extension' => '102', 'description' => 'Carol'),
    )),
    array('FROM queues_config', array(array('extension' => '8000', 'description' => 'Sales'))),
    array('FROM meetme', array(array('extension' => '700', 'description' => 'Room 700'))),
    array('SHOW TABLES LIKE "parkplus"', array(array('Tables_in_asterisk' => 'parkplus'))),
    array('FROM parkplus', array(array('parkpos' => '71', 'numslots' => '8'))),
    array('FROM item_box', array()),
);
$GLOBALS['AMI_TEST_TRUNKS'] = array(array('1', 'PJSIP/trunk1'), array('2', 'PJSIP/trunk2'));

list($ami, $asterisk) = ami_pair('ScriptedAMI');
$ami->asteriskEnd = $asterisk;
$status = new paloControlPanelStatus($ami, new paloDB('asterisk'), new paloDB('panel'));
$status->enumTimeout = 3;
$actionid = 'paloControlPanelStatus-'.getmypid();

$ami->script = ami_script('status_startup.ami', array('ACTIONID' => $actionid));

// Valor en $path dentro de $a, o 'missing' cuando una clave no existe (se conserva NULL)
function at($a, $path)
{
    foreach ($path as $k) {
        if (!is_array($a) || !array_key_exists($k, $a)) return 'missing';
        $a = $a[$k];
    }
    return $a;
}

function pump($status, $asterisk, $fixture)
{
    global $ami;
    asterisk_write($asterisk, ami_fixture($fixture));
    // Lee y despacha todo lo ya escrito, sin esperas inactivas
    for ($i = 0; $i < 100; $i++) {
        if (!$ami->procesarPaquetes() && !$ami->procesarActividad(0)) break;
    }
    $state = array();
    $resp = $status->createEmptyResponse();
    $status->findEventStateDifferences($state, $resp);
    return $status->getInternalState();
}

$st = NULL;
guarded('startup enumeration', function () use ($status, &$st) {
    $client = array();
    $resp = $status->createEmptyResponse();
    check_equal(TRUE, $status->findInitialStateDifferences($client, $resp), 'startup returns TRUE (keep listening)');
    check(count($resp['pbxchanges']) > 0, 'startup produces pbxchanges');
    // el primer mensaje SSE lleva cada troncal de la tabla de troncales
    $trunks = array();
    foreach ($resp['pbxchanges'] as $c)
        if ($c['objtype'] == 'iptrunks' && $c['changetype'] == 'create') $trunks[] = $c['channel'];
    check_equal(array('PJSIP/trunk1', 'PJSIP/trunk2'), $trunks, 'startup pbxchanges create every trunk of the database');
    check_equal(array(), $GLOBALS['ami']->unexpected, 'startup sent only the scripted actions');
    check_equal(array(), $GLOBALS['ami']->script, 'startup consumed the whole script');
    $st = $status->getInternalState();
    if (getenv('AMI_TEST_DUMP')) var_export($st);
});

guarded('startup actions', function () use ($asterisk) {
    $sent = array();
    foreach (parse_actions(asterisk_read($asterisk)) as $a) $sent[] = $a['Action'];
    check(in_array('CoreShowChannels', $sent), 'startup uses CoreShowChannels');
    check(!in_array('Status', $sent), 'startup does not use Status');
    check(!in_array('SIPPeers', $sent), 'startup does not use SIPPeers');
    check(!in_array('MeetmeList', $sent), 'startup does not use MeetmeList');
    check(!in_array('DAHDIShowChannels', $sent), 'no DAHDIShowChannels without chan_dahdi');
    check(in_array('PJSIPShowContacts', $sent), 'startup uses PJSIPShowContacts');
    check(in_array('PJSIPShowRegistrationsOutbound', $sent), 'startup uses PJSIPShowRegistrationsOutbound');
    check(in_array('ConfbridgeListRooms', $sent) && in_array('ConfbridgeList', $sent),
        'startup uses ConfbridgeListRooms + ConfbridgeList');
});

if (is_array($st)) {
    $p = $st['phones'];
    check_equal(TRUE, $p['PJSIP/100']['registered'], 'PJSIP 100 registered from ContactList');
    check_equal('192.168.1.50', $p['PJSIP/100']['ip'], 'PJSIP 100 IP from contact URI');
    check_equal(2, $p['PJSIP/100']['NewMessages'], 'PJSIP 100 voicemail count');
    check_equal(TRUE, $p['PJSIP/101']['registered'], 'PJSIP 101 registered by its reachable second contact');
    check_equal('2001:db8::101', $p['PJSIP/101']['ip'], 'PJSIP 101 IPv6 contact address');
    check_equal(FALSE, $p['PJSIP/102']['registered'], 'PJSIP 102 without contacts is unregistered');
    check_equal(TRUE, $st['iptrunks']['PJSIP/trunk1']['registered'], 'PJSIP trunk with NonQualified static contact is up');
    check_equal('sip.provider.example', $st['iptrunks']['PJSIP/trunk1']['ip'], 'PJSIP trunk host');
    // troncal con registro saliente sin contacto calificado (Asterisk 24)
    check_equal(TRUE, $st['iptrunks']['PJSIP/trunk2']['registered'], 'PJSIP trunk registered by its outbound registration');
    check_equal('sip2.provider.example', $st['iptrunks']['PJSIP/trunk2']['ip'], 'outbound registration server host');

    $a100 = isset($p['PJSIP/100']['active']['PJSIP/100-00000001']) ? $p['PJSIP/100']['active']['PJSIP/100-00000001'] : NULL;
    check(!is_null($a100), 'active channel of 100 from CoreShowChannel');
    check_equal('PJSIP/trunk1-00000002', at($a100, array('BridgedChannel')), 'startup BridgeId pairs 100 with the trunk');
    check(abs((time() - 65) - (at($a100, array('Since')))) <= 2, 'Since from Duration HH:MM:SS');
    // Exten de plan de marcado ("s") no se toma como destino: el cliente usa ConnectedLineNum
    check_equal(NULL, at($a100, array('Extension')), 'startup ignores the non-numeric dialplan Exten "s"');
    check_equal('5551234', at($st, array('iptrunks', 'PJSIP/trunk1', 'active', 'PJSIP/trunk1-00000002', 'Extension')),
        'startup keeps a numeric Exten');
    check_equal('*97', at($p, array('PJSIP/101', 'active', 'PJSIP/101-00000004', 'Extension')),
        'startup keeps a feature code Exten with *');
    check_equal(NULL, at($p, array('PJSIP/102', 'active', 'PJSIP/102-00000003', 'Extension')),
        'startup ignores the non-numeric Exten STARTMEETME');
    check_equal('PJSIP/100-00000001',
        at($st, array('iptrunks', 'PJSIP/trunk1', 'active', 'PJSIP/trunk1-00000002', 'BridgedChannel')),
        'trunk side bridged to 100');
    check_equal(NULL, at($p, array('PJSIP/102', 'active', 'PJSIP/102-00000003', 'BridgedChannel')),
        'conference channel is not shown as a bridged pair');

    check_equal(array('PJSIP/101'), $st['queues']['8000']['members'], 'queue member by Interface, Agent/ dropped');
    check(isset($st['conferences']['700']['callers']['PJSIP/102-00000003']), 'ConfbridgeList member in room 700');
    check_equal(NULL, $st['parkinglots'][71]['Channel'], 'parking space 71 empty at startup');
}

guarded('ContactStatus', function () use ($status, $asterisk) {
    $st = pump($status, $asterisk, 'events_contacts.ami');
    check_equal(FALSE, $st['phones']['PJSIP/100']['registered'], 'ContactStatus Removed unregisters 100');
    check_equal(NULL, $st['phones']['PJSIP/100']['ip'], 'ContactStatus Removed clears IP');
    check_equal(TRUE, $st['phones']['PJSIP/102']['registered'], 'ContactStatus Created/Reachable registers 102');
    check_equal('192.168.1.77', $st['phones']['PJSIP/102']['ip'], 'ContactStatus IP for 102');
});

guarded('Registry (PJSIP outbound registration)', function () use ($status, $asterisk) {
    $st = pump($status, $asterisk, 'events_registry.ami');
    check_equal(FALSE, $st['iptrunks']['PJSIP/trunk2']['registered'], 'rejected outbound registration: trunk down');
    check_equal(NULL, $st['iptrunks']['PJSIP/trunk2']['ip'], 'no address while unregistered');
});

guarded('BridgeEnter/BridgeLeave', function () use ($status, $asterisk) {
    $st = pump($status, $asterisk, 'events_bridge_enter.ami');
    check_equal('PJSIP/102-00000006',
        at($st, array('phones', 'PJSIP/101', 'active', 'PJSIP/101-00000005', 'BridgedChannel')),
        'BridgeEnter links 101 to 102');
    check_equal('PJSIP/101-00000005',
        at($st, array('phones', 'PJSIP/102', 'active', 'PJSIP/102-00000006', 'BridgedChannel')),
        'BridgeEnter links 102 to 101');

    $st = pump($status, $asterisk, 'events_bridge_leave.ami');
    check_equal(NULL, at($st, array('phones', 'PJSIP/101', 'active', 'PJSIP/101-00000005', 'BridgedChannel')),
        'BridgeLeave unlinks the remaining channel');
    check_equal(NULL, at($st, array('phones', 'PJSIP/102', 'active', 'PJSIP/102-00000006', 'BridgedChannel')),
        'BridgeLeave unlinks the leaving channel');
});

guarded('Parking', function () use ($status, $asterisk) {
    $st = pump($status, $asterisk, 'events_park.ami');
    check_equal('PJSIP/trunk1-00000002', $st['parkinglots'][71]['Channel'], 'ParkedCall fills space 71 with ParkeeChannel');
    check_equal(45, $st['parkinglots'][71]['Timeout'], 'ParkingTimeout');
    $st = pump($status, $asterisk, 'events_unpark.ami');
    check_equal(NULL, $st['parkinglots'][71]['Channel'], 'UnParkedCall empties space 71');
});

guarded('ConfBridge', function () use ($status, $asterisk) {
    $st = pump($status, $asterisk, 'events_conf_join.ami');
    $c = $st['conferences']['700']['callers'];
    check(isset($c['PJSIP/101-00000009']), 'ConfbridgeJoin adds 101 to room 700');
    check_equal('101', at($c, array('PJSIP/101-00000009', 'CallerIDNum')), 'conference member caller id');
    $st = pump($status, $asterisk, 'events_conf_leave.ami');
    check(!isset($st['conferences']['700']['callers']['PJSIP/101-00000009']), 'ConfbridgeLeave removes 101 from room 700');
    check(isset($st['conferences']['700']['callers']['PJSIP/102-00000003']), 'other member stays in room 700');
});

guarded('Queue callers', function () use ($status, $asterisk) {
    $st = pump($status, $asterisk, 'events_queue_join.ami');
    $c = $st['queues']['8000']['callers'];
    check(isset($c['PJSIP/trunk1-0000000a']), 'QueueCallerJoin adds caller to queue 8000');
    check_equal(1, at($c, array('PJSIP/trunk1-0000000a', 'Position')), 'queue position');
    check_equal('ACME Corp', at($c, array('PJSIP/trunk1-0000000a', 'CallerIDName')), 'queue caller name');
    $st = pump($status, $asterisk, 'events_queue_leave.ami');
    check_equal(array(), $st['queues']['8000']['callers'], 'QueueCallerLeave removes caller');
});

finish();
