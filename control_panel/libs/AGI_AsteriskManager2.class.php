<?php
/*
 * Non-blocking AMI client used by the operator panel. It extends the
 * phpagi-asmanager class shipped by issabelPBX, but implements its own
 * socket handling, packet parser and the AMI actions the panel uses, so
 * that the behaviour does not depend on the parent implementation.
 */
if (!class_exists('AGI_AsteriskManager', FALSE) &&
    file_exists('/var/lib/asterisk/agi-bin/phpagi-asmanager.php')) {
    require_once '/var/lib/asterisk/agi-bin/phpagi-asmanager.php';
}

if (!defined('AMI_PORT')) define('AMI_PORT', 5038);

class AGI_AsteriskManager2 extends AGI_AsteriskManager
{
    private $_txbuffer = '';
    private $_rxbuffer = '';
    private $_listaEventos = array();   // Eventos pendientes por procesar
    private $_responses = array();      // Respuestas recibidas aún no consumidas (FIFO)
    private $_actionSeq = 0;            // Sequence of the ActionIDs this connection assigns
    private $_debug = FALSE;
    private $_listCollect = NULL;       // Recolección en curso de list_request()
    private $_listSeq = 0;

    // Seconds to wait for the Response of an action before giving up
    public $responseTimeout = 10;

    private function debug($s)
    {
        if ($this->_debug) error_log('AGI_AsteriskManager2: '.$s);
    }

    function procesarActividad($iMaxTimeout = 1)
    {
        $bNuevosDatos = FALSE;
        $listoLeer = array();
        $listoEscribir = array();
        $listoErr = NULL;

        if (is_null($this->socket)) return FALSE;

        $listoLeer[] = $this->socket;
        if (strlen($this->_txbuffer) > 0) $listoEscribir[] = $this->socket;

        $iNumCambio = @stream_select($listoLeer, $listoEscribir, $listoErr, $iMaxTimeout);
        if ($iNumCambio === false) {
            // Interrupción, tal vez una señal
            $this->log("INFO: select() finaliza con fallo - señal pendiente?");
        } elseif ($iNumCambio > 0 || count($listoLeer) > 0 || count($listoEscribir) > 0) {
            if (in_array($this->socket, $listoEscribir)) {
                // Escribir lo más que se puede de los datos pendientes por mostrar
                $iBytesEscritos = @fwrite($this->socket, $this->_txbuffer);
                if ($iBytesEscritos === FALSE) {
                    $this->log("ERR: error al escribir datos");
                    fclose($this->socket);
                    $this->socket = NULL;
                    return TRUE;
                }
                $this->_txbuffer = substr($this->_txbuffer, $iBytesEscritos);
                $bNuevosDatos = TRUE;
            }
            if (in_array($this->socket, $listoLeer)) {
                // Leer datos de la conexión lista para leer
                $sNuevaEntrada = fread($this->socket, 128 * 1024);
                if ($sNuevaEntrada === FALSE || $sNuevaEntrada === '') {
                    if ($sNuevaEntrada === FALSE || feof($this->socket)) {
                        // Lectura vacía en EOF indica que se ha cerrado la conexión remotamente
                        fclose($this->socket);
                        $this->socket = NULL;
                    }
                } else {
                    $this->debug($sNuevaEntrada);
                    $this->_rxbuffer .= $sNuevaEntrada;
                    $this->_parsearPaquetes($this->_rxbuffer);
                }
                $bNuevosDatos = TRUE;
            }
        }

        return $bNuevosDatos;
    }

    function procesarPaquetes()
    {
        $bHayProcesados = FALSE;
        if ($this->hayPaquetes()) {
            $bHayProcesados = TRUE;
            $this->procesarPaquete();
        }
        return $bHayProcesados;
    }

    function disconnect($dontlogoff=NULL)
    {
        if (is_null($this->socket)) return;
        if (!$dontlogoff) $this->Logoff();
        if (!is_null($this->socket)) fclose($this->socket);
        $this->socket = NULL;
    }

    /**************************************************************************/

    // Separar flujo de datos en paquetes, devuelve número de bytes de paquetes aceptados
    private function _parsearPaquetes(&$sDatos)
    {
        $iLongInicial = strlen($sDatos);

        $listaPaquetes = $this->encontrarPaquetes($sDatos);
        $iLongFinal = strlen($sDatos);

        /* Paquetes Event se van a la lista de eventos. Los paquetes Response
         * se encolan en orden y se consumen uno por cada acción enviada. */
        foreach ($listaPaquetes as $paquete) {
            if (isset($paquete['Event'])) {
                $e = strtolower($paquete['Event']);
                if (!is_null($this->_listCollect) && isset($paquete['ActionID']) &&
                    $paquete['ActionID'] === $this->_listCollect['id']) {
                    if ($e == $this->_listCollect['complete'])
                        $this->_listCollect['done'] = TRUE;
                    else $this->_listCollect['events'][] = $paquete;
                    continue;
                }
                if (isset($this->event_handlers[$e]) || isset($this->event_handlers['*'])) {
                    $paquete['local_timestamp_received'] = microtime(TRUE);
                    $this->_listaEventos[] = $paquete;
                }
            } elseif (isset($paquete['Response'])) {
                $this->_responses[] = $paquete;
            } else {
                $this->log("ERR: el siguiente paquete no se reconoce como Event o Response: ".
                    print_r($paquete, 1));
            }
        }
        return $iLongInicial - $iLongFinal;
    }

