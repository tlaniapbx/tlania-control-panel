<?php
/*
  vim: set expandtab tabstop=4 softtabstop=4 shiftwidth=4:
  Codificación: UTF-8
  +----------------------------------------------------------------------+
  | Issabel version 4.0                                                  |
  | http://www.issabel.org                                               |
  +----------------------------------------------------------------------+
  | Copyright (c) 2021 Issabel Foundation                                |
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
  | Autores: Alex Villacís Lasso <a_villacis@palosanto.com>              |
  +----------------------------------------------------------------------+
  $Id: paloServerSentEvents.class.php, Thu 20 May 2021 08:46:04 AM EDT, nicolas@issabel.com
*/
require_once 'libs/misc.lib.php';
require_once 'libs/paloSantoJSON.class.php';

/**
 * Event stream (Server-sent Events) or long-poll response for a monitor that
 * implements paloInterfaceSSE.
 *
 * Session handling (php-fpm, PHP 8.5): the request session is read once and
 * closed before anything is streamed, so the session lock is never held while
 * waiting for events. While streaming, the session is re-read periodically
 * with session_start(['read_and_close' => TRUE]) to notice a shutdown request
 * (finalizarEscucha) or a logout, and it is opened for writing only for the
 * instant needed to store the client state. Cookies and cache limiter headers
 * are disabled for those re-opens before the first byte is sent, so they never
 * raise "headers already sent" warnings.
 *
 * The client state lives only in the session. The request carries just the
 * hash of that state (clientstatehash, or the Last-Event-ID header that the
 * browser sends back when an EventSource reconnects); a state sent by the
 * client is never used.
 *
 * A stream ends after a bounded time (MAX_STREAM_SECONDS) so the browser
 * reconnects and the php-fpm worker is released; a closed tab is detected by
 * periodic SSE comments and ends the loop, closing the monitor (AMI) through
 * its shutdown().
 */
class paloServerSentEvents
{
    // Longest time a single request keeps streaming or long-polling
    const MAX_STREAM_SECONDS = 120;

    // Interval between SSE comments that detect a closed connection
    const HEARTBEAT_SECONDS = 15;

    // Interval between session re-reads (shutdown request, logout)
    const SESSION_CHECK_SECONDS = 1;

    private $_implementation;
    private $_module_name;
    private $_maxStreamSeconds = self::MAX_STREAM_SECONDS;
    private $_heartbeatSeconds = self::HEARTBEAT_SECONDS;
    private $_sessionCheckSeconds = self::SESSION_CHECK_SECONDS;
    private $_sessionReopen = FALSE;    // session can be re-read after output
    private $_sessionUser = NULL;       // authenticated user at request start
    private $_lastOutput = 0;

    /**
     * @param string        $module_name  key of the module state in $_SESSION
     * @param string|object $implClass    paloInterfaceSSE implementation
     * @param array         $options      optional limits, in seconds:
     *                                    max_seconds, heartbeat_seconds,
     *                                    session_check_seconds
     */
    function __construct($module_name, $implClass, $options = array())
    {
        $this->_module_name = $module_name;
        if (is_object($implClass)) {
            $this->_implementation = $implClass;
        } else {
            $this->_implementation = new $implClass;
        }
        if (is_array($options)) {
            if (isset($options['max_seconds']) && is_numeric($options['max_seconds']) && $options['max_seconds'] > 0)
                $this->_maxStreamSeconds = (float)$options['max_seconds'];
            if (isset($options['heartbeat_seconds']) && is_numeric($options['heartbeat_seconds']) && $options['heartbeat_seconds'] > 0)
                $this->_heartbeatSeconds = (float)$options['heartbeat_seconds'];
            if (isset($options['session_check_seconds']) && is_numeric($options['session_check_seconds']) && $options['session_check_seconds'] >= 0)
                $this->_sessionCheckSeconds = (float)$options['session_check_seconds'];
        }
    }

