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
 * SPDX-FileCopyrightText: Copyright (c) 2006 Palosanto Solutions S. A.
 * SPDX-FileCopyrightText: The Initial Developer of the Original Code is PaloSanto Solutions
 * SPDX-FileCopyrightText: 2026 Evert Daniel Romero Garrido <tlaniapbx@gmail.com>
 * SPDX-License-Identifier: GPL-2.0-only
 */
/*
  vim: set expandtab tabstop=4 softtabstop=4 shiftwidth=4:
  Codificación: UTF-8
  +----------------------------------------------------------------------+
  | Issabel version 1.6-3                                               |
  | http://www.issabel.org                                               |
  +----------------------------------------------------------------------+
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
  | The Initial Developer of the Original Code is PaloSanto Solutions    |
  +----------------------------------------------------------------------+
  $Id: paloControlPanelStatus.class.php, Thu 08 Apr 2021 05:37:16 PM EDT, nicolas@issabel.com
*/
require_once 'libs/misc.lib.php';
require_once 'libs/paloSantoDB.class.php';
require_once 'AGI_AsteriskManager2.class.php';
require_once 'paloInterfaceSSE.class.php';
require_once 'libs/paloSantoTrunk.class.php';

/*
 * Estado del panel construido a partir de la base de datos de tlaniaPBX y mantenido al día con
 * eventos AMI de Asterisk 22/24:
 *  - arranque: PJSIPShowContacts, IAXpeerlist, CoreShowChannels, QueueStatus,
 *    ConfbridgeListRooms + ConfbridgeList, ParkedCalls, DAHDIShowChannels
 *    (solo cuando chan_dahdi está cargado).
 *  - ejecución: ContactStatus, Newchannel/Newstate/Newexten/NewCallerid/
 *    NewConnectedLine/Hangup, BridgeEnter/BridgeLeave/BridgeDestroy,
 *    QueueCallerJoin/QueueCallerLeave/QueueMember*, ConfbridgeJoin/
 *    ConfbridgeLeave/ConfbridgeEnd, ParkedCall/UnParkedCall/ParkedCallTimeOut/
 *    ParkedCallGiveUp/ParkedCallSwap, MessageWaiting, PeerStatus (IAX2),
 *    DAHDIChannel/Alarm/AlarmClear.
 */
class paloControlPanelStatus extends paloInterfaceSSE
{
    private $_db = NULL;
    private $_dbConfig = NULL;
    private $_ami = NULL;
    private $_actionid = NULL;

    private $_internalState;
    private $_bModified = FALSE;
    private $_enumsInProgress = 0;
    private $_debug = FALSE;
    private $_dahdiLoaded = FALSE;

    // Puentes de dos partes: BridgeUniqueid => array(channel => TRUE)
    private $_bridges = array();

    // Contactos PJSIP: endpoint => array(uri => estado)
    private $_pjsipContacts = array();
    private $_pjsipOutReg = array();     // endpoint => URI del servidor + estado del registro saliente

    // Salas de conferencia con participantes encontrados por ConfbridgeListRooms
    private $_confRoomsToList = array();

    // Máximo de segundos de espera para que termine una enumeración de arranque
    public $enumTimeout = 15;

    /**
     * Abre las conexiones a la base de datos y a AMI. Los argumentos opcionales existen
     * para las pruebas: un AGI_AsteriskManager2 ya conectado y objetos tipo paloDB
     * para las bases de datos de tlaniaPBX y del panel.
     */
    function __construct($ami = NULL, $db = NULL, $dbConfig = NULL)
    {
        global $arrConf;
        $this->_actionid = get_class($this).'-'.getmypid();

        foreach (array('phones', 'dahdi', 'iptrunks', 'conferences', 'parkinglots', 'queues') as $k)
            $this->_internalState[$k] = array();
        $this->_internalState['dahdi'] = array(
            'chan2span' =>  array(),    // Dado un channel, obtener el span que lo contiene
            'spans'     =>  array(),    // Información por span y luego por channel
        );

        if (is_null($db)) {
            $dsn = generarDSNSistema('asteriskuser', 'asterisk');
            $db = new paloDB($dsn);
        }
        $this->_db = $db;
        if ($this->_db->errMsg != '') {
            $this->_errMsg = $this->_db->errMsg;
            $this->_db = NULL;
            return;
        }

        if (is_null($dbConfig)) $dbConfig = new paloDB($arrConf['dsn_conn_database']);
        $this->_dbConfig = $dbConfig;
        if ($this->_dbConfig->errMsg != '') {
            $this->_errMsg = $this->_dbConfig->errMsg;
            $this->_dbConfig = NULL;
            return;
        }

        if (is_null($ami)) {
            $ami = new AGI_AsteriskManager2();
            if (!$ami->connect('localhost', 'admin', obtenerClaveAMIAdmin())) {
                $this->_errMsg = _tr("Error when connecting to Asterisk Manager");
                return;
            }
        }
        $this->_ami = $ami;

        // Instalar todos los manejadores según el nombre del método
        foreach (get_class_methods(get_class($this)) as $sMetodo) {
            $regs = NULL;
            if (preg_match('/^msg_(.+)$/', $sMetodo, $regs)) {
                if ($regs[1] != 'Default') {
                    $this->_ami->add_event_handler($regs[1], array($this, $sMetodo));
                }
            }
        }
        if ($this->_debug && method_exists($this, 'msg_Default'))
            $this->_ami->add_event_handler('*', array($this, 'msg_Default'));
    }

    /**************************************************************************/

    function createEmptyResponse()
    {
        return array('pbxchanges' => array());
    }

    function isEmptyResponse($jsonResponse)
    {
        return (count($jsonResponse['pbxchanges']) == 0);
    }

    function findInitialStateDifferences(&$initialClientState, &$jsonResponse)
    {
        if (is_null($this->_ami) || is_null($this->_db) || is_null($this->_dbConfig)) {
            $jsonResponse['error'] = $this->_errMsg;
            return FALSE;
        }
        foreach (array('phones', 'dahdi', 'iptrunks', 'conferences', 'parkinglots', 'queues') as $k)
            if (!isset($initialClientState[$k])) $initialClientState[$k] = array();

        $this->_buildInternalState();
        return $this->findEventStateDifferences($initialClientState, $jsonResponse);
    }

    function waitForEvents()
    {
        if (is_null($this->_ami)) return FALSE;
        if ($this->_ami->procesarPaquetes())
            $this->_ami->procesarActividad(0);
        else $this->_ami->procesarActividad(1);
        return !is_null($this->_ami->socket);
    }

