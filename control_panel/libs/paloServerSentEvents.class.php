<?php
/*
 * Tlania PBX
 * Open Source IP Telephony and Unified Communications
 * https://github.com/tlaniapbx
 * Based on Issabel 5
 *
 * Modifications Copyright (C) 2026 Evert Daniel Romero Garrido <tlaniapbx@gmail.com>
 * Modified for Tlania: first modification 2026-11-16, last modification 2026-11-21.
 *
 * SPDX-FileCopyrightText: Copyright (c) 2021 Issabel Foundation
 * SPDX-FileCopyrightText: Copyright (c) 2006 Palosanto Solutions S. A.
 * SPDX-FileCopyrightText: 2026 Evert Daniel Romero Garrido <tlaniapbx@gmail.com>
 * SPDX-License-Identifier: GPL-2.0-only
 */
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
 * Flujo de eventos (Server-sent Events) o respuesta long-poll para un monitor que
 * implementa paloInterfaceSSE.
 *
 * Manejo de sesión (php-fpm, PHP 8.5): la sesión de la petición se lee una vez y
 * se cierra antes de transmitir nada, de modo que el bloqueo de sesión nunca se mantiene mientras se
 * esperan eventos. Durante la transmisión, la sesión se vuelve a leer periódicamente
 * con session_start(['read_and_close' => TRUE]) para detectar una petición de apagado
 * (finalizarEscucha) o un cierre de sesión, y se abre para escritura solo durante el
 * instante necesario para guardar el estado del cliente. Las cookies y las cabeceras del limitador de caché
 * se desactivan para esas reaperturas antes de enviar el primer byte, de modo que nunca
 * generen advertencias "headers already sent".
 *
 * El estado del cliente vive solo en la sesión. La petición lleva únicamente el
 * hash de ese estado (clientstatehash, o la cabecera Last-Event-ID que el
 * navegador reenvía cuando un EventSource se reconecta); un estado enviado por el
 * cliente nunca se usa.
 *
 * Un flujo termina tras un tiempo acotado (MAX_STREAM_SECONDS) para que el navegador
 * se reconecte y se libere el worker de php-fpm; una pestaña cerrada se detecta mediante
 * comentarios SSE periódicos y termina el bucle, cerrando el monitor (AMI) mediante
 * su shutdown().
 */
class paloServerSentEvents
{
    // Tiempo máximo que una sola petición mantiene la transmisión o el long-polling
    const MAX_STREAM_SECONDS = 120;

    // Intervalo entre comentarios SSE que detectan una conexión cerrada
    const HEARTBEAT_SECONDS = 15;

    // Intervalo entre relecturas de la sesión (petición de apagado, cierre de sesión)
    const SESSION_CHECK_SECONDS = 1;

    private $_implementation;
    private $_module_name;
    private $_maxStreamSeconds = self::MAX_STREAM_SECONDS;
    private $_heartbeatSeconds = self::HEARTBEAT_SECONDS;
    private $_sessionCheckSeconds = self::SESSION_CHECK_SECONDS;
    private $_sessionReopen = FALSE;    // la sesión puede releerse después de la salida
    private $_sessionUser = NULL;       // usuario autenticado al inicio de la petición
    private $_lastOutput = 0;

    /**
     * @param string        $module_name  clave del estado del módulo en $_SESSION
     * @param string|object $implClass    implementación de paloInterfaceSSE
     * @param array         $options      límites opcionales, en segundos:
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
        // Una pestaña cerrada debe igualmente terminar el bucle y ejecutar shutdown() (logoff de AMI)
        ignore_user_abort(TRUE);
        set_time_limit(0);
        $deadline = microtime(TRUE) + $this->_maxStreamSeconds;

        // Lee de la sesión todo lo necesario y luego libera su bloqueo
        $sesion = $this->_moduleSession();
        $estadoCliente = (isset($sesion['estadoCliente']) && is_array($sesion['estadoCliente']))
            ? $sesion['estadoCliente'] : NULL;
        $hashSesion = (isset($sesion['estadoClienteHash']) && is_string($sesion['estadoClienteHash']))
            ? $sesion['estadoClienteHash'] : NULL;
        $this->_sessionUser = (isset($_SESSION['tlania_user']) && is_string($_SESSION['tlania_user']))
            ? $_SESSION['tlania_user'] : NULL;
        $this->_releaseSession();

        // Modo a funcionar: Long-Polling, o Server-sent Events
        $sModoEventos = getParameter('serverevents');
        $bSSE = (!is_null($sModoEventos) && $sModoEventos);

        /* Hash del estado que tiene el cliente. Un EventSource que se reconecta
         * repite su URL original, por lo que el hash del último evento recibido
         * llega en cambio en la cabecera Last-Event-ID. */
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

                // Petición de apagado, cierre de sesión o estado reemplazado por otra petición
                if (microtime(TRUE) - $fUltimaRevision >= $this->_sessionCheckSeconds) {
                    $fUltimaRevision = microtime(TRUE);
                    $sMotivo = $this->_checkSession($estadoCliente);
                    if (!is_null($sMotivo)) {
                        $this->_stopStream($bSSE, $sMotivo);
                        return;
                    }
                }

                $bKeepListening = $this->_implementation->findEventStateDifferences($estadoCliente, $jsonResponse);

                // Comentario SSE: detecta una pestaña cerrada mientras nada cambia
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

        /* Alcanzar el límite solo termina la respuesta: el EventSource
         * se reconecta de inmediato (retry: 1) con el último id de evento, y el
         * cliente long-poll emite su siguiente petición. */
        $this->_implementation->shutdown();
    }

    private function _suggestEventTimeout()
    {
        return 2 * 60;
    }

    /**
     * Guarda el estado del cliente en la sesión y envía la respuesta con el
     * hash de ese estado. Devuelve FALSE cuando se pidió un apagado o la
     * sesión ya no existe, en cuyo caso no se envía nada.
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

    /* ------------------------------------------------------ acceso a la sesión */

    private function _moduleSession()
    {
        return (isset($_SESSION[$this->_module_name]) && is_array($_SESSION[$this->_module_name]))
            ? $_SESSION[$this->_module_name] : array();
    }

    /**
     * Cierra la sesión de la petición (escribiendo lo que cambió el llamador) y prepara
     * reaperturas posteriores: una vez iniciada la salida, session_start() no puede enviar ni
     * cookie ni cabeceras de caché, y sus ajustes ini ya no pueden cambiar.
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
     * Vuelve a leer la sesión sin bloquearla. Devuelve NULL para seguir escuchando,
     * o el motivo ('shutdown', 'invalidated') para terminar el flujo.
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
     * Guarda el estado del cliente en la sesión, manteniendo su bloqueo solo durante la
     * escritura. Devuelve el hash del estado, o NULL cuando se pidió un apagado o
     * la sesión ya no pertenece al usuario.
     */
    private function _storeState($estadoCliente)
    {
        $estadoHash = md5(serialize($estadoCliente));
        if (!$this->_sessionReopen) {
            // No hay sesión donde escribir (o se enviaron cabeceras antes de handle())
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

    // La sesión aún conserva el estado del módulo y el usuario que lo inició
    private function _sessionValid()
    {
        if (!isset($_SESSION[$this->_module_name]) || !is_array($_SESSION[$this->_module_name]))
            return FALSE;
        if (!is_null($this->_sessionUser)
            && (!isset($_SESSION['tlania_user']) || $_SESSION['tlania_user'] !== $this->_sessionUser))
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
