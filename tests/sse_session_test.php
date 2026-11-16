<?php
/*
 * Regression test for the control_panel event stream (paloServerSentEvents)
 * on PHP 8.5 under php-fpm.
 *
 * Covered:
 *  - The request session is closed before the monitor runs and stays
 *    unlocked while waiting for events.
 *  - A stream (SSE or long-poll) ends after a bounded time, stores the
 *    client state in the session and sends its hash as the event id.
 *  - A shutdown request (finalizarEscucha) or a logout written to the session
 *    by another request stops the stream, closing the monitor.
 *  - A closed connection (closed tab) ends the loop and closes the monitor.
 *  - The client state comes only from the session: a "clientstate" sent by
 *    the request is never used; the hash may come from Last-Event-ID.
 *  - No PHP warnings, notices or deprecations (E_ALL), no files created in
 *    the system temp dir, no fixed /tmp paths in the SSE classes.
 *
 * Every scenario runs in its own PHP process (one request each), with the
 * output going straight to stdout as under php-fpm (output_buffering=0), a
 * real PHP session backed by an in-memory save handler, and a fake status
 * source instead of Asterisk. Services_JSON comes from the framework checkout
 * next to this repository when present.
 *
 * Usage: php tests/sse_session_test.php
 *        PANEL_REPO=<other checkout> php tests/sse_session_test.php
 * Prints one PASS/FAIL line per assertion; exits 1 when any assertion fails.
 * Scratch state lives in a fresh directory under the system temp dir,
 * removed at exit.
 */

const SSE_SID = 'ssetestsession0123456789ab';
const SSE_MODULE = 'control_panel';

if (getenv('SSE_CHILD') !== FALSE) {
    sse_child_setup();
    sse_child(getenv('SSE_CHILD'));
    exit(0);
}

/* ================================================================ parent */

$repo = getenv('PANEL_REPO') ? rtrim(getenv('PANEL_REPO'), '/') : dirname(__DIR__);
$libs = "$repo/control_panel/libs";
$framework = dirname(dirname(__DIR__)).'/framework/framework/html';
$scratch = rtrim(sys_get_temp_dir(), '/').'/panel-sse-'.bin2hex(random_bytes(6));
mkdir($scratch, 0700);
mkdir("$scratch/tmp", 0700);           // sys_temp_dir of every request
mkdir("$scratch/fakelibs/libs", 0700, TRUE);
register_shutdown_function(function () use ($scratch) {
    exec('rm -rf '.escapeshellarg($scratch));
});