    function findEventStateDifferences(&$currentClientState, &$jsonResponse)
    {
        if (!$this->_bModified) return TRUE;

        foreach (array('phones', 'iptrunks', 'conferences', 'parkinglots', 'queues') as $objtype) {
            if (!isset($currentClientState[$objtype]))
                $currentClientState[$objtype] = array();
            foreach ($this->_internalState[$objtype] as $k => $v) {
                if (!isset($currentClientState[$objtype][$k]) || $currentClientState[$objtype][$k] != $v) {
                    $changetype = isset($currentClientState[$objtype][$k]) ? 'update' : 'create';
                    $currentClientState[$objtype][$k] = $v;
                    $v['objtype'] = $objtype;
                    $v['changetype'] = $changetype;
                    if (isset($v['active'])) $v['active'] = array_values($v['active']);
                    if (isset($v['callers'])) $v['callers'] = array_values($v['callers']);
                    $jsonResponse['pbxchanges'][] = $v;
                }
            }
            foreach (array_keys($currentClientState[$objtype]) as $k) {
                if (!isset($this->_internalState[$objtype][$k])) {
                    // Objeto ha desaparecido
                    unset($currentClientState[$objtype][$k]);
                    $jsonResponse['pbxchanges'][] = array(
                        'objtype'       =>  $objtype,
                        'changetype'    =>  'delete',
                        'key'           =>  $k,
                    );
                }
            }
        }

        /* dahdi es especial porque no quiero exponer chan2span */
        if (!isset($currentClientState['dahdi']))
            $currentClientState['dahdi'] = array();
        foreach ($this->_internalState['dahdi']['spans'] as $k => $v) {
            if (!isset($currentClientState['dahdi'][$k]) || $currentClientState['dahdi'][$k] != $v) {
                $changetype = isset($currentClientState['dahdi'][$k]) ? 'update' : 'create';
                $currentClientState['dahdi'][$k] = $v;
                $v['objtype'] = 'dahdi';
                $v['changetype'] = $changetype;
                $v['span'] = $k;
                if (isset($v['active'])) $v['active'] = array_values($v['active']);
                $chanlist = array();
                foreach (array_keys($v['chan']) as $ch) {
                    $chanlist[] = array(
                        'chan'      =>  $ch,
                        'Alarm'     =>  $v['chan'][$ch]['Alarm'],
                        'active'    =>  array_values($v['chan'][$ch]['active'])
                    );
                }
                $v['chan'] = $chanlist;
                $jsonResponse['pbxchanges'][] = $v;
            }
        }
        foreach (array_keys($currentClientState['dahdi']) as $k) {
            if (!isset($this->_internalState['dahdi']['spans'][$k])) {
                unset($currentClientState['dahdi'][$k]);
                $jsonResponse['pbxchanges'][] = array(
                    'objtype'       =>  'dahdi',
                    'changetype'    =>  'delete',
                    'key'           =>  $k,
                );
            }
        }
        $jsonResponse['timestamp'] = time();
        $this->_bModified = FALSE;
        return TRUE;
    }

    /**
     * Estado interno actual del panel (phones, iptrunks, conferences,
     * parkinglots, queues, dahdi). Vista de solo lectura usada por las pruebas y
     * diagnóstico.
     */
    function getInternalState()
    {
        return $this->_internalState;
    }

    private function _buildInternalState()
    {
        $this->_loadStaticDataFromDatabase();
        $this->_loadAreaAssignments();
        $this->_updateStatusFromAsterisk();
        $this->_bModified = TRUE;
    }

    /* Este procedimiento intenta cargar la información estática sobre los
     * elementos monitoreados, como el hecho de que existen, desde la base de
     * datos. Sólo los elementos que consten en la estructura así formada serán
     * objeto de actualización a través de los eventos de AMI.
     *
     * Esta implementación lee desde la base de datos de tlaniaPBX */
    private function _loadStaticDataFromDatabase()
    {
        $recordset = $this->_db->fetchTable(
            "SELECT dial AS channel, tech, id AS extension, description FROM devices ORDER BY CAST(extension AS SIGNED)",
            TRUE);
        if (is_array($recordset)) foreach ($recordset as $tupla) {
            $phonestate = array(
                'channel'           =>  $tupla['channel'],
                'tech'              =>  $tupla['tech'],
                'extension'         =>  $tupla['extension'],
                'description'       =>  $tupla['description'],
                'current_area'      =>  'Extension',    // <-- puede cambiar en _loadAreaAssignments()

                'mailbox'           =>  $tupla['extension'].'@default',
                'UrgMessages'       =>  0,
                'NewMessages'       =>  0,
                'OldMessages'       =>  0,

                'ip'                =>  NULL,
                'registered'        =>  FALSE,
                'active'            =>  array(),
            );

            // Leer estado actual del voicemail
            $r = $this->_ami->MailboxCount($phonestate['mailbox'], $this->_actionid);
            if (is_array($r) && $r['Response'] == 'Success') {
                foreach (array('UrgMessages', 'NewMessages', 'OldMessages') as $k)
                    if (isset($r[$k])) $phonestate[$k] = (int)$r[$k];
            }
            $this->_internalState['phones'][$tupla['channel']] = $phonestate;
        }

        // Leer y clasificar todas las colas conocidas
        $recordset = $this->_db->fetchTable(
            "SELECT extension, descr AS description FROM queues_config ORDER BY extension",
            TRUE);
        if (is_array($recordset)) foreach ($recordset as $tupla) {
            $this->_internalState['queues'][$tupla['extension']] = array(
                'extension'     =>  $tupla['extension'],
                'description'   =>  $tupla['description'],
                'members'       =>  array(),
                'memberRefresh' =>  array(),
                'callers'       =>  array(),
            );
        }

        // Conferencias conocidas (módulo conferences, ahora ConfBridge)
        $recordset = $this->_db->fetchTable(
            'SELECT exten AS extension, description FROM meetme ORDER BY exten',
            TRUE);
        if (is_array($recordset)) foreach ($recordset as $tupla) {
            $this->_internalState['conferences'][$tupla['extension']] = array(
                'extension'     =>  $tupla['extension'],
                'description'   =>  $tupla['description'],
                'callers'       =>  array(),
            );
        }

        // Generar todas las extensiones disponibles para parqueo de llamadas
        $parkpos = NULL; $numslots = 0;
        $tupla = $this->_db->getFirstRowQuery('SHOW TABLES LIKE "parkplus"');
        if (is_array($tupla) && count($tupla)) {
            $tupla = $this->_db->getFirstRowQuery(
                'SELECT parkpos, numslots FROM parkplus ORDER BY id LIMIT 0,1',
                TRUE);
            if (is_array($tupla) && isset($tupla['parkpos'])) {
                $parkpos = (int)$tupla['parkpos'];
                $numslots = (int)$tupla['numslots'];
            }
        }
        if (!is_null($parkpos)) for ($i = 0; $i < $numslots; $i++) {
            $k = $parkpos + $i;
            $this->_internalState['parkinglots'][$k] = array(
                'extension'     =>  $k,
                'Channel'       =>  NULL,
                'Since'         =>  NULL,
                'Timeout'       =>  NULL,
            );
        }

        // Leer y clasificar todas las troncales distintas de DAHDI
        $trunks = getTrunks($this->_db);
        if (is_array($trunks)) foreach ($trunks as $t) {
            $trunk = $t[1];

            if (strpos($trunk, 'DAHDI/') !== 0) {
                $regs = NULL;
                $tech = '';
                if (preg_match('|^(\w+)/|', $trunk, $regs))
                    $tech = $regs[1];
                $this->_internalState['iptrunks'][$trunk] = array(
                    'channel'       =>  $trunk,
                    'tech'          =>  $tech,

                    'ip'            =>  NULL,
                    'registered'    =>  FALSE,
                    'active'        =>  array(),
                );
            }
        }

        /* Mostrar todos los canales DAHDI disponibles, sólo si chan_dahdi está
         * cargado. Para cada canal, se clasificará dentro de su span. */
        $this->_dahdiLoaded = $this->_ami->mod_loaded('chan_dahdi');
        if (!$this->_dahdiLoaded) return;
        $r = $this->_ami->Command('dahdi show channels');
        if (isset($r['data'])) foreach (explode("\n", $r['data']) as $s) {
            $regs = NULL;
            if (preg_match('/^\s*(\d+)/', $s, $regs)) {
                $chan = (int)$regs[1];
                $rc = $this->_ami->Command('dahdi show channel '.$chan);
                if (isset($rc['data'])) foreach (explode("\n", $rc['data']) as $l) {
                    if (preg_match('/^Span: (\d+)/', $l, $regs)) {
                        $span = (int)$regs[1];
                        $this->_internalState['dahdi']['chan2span'][$chan] = $span;
                        if (!isset($this->_internalState['dahdi']['spans'][$span])) {
                            $this->_internalState['dahdi']['spans'][$span] = array(
                                'active'    => array(), // Conexiones conectadas no clasificadas en canal
                                'chan'      => array(), // Conexión conectada al canal específico
                            );
                        }
                        $this->_internalState['dahdi']['spans'][$span]['chan'][$chan] = array(
                            'active'    =>  array(),
                            'Alarm'     =>  'No Alarm'
                        );
                    }
                }
            }
        }
    }