    function handle()
    {
        // A closed tab must still end the loop and run shutdown() (AMI logoff)
        ignore_user_abort(TRUE);
        set_time_limit(0);
        $deadline = microtime(TRUE) + $this->_maxStreamSeconds;

        // Read everything needed from the session, then release its lock
        $sesion = $this->_moduleSession();
        $estadoCliente = (isset($sesion['estadoCliente']) && is_array($sesion['estadoCliente']))
            ? $sesion['estadoCliente'] : NULL;
        $hashSesion = (isset($sesion['estadoClienteHash']) && is_string($sesion['estadoClienteHash']))
            ? $sesion['estadoClienteHash'] : NULL;
        $this->_sessionUser = (isset($_SESSION['issabel_user']) && is_string($_SESSION['issabel_user']))
            ? $_SESSION['issabel_user'] : NULL;
        $this->_releaseSession();

        // Modo a funcionar: Long-Polling, o Server-sent Events
        $sModoEventos = getParameter('serverevents');
        $bSSE = (!is_null($sModoEventos) && $sModoEventos);

        /* Hash of the state the client holds. A reconnecting EventSource
         * repeats its original URL, so the hash of the last event it received
         * comes in the Last-Event-ID header instead. */
        $estadoHash = getParameter('clientstatehash');
        if ($bSSE && isset($_SERVER['HTTP_LAST_EVENT_ID']) && is_string($_SERVER['HTTP_LAST_EVENT_ID'])
            && preg_match('/^[0-9a-f]{32}$/D', $_SERVER['HTTP_LAST_EVENT_ID']))
            $estadoHash = $_SERVER['HTTP_LAST_EVENT_ID'];

        if ($bSSE) {
            Header('Content-Type: text/event-stream');
            Header('Cache-Control: no-cache');
            Header('X-Accel-Buffering: no');
            $this->_printflush("retry: 1\n");
        } else {
            Header('Content-Type: application/json');
        }

        // Verificar hash correcto
        if (!is_string($estadoHash) || is_null($estadoCliente) || is_null($hashSesion)
            || !hash_equals($hashSesion, $estadoHash)) {
            $jsonResponse = array('estadoClienteHash' => 'mismatch');
            if (is_string($estadoHash) && preg_match('/^[0-9a-f]{32}$/D', $estadoHash))
                $jsonResponse['hashRecibido'] = $estadoHash;
            if ($bSSE) $this->_printflush("retry: 5000\n");
            $this->_jsonflush($bSSE, $jsonResponse);
            return;
        }

        $jsonResponse = $this->_implementation->createEmptyResponse();
        $bKeepListening = $this->_implementation->findInitialStateDifferences($estadoCliente, $jsonResponse);
        if (!$bKeepListening) {
            if ($this->_flushState($bSSE, $estadoCliente, $jsonResponse))
                $this->_implementation->shutdown();
            else $this->_stopStream($bSSE, 'shutdown');
            return;
        }

        $this->_implementation->setupBeforeEventLoop();
        $iTimeoutPoll = $this->_suggestEventTimeout();
        $fUltimaRevision = microtime(TRUE);
        do {
            $this->_implementation->setupBeforeEventWait();

            // Se inicia espera larga con el navegador...
            $fInicio = microtime(TRUE);
            $fFin = min($deadline, $fInicio + $iTimeoutPoll);
            while (connection_status() == CONNECTION_NORMAL
                && $this->_implementation->isEmptyResponse($jsonResponse)
                && microtime(TRUE) < $fFin) {

                if (!$this->_implementation->waitForEvents()) {
                    $jsonResponse['error'] = $this->_implementation->getErrMsg();
                    $this->_jsonflush($bSSE, $jsonResponse);
                    $this->_implementation->shutdown();
                    return;
                }

                // Shutdown request, logout or state replaced by another request
                if (microtime(TRUE) - $fUltimaRevision >= $this->_sessionCheckSeconds) {
                    $fUltimaRevision = microtime(TRUE);
                    $sMotivo = $this->_checkSession($estadoCliente);
                    if (!is_null($sMotivo)) {
                        $this->_stopStream($bSSE, $sMotivo);
                        return;
                    }
                }

                $bKeepListening = $this->_implementation->findEventStateDifferences($estadoCliente, $jsonResponse);

                // SSE comment: detects a closed tab while nothing changes
                if ($bSSE && $this->_implementation->isEmptyResponse($jsonResponse)
                    && microtime(TRUE) - $this->_lastOutput >= $this->_heartbeatSeconds)
                    $this->_printflush(": keepalive\n\n");
            }
            if (connection_status() != CONNECTION_NORMAL) break;

            if (!$this->_flushState($bSSE, $estadoCliente, $jsonResponse)) {
                $this->_stopStream($bSSE, 'shutdown');
                return;
            }

            $jsonResponse = $this->_implementation->createEmptyResponse();
        } while ($bSSE && $bKeepListening && connection_status() == CONNECTION_NORMAL
            && microtime(TRUE) < $deadline);

        /* Reaching the deadline just ends the response: the EventSource
         * reconnects at once (retry: 1) with the last event id, and the
         * long-poll client issues its next request. */
        $this->_implementation->shutdown();
    }

    private function _suggestEventTimeout()
    {
        return 2 * 60;
    }