// Framework stand-ins, found through include_path as libs/*.php
file_put_contents("$scratch/fakelibs/libs/misc.lib.php", '<?php
if (!function_exists("getParameter")) {
    function getParameter($p) {
        if (isset($_POST[$p])) return $_POST[$p];
        if (isset($_GET[$p])) return $_GET[$p];
        return null;
    }
}
');
$json = is_file("$framework/libs/JSON.php") ? var_export("$framework/libs/JSON.php", TRUE) : 'NULL';
file_put_contents("$scratch/fakelibs/libs/paloSantoJSON.class.php", '<?php
$f = '.$json.';
if (!is_null($f)) require_once $f;
if (!class_exists("Services_JSON")) { class Services_JSON { function encode($v) { return json_encode($v); } } }
');

$failures = 0;
function check($name, $ok, $detail = '')
{
    global $failures;
    echo ($ok ? 'PASS' : 'FAIL').": $name".((!$ok && $detail !== '') ? "\n  $detail" : '')."\n";
    if (!$ok) $failures++;
}

/**
 * Run one scenario as its own request. $closeAfter: close the stdout pipe
 * once that string was received (browser tab closed). Returns
 * array(stdout, observations or NULL, killed).
 */
function run_request($scenario, $timeout = 15, $closeAfter = NULL)
{
    global $scratch, $libs;
    $obs = "$scratch/obs-$scenario.json";
    @unlink($obs);
    $cmd = array(PHP_BINARY, '-n',
        '-d', 'sys_temp_dir='."$scratch/tmp",
        '-d', 'output_buffering=0',
        '-d', 'implicit_flush=0',
        '-d', 'display_errors=stderr',
        '-d', 'session.serialize_handler=php_serialize',
        '-d', 'session.use_cookies=1',
        '-d', 'session.use_only_cookies=1',
        '-d', 'session.cache_limiter=nocache',
        '-d', 'include_path='."$scratch/fakelibs",
        __FILE__);
    $env = array('SSE_CHILD' => $scenario, 'SSE_OBS' => $obs, 'SSE_LIBS' => $libs,
        'PATH' => getenv('PATH'));
    $proc = proc_open($cmd, array(0 => array('pipe', 'r'), 1 => array('pipe', 'w'), 2 => array('pipe', 'w')),
        $pipes, NULL, $env);
    fclose($pipes[0]);
    stream_set_blocking($pipes[1], FALSE);
    stream_set_blocking($pipes[2], FALSE);
    $out = ''; $err = ''; $killed = FALSE; $stdoutOpen = TRUE;
    $end = microtime(TRUE) + $timeout;
    while (TRUE) {
        $st = proc_get_status($proc);
        if ($stdoutOpen) $out .= (string)stream_get_contents($pipes[1]);
        $err .= (string)stream_get_contents($pipes[2]);
        if (!$st['running']) break;
        if ($stdoutOpen && !is_null($closeAfter) && strpos($out, $closeAfter) !== FALSE) {
            fclose($pipes[1]);
            $stdoutOpen = FALSE;
        }
        if (microtime(TRUE) > $end) {
            proc_terminate($proc, 9);
            $killed = TRUE;
            break;
        }
        usleep(20000);
    }
    if ($stdoutOpen) { $out .= (string)stream_get_contents($pipes[1]); fclose($pipes[1]); }
    $err .= (string)stream_get_contents($pipes[2]);
    fclose($pipes[2]);
    proc_close($proc);
    $o = is_file($obs) ? json_decode(file_get_contents($obs), TRUE) : NULL;
    if (is_array($o) && trim($err) !== '') $o['messages'][] = 'stderr: '.trim($err);
    if (!is_array($o) && trim($err) !== '') echo "  [$scenario stderr] ".trim($err)."\n";
    return array($out, $o, $killed);
}

function sse_events($out)
{
    $ev = array();
    foreach (explode("\n\n", $out) as $block) {
        $id = NULL; $data = NULL;
        foreach (explode("\n", $block) as $l) {
            if (strpos($l, 'id: ') === 0) $id = substr($l, 4);
            if (strpos($l, 'data: ') === 0) $data = json_decode(substr($l, 6), TRUE);
        }
        if (!is_null($data)) $ev[] = array('id' => $id, 'data' => $data);
    }
    return $ev;
}

function common_checks($name, $o, $killed)
{
    check("$name: request finished on its own", !$killed && is_array($o),
        $killed ? 'killed after the test timeout' : 'no observations written');
    if (!is_array($o)) return FALSE;
    check("$name: no PHP warnings, notices or deprecations", count($o['messages']) == 0,
        implode("\n  ", $o['messages']));
    $tmp = array_diff(scandir($GLOBALS['scratch'].'/tmp'), array('.', '..'));
    check("$name: no files created in the system temp dir", count($tmp) == 0, implode(', ', $tmp));
    return TRUE;
}

// Bounded SSE stream with events
list($out, $o, $killed) = run_request('bounded_sse');
if (common_checks('bounded SSE stream', $o, $killed)) {
    check('bounded SSE stream: ends after the configured time', $o['elapsed'] >= 1.5 && $o['elapsed'] < 4,
        'elapsed '.$o['elapsed']);
    check('bounded SSE stream: monitor shut down (AMI closed)', $o['shutdown'] === 1, json_encode($o));
    check('bounded SSE stream: session closed before the monitor ran',
        $o['initial_status'] === PHP_SESSION_NONE && $o['initial_locked'] === FALSE, json_encode($o));
    check('bounded SSE stream: session never locked while waiting for events',
        $o['wait_active'] === 0 && $o['wait_locked'] === 0 && $o['waits'] > 0, json_encode($o));
    $ev = sse_events($out);
    $last = end($ev);
    check('bounded SSE stream: events sent', count($ev) >= 2, $out);
    check('bounded SSE stream: every event carries its state hash as id',
        count($ev) > 0 && count(array_filter($ev, function ($e) {
            return $e['id'] !== NULL && $e['id'] === $e['data']['estadoClienteHash'];
        })) == count($ev), $out);
    check('bounded SSE stream: session holds the state of the last event',
        $last && isset($o['store'][SSE_MODULE]['estadoClienteHash'])
        && $o['store'][SSE_MODULE]['estadoClienteHash'] === $last['id']
        && $o['store'][SSE_MODULE]['estadoCliente'] === $o['final_state'], json_encode($o['store']));
}

// Bounded long-poll request without events
list($out, $o, $killed) = run_request('bounded_poll');
if (common_checks('bounded long-poll', $o, $killed)) {
    check('bounded long-poll: answers after the configured time', $o['elapsed'] >= 1 && $o['elapsed'] < 4,
        'elapsed '.$o['elapsed']);
    $r = json_decode($out, TRUE);
    check('bounded long-poll: one JSON response with the state hash',
        is_array($r) && isset($r['estadoClienteHash']) && preg_match('/^[0-9a-f]{32}$/', $r['estadoClienteHash'])
        && $r['estadoClienteHash'] === $o['store'][SSE_MODULE]['estadoClienteHash'], $out);
    check('bounded long-poll: monitor shut down', $o['shutdown'] === 1, json_encode($o));
}

// Shutdown request from another request (pbxStatusShutdown)
list($out, $o, $killed) = run_request('shutdown_flag');
if (common_checks('shutdown request', $o, $killed)) {
    check('shutdown request: stream stops at once', $o['elapsed'] < 4, 'elapsed '.$o['elapsed']);
    $ev = sse_events($out);
    $last = end($ev);
    check('shutdown request: last event says shutdown', $last && $last['data']['estadoClienteHash'] === 'shutdown', $out);
    check('shutdown request: monitor shut down', $o['shutdown'] === 1, json_encode($o));
    check('shutdown request: the flag is not cleared by the stream',
        !empty($o['store'][SSE_MODULE]['finalizarEscucha']), json_encode($o['store']));
}

// Logout from another request (session data destroyed)
list($out, $o, $killed) = run_request('logout');
if (common_checks('logout', $o, $killed)) {
    check('logout: stream stops at once', $o['elapsed'] < 4, 'elapsed '.$o['elapsed']);
    $ev = sse_events($out);
    $last = end($ev);
    check('logout: last event says shutdown', $last && $last['data']['estadoClienteHash'] === 'shutdown', $out);
    check('logout: monitor shut down', $o['shutdown'] === 1, json_encode($o));
    check('logout: no client state written back', $o['store'] === array(), json_encode($o['store']));
}

// Browser tab closed: the stdout pipe is closed after the first bytes
list($out, $o, $killed) = run_request('closed_tab', 15, "retry: 1\n");
if (common_checks('closed tab', $o, $killed)) {
    check('closed tab: loop ends soon after the connection closed', $o['elapsed'] < 4, 'elapsed '.$o['elapsed']);
    check('closed tab: monitor shut down (AMI closed)', $o['shutdown'] === 1, json_encode($o));
}

// Client state sent by the request
list($out, $o, $killed) = run_request('forged_nohash', 10);
if (common_checks('forged state without hash', $o, $killed)) {
    check('forged state without hash: never reaches the monitor', count($o['seen']) == 0, json_encode($o['seen']));
    check('forged state without hash: answers mismatch', strpos($out, 'mismatch') !== FALSE, $out);
}
list($out, $o, $killed) = run_request('forged_withhash', 10);
if (common_checks('forged state with valid hash', $o, $killed)) {
    check('forged state with valid hash: the monitor gets the session state',
        count($o['seen']) == 1 && $o['seen'][0] === $o['session_state'], json_encode($o['seen']));
}
list($out, $o, $killed) = run_request('wrong_hash', 10);
if (common_checks('wrong hash', $o, $killed)) {
    check('wrong hash: mismatch without monitoring',
        count($o['seen']) == 0 && strpos($out, 'mismatch') !== FALSE, $out);
}

// EventSource reconnection: original URL hash, last event id in the header
list($out, $o, $killed) = run_request('reconnect', 10);
if (common_checks('EventSource reconnect', $o, $killed)) {
    check('EventSource reconnect: Last-Event-ID accepted, monitor gets the session state',
        strpos($out, 'mismatch') === FALSE && count($o['seen']) == 1 && $o['seen'][0] === $o['session_state'],
        $out.' '.json_encode($o['seen']));
}

// Static: no fixed /tmp paths, no debug files
foreach (array('paloServerSentEvents.class.php', 'paloInterfaceSSE.class.php') as $f) {
    $src = (string)@file_get_contents("$libs/$f");
    check("$f: no fixed /tmp path or debug file", $src !== '' && strpos($src, '/tmp') === FALSE
        && !preg_match('/file_put_contents\s*\(/', $src));
}

echo $failures ? "FAILED: $failures\n" : "OK\n";
exit($failures ? 1 : 0);

/* ================================================================= child */

function sse_child($scenario)
{
    error_reporting(E_ALL);
    $GLOBALS['obs'] = array('messages' => array(), 'seen' => array(), 'shutdown' => 0,
        'waits' => 0, 'wait_active' => 0, 'wait_locked' => 0,
        'initial_status' => NULL, 'initial_locked' => NULL);
    set_error_handler(function ($errno, $errstr, $errfile, $errline) {
        if (!(error_reporting() & $errno)) return TRUE;
        $GLOBALS['obs']['messages'][] = "$errstr at ".basename($errfile).":$errline";
        return TRUE;
    });

    $state = array('n' => 0, 'channels' => array('PJSIP/100-00000001' => 'Up'));
    $hash = md5(serialize($state));
    $config = array('max' => 10, 'events' => FALSE, 'hook' => NULL, 'keep' => TRUE);
    $_GET = array('menu' => SSE_MODULE, 'rawmode' => 'yes', 'action' => 'pbxStatus',
        'clientstatehash' => $hash, 'serverevents' => 'true');
    switch ($scenario) {
    case 'bounded_sse':
        $config['max'] = 2; $config['events'] = TRUE;
        break;
    case 'bounded_poll':
        $config['max'] = 1.5;
        unset($_GET['serverevents']);
        break;
    case 'shutdown_flag':
        $config['hook'] = function () {
            MemSessionHandler::modify(function ($s) { $s[SSE_MODULE]['finalizarEscucha'] = TRUE; return $s; });
        };
        break;
    case 'logout':
        $config['hook'] = function () { MemSessionHandler::modify(function ($s) { return NULL; }); };
        break;
    case 'closed_tab':
        break;
    case 'forged_nohash':
        unset($_GET['clientstatehash'], $_GET['serverevents']);
        $_GET['clientstate'] = array('n' => 99, 'channels' => array('forged' => 'x'));
        $config['keep'] = FALSE;
        break;
    case 'forged_withhash':
        unset($_GET['serverevents']);
        $_GET['clientstate'] = array('n' => 99, 'channels' => array('forged' => 'x'));
        $config['keep'] = FALSE;
        break;
    case 'wrong_hash':
        unset($_GET['serverevents']);
        $_GET['clientstatehash'] = md5('other');
        $config['keep'] = FALSE;
        break;
    case 'reconnect':
        $_GET['clientstatehash'] = md5(serialize(array()));   // hash of the page load
        $_SERVER['HTTP_LAST_EVENT_ID'] = $hash;
        $config['keep'] = FALSE;
        break;
    }
    $GLOBALS['obs']['session_state'] = $state;

    // Session as the framework index.php leaves it before the module runs
    MemSessionHandler::$data[SSE_SID] = serialize(array(
        'issabel_user' => 'admin',
        SSE_MODULE => array('estadoCliente' => $state, 'estadoClienteHash' => $hash, 'finalizarEscucha' => FALSE),
    ));
    session_set_save_handler(new MemSessionHandler(), TRUE);
    session_name('issabelSession');
    session_id(SSE_SID);
    session_start();

    $fake = new FakeStatusSource($config);
    $sse = new paloServerSentEvents(SSE_MODULE, $fake, array('max_seconds' => $config['max'],
        'heartbeat_seconds' => 0.3, 'session_check_seconds' => 0.2));
    $t = microtime(TRUE);
    $sse->handle();
    $GLOBALS['obs']['elapsed'] = round(microtime(TRUE) - $t, 2);
    $GLOBALS['obs']['final_state'] = $fake->state;
    $GLOBALS['obs']['store'] = MemSessionHandler::stored();
    file_put_contents(getenv('SSE_OBS'), json_encode($GLOBALS['obs']));
}

function sse_child_setup()
{
    $libs = getenv('SSE_LIBS');
    require_once "$libs/paloInterfaceSSE.class.php";
    require_once "$libs/paloServerSentEvents.class.php";

    class MemSessionHandler implements SessionHandlerInterface
    {
        public static $data = array();
        public static $locked = FALSE;

        public function open(string $path, string $name): bool { self::$locked = TRUE; return TRUE; }
        public function close(): bool { self::$locked = FALSE; return TRUE; }
        public function read(string $id): string|false { return isset(self::$data[$id]) ? self::$data[$id] : ''; }
        public function write(string $id, string $data): bool { self::$data[$id] = $data; return TRUE; }
        public function destroy(string $id): bool { unset(self::$data[$id]); return TRUE; }
        public function gc(int $max_lifetime): int|false { return 0; }

        // Change the stored session as another request (index.php) would
        static function modify(callable $fn)
        {
            $s = (isset(self::$data[SSE_SID]) && self::$data[SSE_SID] !== '') ? unserialize(self::$data[SSE_SID]) : array();
            $s = $fn($s);
            if (is_null($s)) unset(self::$data[SSE_SID]);
            else self::$data[SSE_SID] = serialize($s);
        }

        static function stored()
        {
            return (isset(self::$data[SSE_SID]) && self::$data[SSE_SID] !== '') ? unserialize(self::$data[SSE_SID]) : array();
        }
    }

    // Status source standing in for paloControlPanelStatus (no Asterisk)
    class FakeStatusSource extends paloInterfaceSSE
    {
        private $_cfg;
        public $state = NULL;

        function __construct($cfg) { $this->_cfg = $cfg; }
        function createEmptyResponse() { return array('pbxchanges' => array()); }
        function isEmptyResponse($r) { return count($r['pbxchanges']) == 0; }

        function findInitialStateDifferences(&$state, &$jsonResponse)
        {
            $GLOBALS['obs']['seen'][] = $state;
            $GLOBALS['obs']['initial_status'] = session_status();
            $GLOBALS['obs']['initial_locked'] = MemSessionHandler::$locked;
            $this->state = $state;
            if (!$this->_cfg['keep']) $jsonResponse['pbxchanges'][] = array('changetype' => 'update');
            return $this->_cfg['keep'];
        }

        function waitForEvents()
        {
            usleep(100000);
            $o =& $GLOBALS['obs'];
            $o['waits']++;
            if (session_status() == PHP_SESSION_ACTIVE) $o['wait_active']++;
            if (MemSessionHandler::$locked) $o['wait_locked']++;
            if ($o['waits'] == 5 && !is_null($this->_cfg['hook'])) call_user_func($this->_cfg['hook']);
            return TRUE;
        }

        function findEventStateDifferences(&$state, &$jsonResponse)
        {
            if ($this->_cfg['events'] && $GLOBALS['obs']['waits'] % 3 == 0) {
                $state['n']++;
                $jsonResponse['pbxchanges'][] = array('changetype' => 'update', 'n' => $state['n']);
            }
            $this->state = $state;
            return TRUE;
        }

        function shutdown() { $GLOBALS['obs']['shutdown']++; }
    }
}