    private function _loadAreaAssignments()
    {
        /* Se carga el área a la cual va cada extensión. La asociación es con
         * la EXTENSIÓN de la cuenta, no con la cuenta misma. */
        $sqlAreaExt =
            'SELECT item_box.id_device, area.name FROM item_box, area '.
            'WHERE item_box.id_area = area.id';
        $recordset = $this->_dbConfig->fetchTable($sqlAreaExt, TRUE);
        $map = array();
        if (is_array($recordset)) foreach ($recordset as $tupla) {
            $map[$tupla['id_device']] = $tupla['name'];
        }

        foreach (array_keys($this->_internalState['phones']) as $k) {
            if (isset($this->_internalState['phones'][$k]['extension']) &&
                isset($map[$this->_internalState['phones'][$k]['extension']])) {
                $this->_internalState['phones'][$k]['current_area'] =
                    $map[$this->_internalState['phones'][$k]['extension']];
            }
        }
    }

    // Inicia una acción de lista; la cuenta como pendiente si Asterisk la aceptó
    private function _startEnum($r)
    {
        if (is_array($r) && isset($r['Response']) && $r['Response'] == 'Success')
            $this->_enumsInProgress++;
    }

    private function _waitEnums()
    {
        $fLimite = microtime(TRUE) + $this->enumTimeout;
        while ($this->_enumsInProgress > 0 && microtime(TRUE) < $fLimite) {
            if (!$this->waitForEvents()) break;
        }
        // Procesar eventos ya recibidos aunque la enumeración no haya terminado
        while ($this->_ami->procesarPaquetes());
        $this->_enumsInProgress = 0;
    }

    private function _updateStatusFromAsterisk()
    {
        $this->_enumsInProgress = 0;
        $this->_confRoomsToList = array();

        // Registro y dirección de extensiones y troncales PJSIP
        $this->_startEnum($this->_ami->PJSIPShowContacts($this->_actionid));

        // Troncales PJSIP que registran contra un proveedor: a menudo sin
        // contacto calificado, su estado es el del registro saliente
        $this->_startEnum($this->_ami->PJSIPShowRegistrationsOutbound($this->_actionid));

        // Extensiones y troncales IAX2
        $this->_startEnum($this->_ami->IAXpeerlist($this->_actionid));

        // Todos los canales activos
        $this->_startEnum($this->_ami->CoreShowChannels($this->_actionid));

        // Todas las colas
        $this->_startEnum($this->_ami->QueueStatus($this->_actionid));

        // Salas de conferencia activas (ConfBridge)
        $this->_startEnum($this->_ami->ConfbridgeListRooms($this->_actionid));

        // Llamadas parqueadas
        $this->_startEnum($this->_ami->ParkedCalls($this->_actionid));

        // Canales DAHDI
        if ($this->_dahdiLoaded)
            $this->_startEnum($this->_ami->DAHDIShowChannels(NULL, $this->_actionid));

        $this->_waitEnums();

        // Participantes de cada sala de conferencia activa
        foreach ($this->_confRoomsToList as $room)
            $this->_startEnum($this->_ami->ConfbridgeList($room, $this->_actionid));
        $this->_waitEnums();
    }

    private function _isEnumEvent($params)
    {
        return ($this->_enumsInProgress > 0 &&
            isset($params['ActionID']) && $params['ActionID'] == $this->_actionid);
    }

    private function _enumComplete($params)
    {
        if ($this->_enumsInProgress <= 0) return;
        if (isset($params['ActionID']) && $params['ActionID'] != $this->_actionid) return;
        $this->_enumsInProgress--;
    }

    /**************************************************************************/

    // Procedimiento que intenta extraer la troncal asociada al canal indicado
    private function _chan2trunk($ch)
    {
        $regs = NULL;
        if (preg_match('|^((.+/.+?)(@\S+)?-[[:xdigit:]]+)(<ZOMBIE>)?(<MASQ>)?(;\d+)?$|', $ch, $regs))
            return $regs[2];
        else return $ch;
    }

    // Procedimiento que intenta devolver un canal sin <ZOMBIE>
    private function _realchan($ch)
    {
        $regs = NULL;
        if (preg_match('|^((.+/.+?)(@\S+)?-[[:xdigit:]]+)(<ZOMBIE>)?(<MASQ>)?(;\d+)?$|', $ch, $regs))
            return $regs[1];
        else return $ch;
    }

    private function _filterUnknown(&$params, $k)
    {
        return (isset($params[$k]) && trim($params[$k]) != '' && $params[$k] != '<unknown>')
            ? $params[$k]
            : NULL;
    }

    /* Para reducir las modificaciones al navegador, sólo se toman las
     * extensiones numéricas (dígitos, # y *); las del plan de marcado como
     * "s" se descartan y el cliente muestra entonces ConnectedLineNum */
    private function _numericExten($exten)
    {
        return (!is_null($exten) && preg_match('/^[[:digit:]#*]+$/D', $exten)) ? $exten : NULL;
    }

    private function & _identifyTrunk($channel)
    {
        $trunk = $this->_chan2trunk($channel);
        $trunkinfo = NULL;
        $regs = NULL;
        if (isset($this->_internalState['iptrunks'][$trunk]))
            $trunkinfo =& $this->_internalState['iptrunks'][$trunk];
        elseif (isset($this->_internalState['phones'][$trunk]))
            $trunkinfo =& $this->_internalState['phones'][$trunk];
        elseif (preg_match('|^DAHDI/(i?)(\d+)|', $trunk, $regs)) {
            if ($regs[1] == 'i') {
                // Canal DAHDI digital, por ahora sólo se puede identificar span
                $span = (int)$regs[2];
                if (isset($this->_internalState['dahdi']['spans'][$span])) {
                    $trunkinfo =& $this->_internalState['dahdi']['spans'][$span];

                    /* Si el canal ha sido previamente clasificado, se busca debajo
                     * de cada canal. */
                    foreach (array_keys($trunkinfo['chan']) as $chan) {
                        if (isset($trunkinfo['chan'][$chan]['active'][$channel])) {
                            $trunkinfo =& $trunkinfo['chan'][$chan];
                            break;
                        }
                    }
                }
            } else {
                // Canal DAHDI analógico
                $chan = (int)$regs[2];
                if (isset($this->_internalState['dahdi']['chan2span'][$chan])) {
                    $span = $this->_internalState['dahdi']['chan2span'][$chan];
                    if (isset($this->_internalState['dahdi']['spans'][$span]))
                        $trunkinfo =& $this->_internalState['dahdi']['spans'][$span]['chan'][$chan];
                }
            }
        }

        return $trunkinfo;
    }

    // Referencia a la información del canal activo, o NULL si no se conoce
    private function & _findActive($channel)
    {
        $null = NULL;
        $trunkinfo =& $this->_identifyTrunk($channel);
        if (is_null($trunkinfo)) return $null;
        $realchan = $this->_realchan($channel);
        if (isset($trunkinfo['active'][$channel])) return $trunkinfo['active'][$channel];
        if (isset($trunkinfo['active'][$realchan])) return $trunkinfo['active'][$realchan];
        return $null;
    }

    private function _channelSince($channel)
    {
        $chaninfo =& $this->_findActive($channel);
        return is_null($chaninfo) ? NULL : $chaninfo['Since'];
    }

    // Segundos de una duración "HH:MM:SS" o de segundos simples, o NULL
    private function _parseDuration($s)
    {
        $regs = NULL;
        if (!is_string($s)) return NULL;
        $s = trim($s);
        if (preg_match('/^(\d+):(\d{1,2}):(\d{1,2})$/D', $s, $regs))
            return (int)$regs[1] * 3600 + (int)$regs[2] * 60 + (int)$regs[3];
        if (ctype_digit($s)) return (int)$s;
        return NULL;
    }