    /**
     * Split the read buffer into complete AMI packets. Complete packets are
     * removed from $sDatos; a trailing incomplete packet stays in the buffer.
     *
     * Command output arrives (Asterisk >= 14) as "Output: <line>" headers and
     * is collected in $paquete['data'], with Response set to 'Follows' for
     * compatibility with phpagi-asmanager callers. The legacy "Response:
     * Follows ... --END COMMAND--" form is also accepted.
     */
    private function encontrarPaquetes(&$sDatos)
    {
        $listaPaquetes = array();
        $paquete = array();
        $iOffset = 0;           // Inicio de la siguiente línea no examinada
        $iInicioPaquete = 0;    // Inicio del paquete en construcción
        $iLen = strlen($sDatos);

        while ($iOffset < $iLen) {
            $iFin = strpos($sDatos, "\n", $iOffset);
            if ($iFin === FALSE) break; // Línea incompleta
            $s = rtrim(substr($sDatos, $iOffset, $iFin - $iOffset), "\r");
            $iOffset = $iFin + 1;

            if ($s === '') {
                // Se ha encontrado el final de un paquete
                if (count($paquete)) $listaPaquetes[] = $paquete;
                $paquete = array();
                $iInicioPaquete = $iOffset;
                continue;
            }

            $a = strpos($s, ':');
            if ($a === FALSE || $a == 0) continue;
            $sClave = substr($s, 0, $a);
            $sValor = (string)substr($s, $a + 1);
            if (substr($sValor, 0, 1) == ' ') $sValor = substr($sValor, 1);

            if ($sClave == 'Output') {
                if (!isset($paquete['data'])) $paquete['data'] = '';
                $paquete['data'] .= $sValor."\n";
                continue;
            }
            if ($sClave == 'Message' && $sValor == 'Command output follows') {
                if (!isset($paquete['data'])) $paquete['data'] = '';
                $paquete['Response'] = 'Follows';
                $paquete[$sClave] = $sValor;
                continue;
            }
            if ($sClave == 'Response' && $sValor == 'Follows' && !count($paquete)) {
                // Formato antiguo: texto libre hasta --END COMMAND--
                $iEnd = strpos($sDatos, "--END COMMAND--", $iOffset);
                if ($iEnd === FALSE) break; // Paquete incompleto
                $paquete['Response'] = 'Follows';
                $paquete['data'] = substr($sDatos, $iOffset, $iEnd - $iOffset);
                $iFin = strpos($sDatos, "\n", $iEnd);
                if ($iFin === FALSE) break;
                $iOffset = $iFin + 1;
                continue;
            }
            if (isset($paquete['Response']) && $paquete['Response'] == 'Follows' && $sClave == 'Response')
                continue;
            $paquete[$sClave] = $sValor;
        }

        $sDatos = (string)substr($sDatos, $iInicioPaquete);
        return $listaPaquetes;
    }

    // Preguntar si hay paquetes pendientes de procesar
    private function hayPaquetes() { return (count($this->_listaEventos) > 0); }

    // Procesar un solo paquete de la cola de paquetes
    private function procesarPaquete()
    {
        $paquete = array_shift($this->_listaEventos);
        $this->process_event($paquete);
    }

    /**
     * Build the wire form of an AMI action. Returns NULL if the action name
     * or any header name/value contains CR, LF or NUL (header injection) or a
     * header name is not a token.
     */
    private function _buildRequest($action, $parameters)
    {
        if (!is_string($action) || !preg_match('/^[A-Za-z0-9_]+$/D', $action)) return NULL;
        $req = "Action: $action\r\n";
        foreach ($parameters as $var => $val) {
            if (is_null($val)) continue;
            if (is_bool($val)) $val = $val ? 'true' : 'false';
            $var = (string)$var;
            $val = (string)$val;
            if (!preg_match('/^[A-Za-z0-9_()-]+$/D', $var)) return NULL;
            if (strpbrk($val, "\r\n\0") !== FALSE) return NULL;
            $req .= "$var: $val\r\n";
        }
        return $req."\r\n";
    }