    /**
     * Store the client state in the session and send the response with the
     * hash of that state. Returns FALSE when a shutdown was requested or the
     * session is gone, in which case nothing is sent.
     */
    private function _flushState($bSSE, $estadoCliente, $jsonResponse)
    {
        $estadoHash = $this->_storeState($estadoCliente);
        if (is_null($estadoHash)) return FALSE;
        $jsonResponse['estadoClienteHash'] = $estadoHash;
        $this->_jsonflush($bSSE, $jsonResponse, $estadoHash);
        return TRUE;
    }

    private function _stopStream($bSSE, $sMotivo)
    {
        if ($bSSE) $this->_printflush("retry: 5000\n");
        $jsonResponse = $this->_implementation->createEmptyResponse();
        $jsonResponse['estadoClienteHash'] = $sMotivo;
        $this->_jsonflush($bSSE, $jsonResponse);
        $this->_implementation->shutdown();
    }

    private function _jsonflush($bSSE, $jsonResponse, $sEventId = NULL)
    {
        $json = new Services_JSON();
        $r = $json->encode($jsonResponse);
        if ($bSSE)
            $this->_printflush((is_null($sEventId) ? '' : "id: $sEventId\n")."data: $r\n\n");
        else $this->_printflush($r);
    }

    private function _printflush($s)
    {
        print $s;
        if (ob_get_level() > 0) ob_flush();
        flush();
        $this->_lastOutput = microtime(TRUE);
    }

    /* ------------------------------------------------------ session access */

    private function _moduleSession()
    {
        return (isset($_SESSION[$this->_module_name]) && is_array($_SESSION[$this->_module_name]))
            ? $_SESSION[$this->_module_name] : array();
    }

    /**
     * Close the request session (writing what the caller changed) and prepare
     * later re-opens: once output starts, session_start() may neither send a
     * cookie nor cache headers, and its ini settings cannot change any more.
     */
    private function _releaseSession()
    {
        if (session_status() == PHP_SESSION_ACTIVE) session_write_close();
        $this->_sessionReopen = (session_status() == PHP_SESSION_NONE
            && session_id() != '' && !headers_sent()
            && ini_set('session.use_cookies', '0') !== FALSE
            && ini_set('session.use_trans_sid', '0') !== FALSE
            && ini_set('session.cache_limiter', '') !== FALSE);
    }

    /**
     * Re-read the session without locking it. Returns NULL to keep listening,
     * or the reason ('shutdown', 'invalidated') to end the stream.
     */
    private function _checkSession(&$estadoCliente)
    {
        if (!$this->_sessionReopen) return NULL;
        if (!session_start(array('read_and_close' => TRUE))) return NULL;
        if (!$this->_sessionValid()) return 'shutdown';
        $sesion = $this->_moduleSession();
        if (!empty($sesion['finalizarEscucha'])) return 'shutdown';
        if (isset($sesion['estadoCliente'])
            && $this->_implementation->checkInvalidatedWait($estadoCliente, $sesion['estadoCliente']))
            return 'invalidated';
        return NULL;
    }

    /**
     * Store the client state in the session, holding its lock only for the
     * write. Returns the hash of the state, or NULL when a shutdown was
     * requested or the session no longer belongs to the user.
     */
    private function _storeState($estadoCliente)
    {
        $estadoHash = md5(serialize($estadoCliente));
        if (!$this->_sessionReopen) {
            // No session to write to (or headers sent before handle())
            $_SESSION[$this->_module_name]['estadoCliente'] = $estadoCliente;
            $_SESSION[$this->_module_name]['estadoClienteHash'] = $estadoHash;
            return $estadoHash;
        }
        if (!session_start()) return $estadoHash;
        if (!$this->_sessionValid() || !empty($_SESSION[$this->_module_name]['finalizarEscucha'])) {
            session_abort();
            return NULL;
        }
        $_SESSION[$this->_module_name]['estadoCliente'] = $estadoCliente;
        $_SESSION[$this->_module_name]['estadoClienteHash'] = $estadoHash;
        session_write_close();
        return $estadoHash;
    }

    // The session still holds the module state and the user that started it
    private function _sessionValid()
    {
        if (!isset($_SESSION[$this->_module_name]) || !is_array($_SESSION[$this->_module_name]))
            return FALSE;
        if (!is_null($this->_sessionUser)
            && (!isset($_SESSION['issabel_user']) || $_SESSION['issabel_user'] !== $this->_sessionUser))
            return FALSE;
        return TRUE;
    }

    static function generarEstadoHash($module_name, $estadoCliente)
    {
        $estadoHash = md5(serialize($estadoCliente));
        $_SESSION[$module_name]['estadoCliente'] = $estadoCliente;
        $_SESSION[$module_name]['estadoClienteHash'] = $estadoHash;
        $_SESSION[$module_name]['finalizarEscucha'] = FALSE;

        return $estadoHash;
    }
}