    /**************************** PJSIP / IAX2 ********************************/

    // Host (IPv4, IPv6 sin corchetes, o nombre) de una URI SIP
    private function _uriHost($uri)
    {
        $regs = NULL;
        if (!is_string($uri)) return NULL;
        if (!preg_match('/^<?sips?:(?:[^@;>]*@)?(\[[0-9A-Fa-f:.]+\]|[^:;>?\s\[\]]+)/', trim($uri), $regs))
            return NULL;
        return trim($regs[1], '[]');
    }

    // Recalcular registro e IP de un endpoint PJSIP a partir de sus contactos
    private function _refreshPJSIPEndpoint($endpoint)
    {
        $channel = 'PJSIP/'.$endpoint;
        if (isset($this->_internalState['phones'][$channel]))
            $objinfo =& $this->_internalState['phones'][$channel];
        elseif (isset($this->_internalState['iptrunks'][$channel]))
            $objinfo =& $this->_internalState['iptrunks'][$channel];
        else return;

        $registered = FALSE;
        $ip = NULL;
        if (isset($this->_pjsipContacts[$endpoint])) {
            foreach ($this->_pjsipContacts[$endpoint] as $uri => $status) {
                if (in_array($status, array('Unreachable', 'Removed', 'Unavailable'))) continue;
                $registered = TRUE;
                $ip = $this->_uriHost($uri);
                break;
            }
        }
        // registro saliente de una troncal (no se necesita un contacto calificado)
        if (!$registered && isset($this->_pjsipOutReg[$endpoint]) && $this->_pjsipOutReg[$endpoint]['registered']) {
            $registered = TRUE;
            $ip = $this->_uriHost($this->_pjsipOutReg[$endpoint]['server']);
        }
        if ($objinfo['registered'] !== $registered || $objinfo['ip'] !== $ip) {
            $objinfo['registered'] = $registered;
            $objinfo['ip'] = $ip;
            $this->_bModified = TRUE;
        }
    }

    // Evento de enumeración de PJSIPShowRegistrationsOutbound
    function msg_OutboundRegistrationDetail($sEvent, $params, $sServer, $iPort)
    {
        $this->_dumpevent($sEvent, $params);
        if (!$this->_isEnumEvent($params)) return;
        $endpoint = (isset($params['Endpoint']) && trim($params['Endpoint']) !== '')
            ? trim($params['Endpoint']) : (isset($params['ObjectName']) ? trim($params['ObjectName']) : '');
        if ($endpoint === '' || !isset($params['ServerUri'])) return;
        $this->_pjsipOutReg[$endpoint] = array(
            'server'        =>  $params['ServerUri'],
            'registered'    =>  (isset($params['Status']) && $params['Status'] === 'Registered'),
        );
        $this->_refreshPJSIPEndpoint($endpoint);
    }

    function msg_OutboundRegistrationDetailComplete($sEvent, $params, $sServer, $iPort)
    {
        $this->_dumpevent($sEvent, $params);
        $this->_enumComplete($params);
    }

    // Cambio de estado de un registro saliente (PJSIP: Domain = server_uri)
    function msg_Registry($sEvent, $params, $sServer, $iPort)
    {
        $this->_dumpevent($sEvent, $params);
        if (!isset($params['ChannelType'], $params['Domain'], $params['Status'])
            || $params['ChannelType'] !== 'PJSIP') return;
        foreach ($this->_pjsipOutReg as $endpoint => $reg) {
            if ($reg['server'] !== $params['Domain']) continue;
            $this->_pjsipOutReg[$endpoint]['registered'] = ($params['Status'] === 'Registered');
            $this->_refreshPJSIPEndpoint($endpoint);
        }
    }

    // Evento de enumeración de PJSIPShowContacts
    function msg_ContactList($sEvent, $params, $sServer, $iPort)
    {
        $this->_dumpevent($sEvent, $params);
        if (!$this->_isEnumEvent($params)) return;

        $endpoint = (isset($params['Endpoint']) && trim($params['Endpoint']) !== '')
            ? trim($params['Endpoint']) : NULL;
        if (is_null($endpoint) && isset($params['ObjectName'])) {
            $p = explode(';@', $params['ObjectName'], 2);
            $endpoint = trim($p[0]);
        }
        if (is_null($endpoint) || $endpoint === '' || !isset($params['Uri'])) return;

        $status = isset($params['Status']) ? $params['Status'] : 'Unknown';
        $this->_pjsipContacts[$endpoint][$params['Uri']] = $status;
        $this->_refreshPJSIPEndpoint($endpoint);
    }

    function msg_ContactListComplete($sEvent, $params, $sServer, $iPort)
    {
        $this->_dumpevent($sEvent, $params);
        $this->_enumComplete($params);
    }

    // Cambio de estado de un contacto PJSIP (registro, qualify, expiración)
    function msg_ContactStatus($sEvent, $params, $sServer, $iPort)
    {
        $this->_dumpevent($sEvent, $params);

        if (!isset($params['URI']) || !isset($params['ContactStatus'])) return;
        $endpoint = (isset($params['EndpointName']) && $params['EndpointName'] !== '')
            ? $params['EndpointName']
            : (isset($params['AOR']) ? $params['AOR'] : NULL);
        if (is_null($endpoint) || $endpoint === '') return;

        $uri = $params['URI'];
        $status = $params['ContactStatus'];
        if ($status == 'Removed') {
            unset($this->_pjsipContacts[$endpoint][$uri]);
        } elseif (in_array($status, array('Created', 'Updated'))) {
            // Sólo indica alta/actualización; conservar el estado de qualify conocido
            if (!isset($this->_pjsipContacts[$endpoint][$uri]))
                $this->_pjsipContacts[$endpoint][$uri] = 'Unknown';
        } else {
            $this->_pjsipContacts[$endpoint][$uri] = $status;
        }
        $this->_refreshPJSIPEndpoint($endpoint);
    }

    // Evento de enumeración de IAXpeerlist
    function msg_PeerEntry($sEvent, $params, $sServer, $iPort)
    {
        $this->_dumpevent($sEvent, $params);
        if (!$this->_isEnumEvent($params)) return;
        if (!isset($params['Channeltype']) || !isset($params['ObjectName'])) return;

        if ($params['Channeltype'] == 'IAX') $params['Channeltype'] = 'IAX2';
        $channel = $params['Channeltype'].'/'.$params['ObjectName'];
        if (isset($this->_internalState['phones'][$channel])) {
            $objinfo =& $this->_internalState['phones'][$channel];
        } elseif (isset($this->_internalState['iptrunks'][$channel])) {
            $objinfo =& $this->_internalState['iptrunks'][$channel];
        } else return;
        $objinfo['registered'] = (isset($params['Status']) && strpos($params['Status'], 'OK') === 0);
        $objinfo['ip'] = ($objinfo['registered'] && isset($params['IPaddress'])) ? $params['IPaddress'] : NULL;
    }

    // Evento que termina la enumeración de IAXpeerlist
    function msg_PeerlistComplete($sEvent, $params, $sServer, $iPort)
    {
        $this->_dumpevent($sEvent, $params);
        $this->_enumComplete($params);
    }

    // Estado de registro de IAX2 (PJSIP se sigue con ContactStatus)
    function msg_PeerStatus($sEvent, $params, $sServer, $iPort)
    {
        $this->_dumpevent($sEvent, $params);
        if (!isset($params['Peer']) || !isset($params['PeerStatus'])) return;
        if (isset($params['ChannelType']) && $params['ChannelType'] == 'PJSIP') return;
        if (strpos($params['Peer'], 'PJSIP/') === 0) return;

        $trunkinfo =& $this->_identifyTrunk($params['Peer']);
        if (!is_null($trunkinfo)) {
            $regs = NULL;
            $trunkinfo['registered'] = in_array($params['PeerStatus'], array('Registered', 'Reachable'));
            if (!$trunkinfo['registered']) {
                $trunkinfo['ip'] = NULL;
            } elseif (isset($params['Address']) && preg_match('/^\[?(.+?)\]?:\d+$/', $params['Address'], $regs)) {
                $trunkinfo['ip'] = $regs[1];
            }
            $this->_bModified = TRUE;
        }
    }