    // Implementación de send_request para compatibilidad con phpagi-asmanager
    function send_request($action, $parameters=array(), $retry=true)
    {
        /* Every action carries an ActionID and waits for the response with
         * that ActionID: a reply that arrives after its wait timed out can no
         * longer be taken as the answer to the next action. */
        if (!is_array($parameters)) $parameters = array();
        if (!isset($parameters['ActionID']) || (string)$parameters['ActionID'] === '')
            $parameters['ActionID'] = 'issabelpanel-'.getmypid().'-'.(++$this->_actionSeq);
        $req = $this->_buildRequest($action, $parameters);
        if (is_null($req)) {
            $this->log("ERR: rejected AMI action $action: invalid header name or CR/LF in value");
            return array(
                'Response'  =>  'Error',
                'Message'   =>  'Invalid characters in AMI action',
            );
        }
        if (is_null($this->socket)) return NULL;

        $this->_txbuffer .= $req;
        $this->debug($req);
        return $this->wait_response(false, false, $parameters['ActionID']);
    }

    // Implementación de wait_response para compatibilidad con phpagi-asmanager
    function wait_response($allow_timeout = false, $return_on_event = false, $actionid = NULL)
    {
        $fLimite = microtime(TRUE) + $this->responseTimeout;
        // Also flush the pending request even if its reply is already queued
        while (TRUE) {
            if (strlen($this->_txbuffer) <= 0) {
                $r = $this->_takeResponse($actionid);
                if (!is_null($r)) return $r;
            }
            if (is_null($this->socket)) break;
            if (microtime(TRUE) > $fLimite) {
                $this->log("ERR: timeout waiting for AMI response");
                return NULL;
            }
            if (!$this->procesarActividad()) {
                usleep(100000);
            }
        }
        $this->log("ERR: conexión AMI cerrada mientras se esperaba respuesta.");
        return NULL;
    }

    /* Queued response for $actionid: a response with another ActionID is a
     * late reply of an action whose wait already timed out and is dropped;
     * a response without ActionID is taken in order. */
    private function _takeResponse($actionid)
    {
        while (count($this->_responses) > 0) {
            $r = array_shift($this->_responses);
            if (is_null($actionid) || !isset($r['ActionID']) || (string)$r['ActionID'] === (string)$actionid)
                return $r;
            $this->log("WARN: dropped late AMI response for ActionID ".$r['ActionID']);
        }
        return NULL;
    }

    function connect($server=NULL, $username=NULL, $secret=NULL, $events="on")
    {
        // Determinar servidor y puerto a usar
        $iPuerto = AMI_PORT;
        if (is_null($server)) $server = 'localhost';
        if (strpos($server, ':') !== false) {
            $c = explode(':', $server);
            $server = $c[0];
            $iPuerto = (int)$c[1];
        }
        $this->server = $server;
        $this->port = $iPuerto;

        // Iniciar la conexión
        $errno = $errstr = NULL;
        $sUrlConexion = "tcp://$server:$iPuerto";
        $hConn = @stream_socket_client($sUrlConexion, $errno, $errstr, 5);
        if (!$hConn) {
            $this->log("ERR: no se puede conectar a puerto AMI en $sUrlConexion: ($errno) $errstr");
            return FALSE;
        }

        // Leer la cabecera de Asterisk
        stream_set_timeout($hConn, 5);
        $str = fgets($hConn);
        if ($str == false) {
            $this->log("ERR: No se ha recibido la cabecera de Asterisk Manager");
            fclose($hConn);
            return false;
        }

        // Registrar el socket con el objeto de conexiones
        stream_set_blocking($hConn, false);
        $this->socket = $hConn;

        // Iniciar login con Asterisk
        $res = $this->send_request('Login', array(
            'Username'  =>  $username,
            'Secret'    =>  $secret,
            'Events'    =>  $events,
        ));
        if (!is_array($res) || $res['Response'] != 'Success') {
            $this->log("ERR: Fallo en login de AMI.");
            $this->disconnect(TRUE);
            return false;
        }
        return true;
    }

    /**
     * Send a list action (one answered with "EventList: start", a series of
     * events and a final $completeEvent) and collect its events. Returns the
     * list of event packets (without the completion event) or NULL if the
     * action failed, the connection closed or the list did not complete in
     * time.
     */
    function list_request($action, $parameters, $completeEvent)
    {
        $actionid = 'list-'.getmypid().'-'.(++$this->_listSeq);
        $parameters['ActionID'] = $actionid;
        $this->_listCollect = array(
            'id'        =>  $actionid,
            'complete'  =>  strtolower($completeEvent),
            'events'    =>  array(),
            'done'      =>  FALSE,
        );
        $r = $this->send_request($action, $parameters);
        if (!is_array($r) || !isset($r['Response']) || $r['Response'] != 'Success') {
            $this->_listCollect = NULL;
            return NULL;
        }
        $fLimite = microtime(TRUE) + $this->responseTimeout;
        while (!$this->_listCollect['done'] && !is_null($this->socket) && microtime(TRUE) < $fLimite) {
            $this->procesarActividad(1);
        }
        $c = $this->_listCollect;
        $this->_listCollect = NULL;
        if (!$c['done']) {
            $this->log("ERR: list action $action did not complete");
            return NULL;
        }
        return $c['events'];
    }

