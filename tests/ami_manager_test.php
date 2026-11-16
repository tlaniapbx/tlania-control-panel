<?php
/*
 * AGI_AsteriskManager2 on PHP 8: CR/LF header injection rejected before
 * anything is written, array callbacks dispatched (no function_exists()
 * TypeError), Asterisk >= 14 Command output parsed, packets split across
 * reads, responses consumed in order, bounded wait for a response.
 *
 * Run: php tests/ami_manager_test.php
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
    // Two replies already queued: each action consumes one, in order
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

guarded('source checks', function () {
    $src = file_get_contents(PANEL_LIBS.'/AGI_AsteriskManager2.class.php');
    check(!preg_match('/assert\s*\(\s*[\'"]/', $src), 'no assert() with a string argument');
    check(strpos($src, '/tmp/') === FALSE, 'no fixed /tmp debug file');
});

finish();