    /****************************** Canales ***********************************/

    // Evento de enumeración de CoreShowChannels
    function msg_CoreShowChannel($sEvent, $params, $sServer, $iPort)
    {
        $this->_dumpevent($sEvent, $params);
        if (!$this->_isEnumEvent($params) || !isset($params['Channel'])) return;

        $since = NULL;
        $dur = isset($params['Duration']) ? $this->_parseDuration($params['Duration']) : NULL;
        if (!is_null($dur)) {
            $since = time() - $dur;
        } elseif (isset($params['Uniqueid'])) {
            // El Uniqueid es realmente un timestamp
            $a = explode('.', $params['Uniqueid']);
            $since = (int)$a[0];
        }

        $trunkinfo =& $this->_identifyTrunk($params['Channel']);
        if (!is_null($trunkinfo)) {
            $trunkinfo['active'][$params['Channel']] = array(
                'Channel'           =>  $params['Channel'],
                'CallerIDNum'       =>  $this->_filterUnknown($params, 'CallerIDNum'),
                'CallerIDName'      =>  $this->_filterUnknown($params, 'CallerIDName'),
                'Since'             =>  $since,
                'BridgedChannel'    =>  NULL,   // Se completa con BridgeId al terminar
                'ConnectedLineNum'  =>  $this->_filterUnknown($params, 'ConnectedLineNum'),
                'ConnectedLineName' =>  $this->_filterUnknown($params, 'ConnectedLineName'),
                'ChannelStateDesc'  =>  $this->_filterUnknown($params, 'ChannelStateDesc'),

                'Context'           =>  $this->_filterUnknown($params, 'Context'),
                'Extension'         =>  $this->_numericExten($this->_filterUnknown($params, 'Exten')),
                'Priority'          =>  $this->_filterUnknown($params, 'Priority'),

                'Application'       =>  NULL,
                'AppData'           =>  NULL,
            );
        }

        // Agrupar los canales por puente de dos partes (no conferencia ni parqueo)
        $app = isset($params['Application']) ? $params['Application'] : '';
        if (isset($params['BridgeId']) && trim($params['BridgeId']) !== '' &&
            !in_array($app, array('ConfBridge', 'Park', 'ParkAndAnnounce', 'MeetMe'))) {
            $this->_bridges[$params['BridgeId']][$params['Channel']] = TRUE;
        }
    }

    function msg_CoreShowChannelsComplete($sEvent, $params, $sServer, $iPort)
    {
        $this->_dumpevent($sEvent, $params);
        if ($this->_enumsInProgress <= 0) return;
        if (isset($params['ActionID']) && $params['ActionID'] != $this->_actionid) return;
        foreach (array_keys($this->_bridges) as $bridgeid) $this->_updateBridgePeers($bridgeid);
        $this->_enumComplete($params);
    }

    // Newchannel anuncia la creación de un nuevo canal
    function msg_Newchannel($sEvent, $params, $sServer, $iPort)
    {
        $this->_dumpevent($sEvent, $params);
        if (!isset($params['Channel'])) return;

        $trunkinfo =& $this->_identifyTrunk($params['Channel']);
        if (is_null($trunkinfo)) return;

        $trunkinfo['active'][$params['Channel']] = array(
            'Channel'           =>  $params['Channel'],
            'CallerIDNum'       =>  $this->_filterUnknown($params, 'CallerIDNum'),
            'CallerIDName'      =>  $this->_filterUnknown($params, 'CallerIDName'),
            'Since'             =>  time(),
            'BridgedChannel'    =>  NULL,
            'ConnectedLineNum'  =>  NULL,
            'ConnectedLineName' =>  NULL,
            'ChannelStateDesc'  =>  $this->_filterUnknown($params, 'ChannelStateDesc'),

            // Para llenar esto se requiere de Newexten
            'Context'           =>  NULL,
            'Extension'         =>  NULL,
            'Priority'          =>  NULL,
            'Application'       =>  NULL,
            'AppData'           =>  NULL,
        );
        $this->_bModified = TRUE;
    }

    // Newexten anuncia un avance en la posición de la extensión en el contexto
    function msg_Newexten($sEvent, $params, $sServer, $iPort)
    {
        $this->_dumpevent($sEvent, $params);
        if (!isset($params['Channel'])) return;

        $exten = isset($params['Exten']) ? $params['Exten']
            : (isset($params['Extension']) ? $params['Extension'] : NULL);

        $exten = $this->_numericExten($exten);
        if (is_null($exten)) return;

        /* Con un canal en estado Down se reciben Newexten con Exten de la
         * llamada saliente; se ignoran para no estropear el callerid */
        if (isset($params['ChannelStateDesc']) && $params['ChannelStateDesc'] == 'Down') return;

        $chaninfo =& $this->_findActive($params['Channel']);
        if (is_null($chaninfo)) return;
        $chaninfo['Extension'] = $exten;
        $this->_bModified = TRUE;
    }

    // NewCallerid anuncia que se tiene actualización de CallerID para el canal
    function msg_NewCallerid($sEvent, $params, $sServer, $iPort)
    {
        $this->_dumpevent($sEvent, $params);
        if (!isset($params['Channel'])) return;

        $chaninfo =& $this->_findActive($params['Channel']);
        if (is_null($chaninfo)) return;
        foreach (array('CallerIDNum', 'CallerIDName') as $p)
            if (isset($params[$p])) $chaninfo[$p] = $this->_filterUnknown($params, $p);
        $this->_bModified = TRUE;
    }

    // NewConnectedLine anuncia cambio de la parte conectada del canal
    function msg_NewConnectedLine($sEvent, $params, $sServer, $iPort)
    {
        $this->_dumpevent($sEvent, $params);
        if (!isset($params['Channel'])) return;

        $chaninfo =& $this->_findActive($params['Channel']);
        if (is_null($chaninfo)) return;
        foreach (array('ConnectedLineNum', 'ConnectedLineName') as $p)
            if (isset($params[$p])) $chaninfo[$p] = $this->_filterUnknown($params, $p);
        $this->_bModified = TRUE;
    }

    // Cambio de estado del canal, puede que tenga Connected*
    function msg_Newstate($sEvent, $params, $sServer, $iPort)
    {
        $this->_dumpevent($sEvent, $params);
        if (!isset($params['Channel'])) return;

        $chaninfo =& $this->_findActive($params['Channel']);
        if (is_null($chaninfo)) return;
        foreach (array('CallerIDNum', 'CallerIDName', 'ConnectedLineNum',
            'ConnectedLineName', 'ChannelStateDesc') as $p)
            if (isset($params[$p])) $chaninfo[$p] = $this->_filterUnknown($params, $p);
        $this->_bModified = TRUE;
    }

    function msg_Hangup($sEvent, $params, $sServer, $iPort)
    {
        $this->_dumpevent($sEvent, $params);
        if (!isset($params['Channel'])) return;

        $realchan = $this->_realchan($params['Channel']);

        // Quitar el canal de cualquier puente
        foreach (array_keys($this->_bridges) as $bridgeid) {
            if (isset($this->_bridges[$bridgeid][$params['Channel']]) || isset($this->_bridges[$bridgeid][$realchan])) {
                unset($this->_bridges[$bridgeid][$params['Channel']]);
                unset($this->_bridges[$bridgeid][$realchan]);
                $this->_updateBridgePeers($bridgeid);
            }
        }

        $trunkinfo =& $this->_identifyTrunk($params['Channel']);
        if (!is_null($trunkinfo)) {
            foreach (array($params['Channel'], $realchan) as $ch) {
                if (isset($trunkinfo['active'][$ch])) {
                    unset($trunkinfo['active'][$ch]);
                    $this->_bModified = TRUE;
                }
            }
        }
        unset($trunkinfo);

        // Verificar que se quite canal de colas y conferencias
        foreach (array('queues', 'conferences') as $objtype) {
            foreach (array_keys($this->_internalState[$objtype]) as $k) {
                if (isset($this->_internalState[$objtype][$k]['callers'][$realchan])) {
                    unset($this->_internalState[$objtype][$k]['callers'][$realchan]);
                    $this->_bModified = TRUE;
                }
            }
        }
    }