    function add_event_handler($event, $callback)
    {
        $event = strtolower($event);
        if (isset($this->event_handlers[$event])) {
            $this->log("WARN: $event handler is already defined, not over-writing.");
            return false;
        }
        $this->event_handlers[$event] = $callback;
        return true;
    }

    function remove_event_handler($event)
    {
        $event = strtolower($event);
        if (isset($this->event_handlers[$event])) {
            unset($this->event_handlers[$event]);
        }
    }

    function process_event($parameters)
    {
        $ret = false;
        $e = strtolower($parameters['Event']);

        $handler = NULL;
        if (isset($this->event_handlers[$e])) $handler = $this->event_handlers[$e];
        elseif (isset($this->event_handlers['*'])) $handler = $this->event_handlers['*'];

        if (!is_null($handler) && is_callable($handler)) {
            $ret = call_user_func($handler, $e, $parameters, $this->server, $this->port);
        }
        return $ret;
    }

    /************************* Acciones de AMI *******************************/

    private function _withActionID(array $parameters, $actionid)
    {
        if ($actionid) $parameters['ActionID'] = $actionid;
        return $parameters;
    }

    function Logoff()
    {
        return $this->send_request('Logoff');
    }

    function Command($command, $actionid=NULL)
    {
        return $this->send_request('Command', $this->_withActionID(array('Command' => $command), $actionid));
    }

    function Hangup($channel)
    {
        return $this->send_request('Hangup', array('Channel' => $channel));
    }

    function MailboxCount($mailbox, $actionid=NULL)
    {
        return $this->send_request('MailboxCount', $this->_withActionID(array('Mailbox' => $mailbox), $actionid));
    }

    // Value of an AstDB key, or FALSE if it does not exist
    function database_get($family, $key)
    {
        $r = $this->Command('database get '.str_replace(' ', '/', $family).' '.str_replace(' ', '/', $key));
        if (!is_array($r) || !isset($r['data'])) return FALSE;
        $p = strpos($r['data'], 'Value:');
        if ($p === FALSE) return FALSE;
        $s = substr($r['data'], $p + 6);
        $n = strpos($s, "\n");
        if ($n !== FALSE) $s = substr($s, 0, $n);
        return trim($s);
    }

    // TRUE if the named Asterisk module is loaded
    function mod_loaded($mod)
    {
        $r = $this->Command("module show like $mod");
        return (is_array($r) && isset($r['data']) && preg_match('/\b1 modules? loaded/', $r['data']) > 0);
    }

    function CoreShowChannels($actionid = NULL)
    {
        return $this->send_request('CoreShowChannels', $this->_withActionID(array(), $actionid));
    }

    function PJSIPShowContacts($actionid = NULL)
    {
        return $this->send_request('PJSIPShowContacts', $this->_withActionID(array(), $actionid));
    }

    function PJSIPShowRegistrationsOutbound($actionid = NULL)
    {
        return $this->send_request('PJSIPShowRegistrationsOutbound', $this->_withActionID(array(), $actionid));
    }

    function IAXpeerlist($actionid = NULL)
    {
        return $this->send_request('IAXpeerlist', $this->_withActionID(array(), $actionid));
    }

    function QueueStatus($actionid = NULL)
    {
        return $this->send_request('QueueStatus', $this->_withActionID(array(), $actionid));
    }

    // Reset the statistics of one queue
    function QueueReset($queue, $actionid = NULL)
    {
        return $this->send_request('QueueReset', $this->_withActionID(array('Queue' => $queue), $actionid));
    }

    function ParkedCalls($actionid = NULL)
    {
        return $this->send_request('ParkedCalls', $this->_withActionID(array(), $actionid));
    }

    function ConfbridgeListRooms($actionid = NULL)
    {
        return $this->send_request('ConfbridgeListRooms', $this->_withActionID(array(), $actionid));
    }

    function ConfbridgeList($conference, $actionid = NULL)
    {
        return $this->send_request('ConfbridgeList',
            $this->_withActionID(array('Conference' => $conference), $actionid));
    }

    function DAHDIShowChannels($dahdichannel = NULL, $actionid = NULL)
    {
        $parameters = array();
        if ($dahdichannel) $parameters['DAHDIChannel'] = $dahdichannel;
        return $this->send_request('DAHDIShowChannels', $this->_withActionID($parameters, $actionid));
    }
}