    /****************************** Puentes ***********************************/

    // Puentes que no representan una llamada entre dos partes
    private function _isPairBridge($params)
    {
        $tech = isset($params['BridgeTechnology']) ? $params['BridgeTechnology'] : '';
        $type = isset($params['BridgeType']) ? $params['BridgeType'] : '';
        $creator = isset($params['BridgeCreator']) ? $params['BridgeCreator'] : '';
        return !(in_array($tech, array('softmix', 'holding_bridge')) ||
            $type == 'parking' || $creator == 'ConfBridge');
    }

    /* Recalcula BridgedChannel de los miembros de un puente: sólo un puente de
     * exactamente dos canales enlaza un par. */
    private function _updateBridgePeers($bridgeid)
    {
        if (!isset($this->_bridges[$bridgeid])) return;
        $members = array_keys($this->_bridges[$bridgeid]);
        foreach ($members as $i => $ch) {
            $peer = (count($members) == 2) ? $members[1 - $i] : NULL;
            $chaninfo =& $this->_findActive($ch);
            if (!is_null($chaninfo) && $chaninfo['BridgedChannel'] !== $peer) {
                $chaninfo['BridgedChannel'] = $peer;
                $this->_bModified = TRUE;
            }
            unset($chaninfo);
        }
        if (count($members) == 0) unset($this->_bridges[$bridgeid]);
    }

    function msg_BridgeEnter($sEvent, $params, $sServer, $iPort)
    {
        $this->_dumpevent($sEvent, $params);
        if (!isset($params['BridgeUniqueid']) || !isset($params['Channel'])) return;
        if (!$this->_isPairBridge($params)) return;

        $bridgeid = $params['BridgeUniqueid'];
        $this->_bridges[$bridgeid][$params['Channel']] = TRUE;

        $chaninfo =& $this->_findActive($params['Channel']);
        if (!is_null($chaninfo)) {
            foreach (array('ConnectedLineNum', 'ConnectedLineName') as $p) {
                $v = $this->_filterUnknown($params, $p);
                if (!is_null($v)) $chaninfo[$p] = $v;
            }
            $this->_bModified = TRUE;
        }
        unset($chaninfo);
        $this->_updateBridgePeers($bridgeid);
    }

    function msg_BridgeLeave($sEvent, $params, $sServer, $iPort)
    {
        $this->_dumpevent($sEvent, $params);
        if (!isset($params['BridgeUniqueid']) || !isset($params['Channel'])) return;

        $bridgeid = $params['BridgeUniqueid'];
        if (!isset($this->_bridges[$bridgeid][$params['Channel']])) return;
        unset($this->_bridges[$bridgeid][$params['Channel']]);

        $chaninfo =& $this->_findActive($params['Channel']);
        if (!is_null($chaninfo) && !is_null($chaninfo['BridgedChannel'])) {
            $chaninfo['BridgedChannel'] = NULL;
            $this->_bModified = TRUE;
        }
        unset($chaninfo);
        $this->_updateBridgePeers($bridgeid);
    }

    function msg_BridgeDestroy($sEvent, $params, $sServer, $iPort)
    {
        $this->_dumpevent($sEvent, $params);
        if (!isset($params['BridgeUniqueid'])) return;
        $bridgeid = $params['BridgeUniqueid'];
        if (!isset($this->_bridges[$bridgeid])) return;
        foreach (array_keys($this->_bridges[$bridgeid]) as $ch) {
            $chaninfo =& $this->_findActive($ch);
            if (!is_null($chaninfo) && !is_null($chaninfo['BridgedChannel'])) {
                $chaninfo['BridgedChannel'] = NULL;
                $this->_bModified = TRUE;
            }
            unset($chaninfo);
        }
        unset($this->_bridges[$bridgeid]);
    }

    /******************************* Colas ************************************/

    private function _setMemberRefresh($queue, $params)
    {
        $entry = array(
            'Interface'     =>  $params['Interface'],
            'Status'        =>  isset($params['Status']) ? $params['Status'] : NULL,
            'Paused'        =>  isset($params['Paused']) ? $params['Paused'] : NULL,
            'MemberName'    =>  isset($params['MemberName']) ? $params['MemberName'] : NULL,
        );
        $q =& $this->_internalState['queues'][$queue];
        foreach ($q['memberRefresh'] as $index => $member) {
            if ($member['Interface'] === $entry['Interface']) {
                $q['memberRefresh'][$index] = $entry;
                return;
            }
        }
        $q['memberRefresh'][] = $entry;
    }

    // Miembros de cola válidos: con Interface y no Agent/ (chan_agent no existe)
    private function _validQueueMember($params)
    {
        return isset($params['Queue']) && isset($this->_internalState['queues'][$params['Queue']]) &&
            isset($params['Interface']) && $params['Interface'] !== '' &&
            strpos($params['Interface'], 'Agent/') !== 0;
    }

    // Evento de enumeración de QueueStatus
    function msg_QueueMember($sEvent, $params, $sServer, $iPort)
    {
        $this->_dumpevent($sEvent, $params);
        // El evento QueueMember de QueueStatus envía Name/Location (app_queue.c),
        // mientras que QueueMemberStatus/Added/Removed envían MemberName/Interface
        if (!isset($params['Interface']) && isset($params['Location']))
            $params['Interface'] = $params['Location'];
        if (!isset($params['MemberName']) && isset($params['Name']))
            $params['MemberName'] = $params['Name'];
        if (!$this->_isEnumEvent($params) || !$this->_validQueueMember($params)) return;

        $q =& $this->_internalState['queues'][$params['Queue']];
        if (!in_array($params['Interface'], $q['members']))
            $q['members'][] = $params['Interface'];
        $this->_setMemberRefresh($params['Queue'], $params);
    }

    // Evento de enumeración de QueueStatus: llamada en espera en la cola
    function msg_QueueEntry($sEvent, $params, $sServer, $iPort)
    {
        $this->_dumpevent($sEvent, $params);
        if (!$this->_isEnumEvent($params)) return;
        if (!isset($params['Queue']) || !isset($params['Channel'])) return;
        if (!isset($this->_internalState['queues'][$params['Queue']])) return;

        $this->_internalState['queues'][$params['Queue']]['callers'][$params['Channel']] = array(
            'Channel'       =>  $params['Channel'],
            'CallerIDNum'   =>  $this->_filterUnknown($params, 'CallerIDNum'),
            'CallerIDName'  =>  $this->_filterUnknown($params, 'CallerIDName'),
            'Since'         =>  $this->_channelSince($params['Channel']),
            'Position'      =>  isset($params['Position']) ? (int)$params['Position'] : NULL,
            'QueueSince'    =>  isset($params['Wait']) ? time() - (int)$params['Wait'] : NULL,
        );
    }

    // Evento que termina la enumeración de QueueStatus
    function msg_QueueStatusComplete($sEvent, $params, $sServer, $iPort)
    {
        $this->_dumpevent($sEvent, $params);
        $this->_enumComplete($params);
    }

    function msg_QueueMemberStatus($sEvent, $params, $sServer, $iPort)
    {
        $this->_dumpevent($sEvent, $params);
        if (!$this->_validQueueMember($params)) return;
        $this->_setMemberRefresh($params['Queue'], $params);
        $this->_bModified = TRUE;
    }

    // Mensaje que se emite al agregar un miembro a una cola
    function msg_QueueMemberAdded($sEvent, $params, $sServer, $iPort)
    {
        $this->_dumpevent($sEvent, $params);
        if (!$this->_validQueueMember($params)) return;

        $q =& $this->_internalState['queues'][$params['Queue']];
        if (!in_array($params['Interface'], $q['members']))
            $q['members'][] = $params['Interface'];
        $this->_setMemberRefresh($params['Queue'], $params);
        $this->_bModified = TRUE;
    }

    // Mensaje que se emite al quitar un miembro de una cola
    function msg_QueueMemberRemoved($sEvent, $params, $sServer, $iPort)
    {
        $this->_dumpevent($sEvent, $params);
        if (!$this->_validQueueMember($params)) return;

        $q =& $this->_internalState['queues'][$params['Queue']];
        $k = array_search($params['Interface'], $q['members']);
        if ($k !== FALSE) array_splice($q['members'], $k, 1);
        foreach ($q['memberRefresh'] as $index => $member) {
            if ($member['Interface'] === $params['Interface']) {
                array_splice($q['memberRefresh'], $index, 1);
                break;
            }
        }
        $this->_bModified = TRUE;
    }

    // Mensaje que se emite al entrar una llamada a una cola
    function msg_QueueCallerJoin($sEvent, $params, $sServer, $iPort)
    {
        $this->_dumpevent($sEvent, $params);
        if (!isset($params['Queue']) || !isset($params['Channel'])) return;
        if (!isset($this->_internalState['queues'][$params['Queue']])) return;

        $this->_internalState['queues'][$params['Queue']]['callers'][$params['Channel']] = array(
            'Channel'       =>  $params['Channel'],
            'CallerIDNum'   =>  $this->_filterUnknown($params, 'CallerIDNum'),
            'CallerIDName'  =>  $this->_filterUnknown($params, 'CallerIDName'),
            'Since'         =>  $this->_channelSince($params['Channel']),
            'Position'      =>  isset($params['Position']) ? (int)$params['Position'] : NULL,
            'QueueSince'    =>  time(),
        );
        $this->_bModified = TRUE;
    }

    // Mensaje que se emite al salir una llamada de la cola
    function msg_QueueCallerLeave($sEvent, $params, $sServer, $iPort)
    {
        $this->_dumpevent($sEvent, $params);
        if (!isset($params['Queue']) || !isset($params['Channel'])) return;
        if (!isset($this->_internalState['queues'][$params['Queue']])) return;

        $callers =& $this->_internalState['queues'][$params['Queue']]['callers'];
        foreach (array($params['Channel'], $this->_realchan($params['Channel'])) as $ch) {
            if (isset($callers[$ch])) {
                unset($callers[$ch]);
                $this->_bModified = TRUE;
            }
        }
    }

    /**************************** Conferencias ********************************/

    private function _conferenceName($params)
    {
        if (isset($params['Conference']) && $params['Conference'] !== '') return $params['Conference'];
        if (isset($params['BridgeName']) && $params['BridgeName'] !== '') return $params['BridgeName'];
        return NULL;
    }

    private function _addConferenceCaller($conf, $params, $since)
    {
        $this->_internalState['conferences'][$conf]['callers'][$params['Channel']] = array(
            'Channel'       =>  $params['Channel'],
            'CallerIDNum'   =>  $this->_filterUnknown($params, 'CallerIDNum'),
            'CallerIDName'  =>  $this->_filterUnknown($params, 'CallerIDName'),
            'ConfSince'     =>  $since,
        );
    }

    // Evento de enumeración de ConfbridgeListRooms
    function msg_ConfbridgeListRooms($sEvent, $params, $sServer, $iPort)
    {
        $this->_dumpevent($sEvent, $params);
        if (!$this->_isEnumEvent($params)) return;
        $conf = $this->_conferenceName($params);
        if (is_null($conf) || !isset($this->_internalState['conferences'][$conf])) return;
        if (isset($params['Parties']) && (int)$params['Parties'] > 0)
            $this->_confRoomsToList[] = $conf;
    }

    function msg_ConfbridgeListRoomsComplete($sEvent, $params, $sServer, $iPort)
    {
        $this->_dumpevent($sEvent, $params);
        $this->_enumComplete($params);
    }

    // Evento de enumeración de ConfbridgeList: un participante de la sala
    function msg_ConfbridgeList($sEvent, $params, $sServer, $iPort)
    {
        $this->_dumpevent($sEvent, $params);
        if (!$this->_isEnumEvent($params) || !isset($params['Channel'])) return;
        $conf = $this->_conferenceName($params);
        if (is_null($conf) || !isset($this->_internalState['conferences'][$conf])) return;

        // No hay manera exacta de saber desde cuándo se participa
        $this->_addConferenceCaller($conf, $params, $this->_channelSince($params['Channel']));
    }

    function msg_ConfbridgeListComplete($sEvent, $params, $sServer, $iPort)
    {
        $this->_dumpevent($sEvent, $params);
        $this->_enumComplete($params);
    }

    function msg_ConfbridgeJoin($sEvent, $params, $sServer, $iPort)
    {
        $this->_dumpevent($sEvent, $params);
        if (!isset($params['Channel'])) return;
        $conf = $this->_conferenceName($params);
        if (is_null($conf) || !isset($this->_internalState['conferences'][$conf])) return;

        $this->_addConferenceCaller($conf, $params, time());
        $this->_bModified = TRUE;
    }

    function msg_ConfbridgeLeave($sEvent, $params, $sServer, $iPort)
    {
        $this->_dumpevent($sEvent, $params);
        if (!isset($params['Channel'])) return;
        $conf = $this->_conferenceName($params);
        if (is_null($conf) || !isset($this->_internalState['conferences'][$conf])) return;

        $callers =& $this->_internalState['conferences'][$conf]['callers'];
        foreach (array($params['Channel'], $this->_realchan($params['Channel'])) as $ch) {
            if (isset($callers[$ch])) {
                unset($callers[$ch]);
                $this->_bModified = TRUE;
            }
        }
    }

    function msg_ConfbridgeEnd($sEvent, $params, $sServer, $iPort)
    {
        $this->_dumpevent($sEvent, $params);
        $conf = $this->_conferenceName($params);
        if (is_null($conf) || !isset($this->_internalState['conferences'][$conf])) return;
        if (count($this->_internalState['conferences'][$conf]['callers']) > 0) {
            $this->_internalState['conferences'][$conf]['callers'] = array();
            $this->_bModified = TRUE;
        }
    }

    /****************************** Parqueo ***********************************/

    /* ParkedCall se recibe tanto al enumerar con ParkedCalls (con ActionID)
     * como cuando una llamada se parquea (res_parking, Asterisk >= 12). */
    function msg_ParkedCall($sEvent, $params, $sServer, $iPort)
    {
        $this->_dumpevent($sEvent, $params);
        if (!isset($params['ParkingSpace']) || !isset($params['ParkeeChannel'])) return;
        if (!isset($this->_internalState['parkinglots'][$params['ParkingSpace']])) return;

        $parklot =& $this->_internalState['parkinglots'][$params['ParkingSpace']];
        $inicioParqueo = time();
        if (isset($params['ParkingDuration'])) $inicioParqueo -= (int)$params['ParkingDuration'];
        $parklot['Channel'] = $params['ParkeeChannel'];
        $parklot['Since'] = $inicioParqueo;
        $parklot['Timeout'] = isset($params['ParkingTimeout']) ? (int)$params['ParkingTimeout'] : NULL;
        $this->_bModified = TRUE;
    }

    // Evento que termina la enumeración de ParkedCalls
    function msg_ParkedCallsComplete($sEvent, $params, $sServer, $iPort)
    {
        $this->_dumpevent($sEvent, $params);
        $this->_enumComplete($params);
    }

    // La llamada parqueada en el espacio fue reemplazada por otro canal
    function msg_ParkedCallSwap($sEvent, $params, $sServer, $iPort)
    {
        $this->_dumpevent($sEvent, $params);
        if (!isset($params['ParkingSpace']) || !isset($params['ParkeeChannel'])) return;
        if (!isset($this->_internalState['parkinglots'][$params['ParkingSpace']])) return;
        $this->_internalState['parkinglots'][$params['ParkingSpace']]['Channel'] = $params['ParkeeChannel'];
        $this->_bModified = TRUE;
    }

    private function _clearParkingSpace($params)
    {
        if (!isset($params['ParkingSpace'])) return;
        if (!isset($this->_internalState['parkinglots'][$params['ParkingSpace']])) return;

        $parklot =& $this->_internalState['parkinglots'][$params['ParkingSpace']];
        if (isset($params['ParkeeChannel']) && !is_null($parklot['Channel']) &&
            $parklot['Channel'] !== $params['ParkeeChannel']) return;
        $parklot['Channel'] = NULL;
        $parklot['Since'] = NULL;
        $parklot['Timeout'] = NULL;
        $this->_bModified = TRUE;
    }

    // La llamada sale de parqueo por timeout
    function msg_ParkedCallTimeOut($sEvent, $params, $sServer, $iPort)
    {
        $this->_dumpevent($sEvent, $params);
        $this->_clearParkingSpace($params);
    }

    // La llamada sale de parqueo por colgado remoto
    function msg_ParkedCallGiveUp($sEvent, $params, $sServer, $iPort)
    {
        $this->_dumpevent($sEvent, $params);
        $this->_clearParkingSpace($params);
    }

    // La llamada ha sido recogida del parqueo
    function msg_UnParkedCall($sEvent, $params, $sServer, $iPort)
    {
        $this->_dumpevent($sEvent, $params);
        $this->_clearParkingSpace($params);
    }

    /******************************* DAHDI ************************************/

    function msg_DAHDIShowChannels($sEvent, $params, $sServer, $iPort)
    {
        $this->_dumpevent($sEvent, $params);
        if (!$this->_isEnumEvent($params) || !isset($params['DAHDIChannel'])) return;

        $chan = $params['DAHDIChannel'];
        if (isset($this->_internalState['dahdi']['chan2span'][$chan])) {
            $span = $this->_internalState['dahdi']['chan2span'][$chan];
            $this->_internalState['dahdi']['spans'][$span]['chan'][$chan]['Alarm'] = $params['Alarm'];
        }
    }

    // Evento que termina la enumeración de DAHDIShowChannels
    function msg_DAHDIShowChannelsComplete($sEvent, $params, $sServer, $iPort)
    {
        $this->_dumpevent($sEvent, $params);
        $this->_enumComplete($params);
    }

    function msg_Alarm($sEvent, $params, $sServer, $iPort)
    {
        $this->_dumpevent($sEvent, $params);
        if (!isset($params['Channel'])) return;

        $chan = $params['Channel'];
        if (isset($this->_internalState['dahdi']['chan2span'][$chan])) {
            $span = $this->_internalState['dahdi']['chan2span'][$chan];
            $this->_internalState['dahdi']['spans'][$span]['chan'][$chan]['Alarm'] = $params['Alarm'];
            $this->_bModified = TRUE;
        }
    }

    function msg_AlarmClear($sEvent, $params, $sServer, $iPort)
    {
        $this->_dumpevent($sEvent, $params);
        if (!isset($params['Channel'])) return;

        $chan = $params['Channel'];
        if (isset($this->_internalState['dahdi']['chan2span'][$chan])) {
            $span = $this->_internalState['dahdi']['chan2span'][$chan];
            $this->_internalState['dahdi']['spans'][$span]['chan'][$chan]['Alarm'] = 'No Alarm';
            $this->_bModified = TRUE;
        }
    }

    // Evento que avisa por qué span y canal-B pasa una llamada DAHDI
    function msg_DAHDIChannel($sEvent, $params, $sServer, $iPort)
    {
        $this->_dumpevent($sEvent, $params);
        if (!isset($params['Channel']) || !isset($params['DAHDIChannel']) || !isset($params['DAHDISpan'])) return;

        $trunkinfo =& $this->_identifyTrunk($params['Channel']);
        if (is_null($trunkinfo)) {
            $this->_debuglog("Failed to identify trunk for channel {$params['Channel']}");
            return;
        }

        /* Un evento DAHDIChannel puede tanto mandar un canal a un B-channel
         * específico, como indicar que el canal queda sin asociación con un
         * B-channel. En este momento se espera que el canal esté debajo de
         * la lista 'active' del trunk. */
        if (!isset($trunkinfo['active'][$params['Channel']])) {
            $this->_debuglog("Channel {$params['Channel']} not found under trunkinfo");
            return;
        }
        $chaninfo = $trunkinfo['active'][$params['Channel']];
        unset($trunkinfo['active'][$params['Channel']]);
        unset($trunkinfo);
        $this->_bModified = TRUE;

        /* Para un canal, DAHDIChannel puede ser un número de canal, -1 o pseudo */
        $chan = $params['DAHDIChannel'];
        $span = $params['DAHDISpan'];
        if (ctype_digit($chan) && isset($this->_internalState['dahdi']['chan2span'][$chan])) {
            $span = $this->_internalState['dahdi']['chan2span'][$chan];
            $trunkinfo =& $this->_internalState['dahdi']['spans'][$span]['chan'][$chan];
        } elseif (isset($this->_internalState['dahdi']['spans'][$span])) {
            $trunkinfo =& $this->_internalState['dahdi']['spans'][$span];
        } else {
            $this->_debuglog("Unrecognized span (channel lost) for {$params['Channel']}");
            return;
        }

        $trunkinfo['active'][$params['Channel']] = $chaninfo;
    }

    /***************************** Voicemail **********************************/

    // Mensaje que se emite si hay un nuevo mensaje de voicemail
    function msg_MessageWaiting($sEvent, $params, $sServer, $iPort)
    {
        $this->_dumpevent($sEvent, $params);
        if (!isset($params['Mailbox'])) return;

        foreach (array_keys($this->_internalState['phones']) as $trunk) {
            if ($this->_internalState['phones'][$trunk]['mailbox'] == $params['Mailbox']) {
                if (isset($params['Waiting']) && $params['Waiting'] == '1') {
                    if (isset($params['New']))
                        $this->_internalState['phones'][$trunk]['NewMessages'] = (int)$params['New'];
                    if (isset($params['Old']))
                        $this->_internalState['phones'][$trunk]['OldMessages'] = (int)$params['Old'];
                } else {
                    $this->_internalState['phones'][$trunk]['NewMessages'] = 0;
                    $this->_internalState['phones'][$trunk]['OldMessages'] = 0;
                }
                $this->_bModified = TRUE;
                break;
            }
        }
    }

    /**************************************************************************/

    function msg_Default($sEvent, $params, $sServer, $iPort)
    {
        $this->_dumpevent($sEvent, $params);
    }

    private function _debuglog($s)
    {
        if ($this->_debug) error_log('paloControlPanelStatus: '.$s);
    }

    private function _dumpevent($sEvent, $params)
    {
        if ($this->_debug) {
            $retraso = isset($params['local_timestamp_received'])
                ? microtime(TRUE) - $params['local_timestamp_received'] : 0;
            $this->_debuglog("retraso => $retraso $sEvent: ".print_r($params, TRUE));
        }
    }

    function shutdown()
    {
        if (!is_null($this->_ami)) $this->_ami->disconnect();
        if (!is_null($this->_db)) $this->_db->disconnect();
        if (!is_null($this->_dbConfig)) $this->_dbConfig->disconnect();
    }
}
