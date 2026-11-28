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
  $Id: index.php,v 1.1 2007/01/09 23:49:36 alex Exp $
*/
require_once 'libs/misc.lib.php';
require_once 'libs/paloSantoDB.class.php';
require_once 'AGI_AsteriskManager2.class.php';

class paloControlPanelUtils
{
    private $_db;
    var $errMsg = '';

    function __construct()
    {
        global $arrConf;
        $this->_db = new paloDB($arrConf['dsn_conn_database']);
        if ($this->_db->errMsg != '') {
            $this->errMsg = $this->_db->errMsg;
            $this->_db = NULL;
        }
    }

    function loadAreaProperties()
    {
    	$sql = 'SELECT name, width, description, color FROM area ORDER BY id';
        $recordset = $this->_db->fetchTable($sql, TRUE);
        if (!is_array($recordset)) return NULL;
        
        $prop = array();
        foreach ($recordset as $tupla) $prop[$tupla['name']] = $tupla;
        return $prop;
    }
    
    // Leer el ID correspondiente al panel, o NULL si panel no existe
    private function _getPanelID($panel)
    {
    	$tupla = $this->_db->getFirstRowQuery(
            'SELECT id FROM area WHERE name = ?', TRUE, array($panel));
        if (!is_array($tupla)) {
            $this->errMsg = '(internal) Failed to read panel ID - '.$this->_db->errMsg;
        	return NULL;
        }
        if (count($tupla) <= 0) {
            $this->errMsg = '(internal) Panel not found';
        	return NULL;
        }
        return $tupla['id'];
    }
    
    /**
     * Procedimiento que registra que una extensión debe de aparecer en el panel
     * indicado por $panel.
     * 
     * @param   string  $panel      Nombre del panel al que se manda la extensión
     * @param   string  $extension  Extensión a asignar al panel
     * 
     * @return  bool    VERDADERO en caso de éxito, FALSO en error
     */
    function updateExtensionPanel($panel, $extension)
    {
    	$panelid = $this->_getPanelID($panel);
        if (is_null($panelid)) return FALSE;
        $r = $this->_db->genQuery('DELETE FROM item_box WHERE id_device = ?',
            array($extension));
        if (!$r) {
            $this->errMsg = '(internal) Cannot delete old association for extension - '.$this->_db->errMsg;
        	return FALSE;
        }
        $r = $this->_db->genQuery('INSERT INTO item_box (id_area, id_device) VALUES (?, ?)',
            array($panelid, $extension));
        if (!$r) {
            $this->errMsg = '(internal) Cannot create association for extension - '.$this->_db->errMsg;
            return FALSE;
        }
        return TRUE;
    }
    
    /**
     * Procedimiento que registra que un panel debe de tener una nueva descripción
     * 
     * @param   string  $panel          Nombre del panel al que se manda la extensión
     * @param   string  $description    Extensión a asignar al panel
     * 
     * @return  bool    VERDADERO en caso de éxito, FALSO en error
     */
    function updatePanelDesc($panel, $description)
    {
        $panelid = $this->_getPanelID($panel);
        if (is_null($panelid)) return FALSE;
        $r = $this->_db->genQuery('UPDATE area SET description = ? WHERE id = ?',
            array($description, $panelid));
        if (!$r) {
            $this->errMsg = '(internal) Cannot update description for panel - '.$this->_db->errMsg;
            return FALSE;
        }
        return TRUE;
    }
    
    /**
     * Procedimiento que registra un nuevo ancho para un grupo de paneles
     * 
     * @param   string  $panelgroup     Grupo de paneles: 'left', 'right'
     * @param   string  $description    Extensión a asignar al panel
     * 
     * @return  bool    VERDADERO en caso de éxito, FALSO en error
     */
    function updatePanelSize($panelgroup, $width)
    {
    	$panelgroups = array(
            'left'  =>  array('Extension', 'TrunksSIP', 'Trunks'),
            'right' =>  array('Area1', 'Area2', 'Area3', 'Area4', 'Area5', 'Area6', 'Area7', 'Area8', 'Area9', 'Queues', 'Conferences', 'Parkinglots'),
        );
        if (!in_array($panelgroup, array_keys($panelgroups))) {
            $this->errMsg = '(internal) Invalid panel group';
        	return FALSE;
        }
        $num_cols = (int)($width / 186);
        if ($num_cols < 1) $num_cols = 1;
        
        foreach ($panelgroups[$panelgroup] as $panel) {
            $panelid = $this->_getPanelID($panel);
            if (is_null($panelid)) return FALSE;

            $r = $this->_db->genQuery('UPDATE area SET width = ?, no_column = ? WHERE id = ?',
                array($width, $num_cols, $panelid));
            if (!$r) {
                $this->errMsg = '(internal) Cannot update width for panel - '.$this->_db->errMsg;
                return FALSE;
            }
        }
        return TRUE;
    }
    
    /**
     * Conexión AMI usada por las acciones de llamada. Las pruebas pueden inyectar un
     * AGI_AsteriskManager2 ya conectado mediante setAMI().
     */
    private $_ami = NULL;

    function setAMI($ami)
    {
        $this->_ami = $ami;
    }

    // Abre (o reutiliza la inyectada) la conexión AMI; NULL y errMsg si falla
    private function _openAMI()
    {
        if (!is_null($this->_ami)) return $this->_ami;
        $ami = new AGI_AsteriskManager2();
        if (!$ami->connect('localhost', 'admin', obtenerClaveAMIAdmin(), 'off')) {
            $this->errMsg = _tr("Error when connecting to Asterisk Manager");
            return NULL;
        }
        return $ami;
    }

    private function _closeAMI($ami)
    {
        // Una conexión inyectada pertenece a quien la inyectó
        if ($ami !== $this->_ami) $ami->disconnect();
    }

    // Extensiones de marcación, códigos de función: solo dígitos, # y *
    private static function _validDialable($s)
    {
        return is_string($s) && preg_match('/^[0-9#*]+$/D', $s) === 1;
    }

    /**
     * Procedimiento que inicia una llamada desde la cuenta que corresponde a
     * $source, a la extensión indicada por $target.
     *
     * @param   string  $source Extensión de la cuenta fuente de la llamada
     * @param   string  $target Extensión a la cual se va a marcar
     *
     * @return  bool    VERDADERO en éxito, FALSO en error
     */
    function callExtension($source, $target)
    {
        // Verificar fuente y destino para que sean números o #*
        if (!self::_validDialable($source)) {
            $this->errMsg = _tr('Invalid source for call');
            return FALSE;
        }
        if (!self::_validDialable($target)) {
            $this->errMsg = _tr('Invalid target for call');
            return FALSE;
        }

        $ami = $this->_openAMI();
        if (is_null($ami)) return FALSE;

        // Leer la cadena de dial para la fuente.
        $dialinfo = $this->_getDialString($ami, $source);
        if ($dialinfo === FALSE) {
            $this->_closeAMI($ami);
            return FALSE;
        }
        list($dialchan, $cidname) = $dialinfo;

        // Originar la llamada ahora: llama a la fuente y al contestar marca el destino
        $cidname = str_replace(array('"', '<', '>'), '', $cidname);
        $r = $ami->send_request('Originate', array(
            'Channel'   =>  $dialchan,
            'Exten'     =>  $target,
            'Context'   =>  'from-internal',
            'Priority'  =>  1,
            'Timeout'   =>  30000,
            'CallerID'  =>  "\"$cidname\" <$source>",
            'Async'     =>  'true',
        ));

        $this->_closeAMI($ami);
        if (!is_array($r) || $r['Response'] != 'Success') {
            $this->errMsg = _tr('(internal) failed to Originate call');
            return FALSE;
        }
        return TRUE;
    }

    /**
     * Procedimiento que cuelga el primer canal activo asociado con la cuenta
     * que posee la extensión indicada. Sólo se consideran canales cuyo nombre
     * es exactamente la cadena de dial de la cuenta seguida del sufijo único
     * de Asterisk (PJSIP/100-0000002a), nunca otra cuenta con el mismo prefijo.
     *
     * @param   string  $target Extensión con un canal activo a colgar
     *
     * @return  bool    VERDADERO en éxito, FALSO en error
     */
    function hangupExtension($target)
    {
        if (!self::_validDialable($target)) {
            $this->errMsg = _tr('Invalid target for call');
            return FALSE;
        }

        $ami = $this->_openAMI();
        if (is_null($ami)) return FALSE;

        $dialinfo = $this->_getDialString($ami, $target);
        if ($dialinfo === FALSE) {
            $this->_closeAMI($ami);
            return FALSE;
        }
        list($dialchan, $cidname) = $dialinfo;

        // Listar los canales activos y buscar el que pertenece exactamente a $dialchan
        $r = $ami->Command('core show channels concise');
        if (!is_array($r) || !isset($r['data'])) {
            $this->errMsg = _tr('(internal) Failed to list channels');
            $this->_closeAMI($ami);
            return FALSE;
        }
        $channel = NULL;
        $regexp = '/^'.preg_quote($dialchan, '/').'-[[:xdigit:]]+$/D';
        foreach (explode("\n", $r['data']) as $s) {
            $tupla = explode('!', trim($s));
            if (count($tupla) >= 11 && preg_match($regexp, $tupla[0])) {
                $channel = $tupla[0];
                break;
            }
        }
        if (is_null($channel)) {
            $this->errMsg = _tr('No active channels for target');
            $this->_closeAMI($ami);
            return FALSE;
        }

        // Colgar el canal que ha sido encontrado
        $r = $ami->Hangup($channel);
        $this->_closeAMI($ami);
        if (!is_array($r) || $r['Response'] != 'Success') {
            $this->errMsg = _tr('(internal) Failed to hangup active channel for target');
            return FALSE;
        }
        return TRUE;
    }

    /**
     * Reinicia las estadísticas (llamadas atendidas/abandonadas, tiempo en espera) de una cola
     * mediante la acción AMI QueueReset.
     *
     * @param   string  $queue  Nombre de la cola (extensión de cola de tlaniaPBX)
     *
     * @return  bool    TRUE si tuvo éxito, FALSE si hubo un error (véase errMsg)
     */
    function resetQueueStats($queue)
    {
        if (!is_string($queue) || !preg_match('/^[A-Za-z0-9_-]{1,64}$/D', $queue)) {
            $this->errMsg = _tr('Invalid queue');
            return FALSE;
        }

        $ami = $this->_openAMI();
        if (is_null($ami)) return FALSE;

        $r = $ami->QueueReset($queue);
        $this->_closeAMI($ami);
        if (!is_array($r) || $r['Response'] != 'Success') {
            $this->errMsg = _tr('(internal) Failed to reset queue statistics').
                ((is_array($r) && isset($r['Message'])) ? ': '.$r['Message'] : '');
            return FALSE;
        }
        return TRUE;
    }

    /**
     * Estadísticas y miembros de colas de la acción AMI QueueStatus
     * (eventos QueueParams + QueueMember), en la forma que muestra el
     * panel de operadora: lista de array('Queue', 'Completed', 'Abandoned', 'Members' =>
     * lista de array('Name', 'Location', 'Status', 'Paused')), con miembros ordenados
     * por Location numérico. Location es la parte de extensión de la interfaz
     * del miembro (PJSIP/101 -> 101, Local/101@from-queue/n -> 101).
     *
     * @return  mixed   lista de colas, o NULL ante un error (véase errMsg)
     */
    function getQueueStats()
    {
        $ami = $this->_openAMI();
        if (is_null($ami)) return NULL;

        $events = $ami->list_request('QueueStatus', array(), 'QueueStatusComplete');
        $this->_closeAMI($ami);
        if (!is_array($events)) {
            $this->errMsg = _tr('(internal) Failed to read queue status');
            return NULL;
        }

        $queues = array();
        $members = array();
        foreach ($events as $ev) {
            if (!isset($ev['Event']) || !isset($ev['Queue'])) continue;
            if ($ev['Event'] == 'QueueParams') {
                if ($ev['Queue'] == 'default') continue;
                $queues[$ev['Queue']] = array(
                    'Queue'     =>  $ev['Queue'],
                    'Completed' =>  isset($ev['Completed']) ? (int)$ev['Completed'] : 0,
                    'Abandoned' =>  isset($ev['Abandoned']) ? (int)$ev['Abandoned'] : 0,
                    'Members'   =>  array(),
                );
            } elseif ($ev['Event'] == 'QueueMember') {
                $interface = isset($ev['Interface']) ? $ev['Interface']
                    : (isset($ev['Location']) ? $ev['Location'] : '');
                if ($interface === '' || strpos($interface, 'Agent/') === 0) continue;
                $members[] = array($ev['Queue'], array(
                    'Name'      =>  isset($ev['MemberName']) ? $ev['MemberName']
                                    : (isset($ev['Name']) ? $ev['Name'] : $interface),
                    'Location'  =>  self::_memberLocation($interface),
                    'Status'    =>  isset($ev['Status']) ? $ev['Status'] : NULL,
                    'Paused'    =>  isset($ev['Paused']) ? $ev['Paused'] : NULL,
                ));
            }
        }
        foreach ($members as $m) {
            if (isset($queues[$m[0]])) $queues[$m[0]]['Members'][] = $m[1];
        }
        foreach (array_keys($queues) as $q) {
            usort($queues[$q]['Members'], function ($a, $b) {
                return intval($a['Location']) <=> intval($b['Location']);
            });
        }
        return array_values($queues);
    }

    // Parte de extensión de la interfaz de un miembro de cola
    private static function _memberLocation($interface)
    {
        $regs = NULL;
        if (preg_match('|^Local/([^@/]+)@|', $interface, $regs)) return $regs[1];
        if (preg_match('|^[A-Za-z0-9]+/([^/@-]+)|', $interface, $regs)) return $regs[1];
        return '';
    }

    /**
     * Leer la cadena de dial para la fuente desde AstDB (DEVICE/<ext>/dial,
     * escrito por tlaniaPBX, p. ej. PJSIP/100). Devuelve array(dial, cidname)
     * o FALSE con errMsg en caso de error.
     */
    private function _getDialString($ami, $source)
    {
        $dialchan = $ami->database_get('DEVICE', "$source/dial");
        if ($dialchan === FALSE || $dialchan === '') {
            $this->errMsg = _tr("Failed to query dialchannel for source extension");
            return FALSE;
        }
        // Una sola cadena tecnología/recurso, sin opciones ni varios destinos
        if (!preg_match('|^[A-Za-z0-9]+/[A-Za-z0-9_.@+#*-]+$|D', $dialchan)) {
            $this->errMsg = _tr("Failed to query dialchannel for source extension");
            return FALSE;
        }
        $cidname = $ami->database_get('AMPUSER', "$source/cidname");
        if ($cidname === FALSE || $cidname === '') $cidname = '(unknown)';

        return array($dialchan, $cidname);
    }

    /**
     * Procedimiento que inicia una llamada desde la cuenta que corresponde a
     * $source, a la extensión de voicemail. La extensión a marcar para el 
     * voicemail se recupera a través de una consulta a la base de datos 
     * FreePBX.
     * 
     * @param   string  $source Extensión de la cuenta fuente de la llamada
     * 
     * @return  bool    VERDADERO en éxito, FALSO en error
     */
    function callExtensionVoicemail($source)
    {
        // Abrir conexión a la base de datos de FreePBX
        $dsn = generarDSNSistema('asteriskuser', 'asterisk');
        $db = new paloDB($dsn);
        if ($db->errMsg != '') {
            $this->errMsg = $db->errMsg;
            return FALSE;
        }
        
        // Consulta del código correspondiente al voicemail
        $target = '*97';   // Valor por omisión de la extensión de voicemail
        $sql =
            'SELECT defaultcode, customcode FROM featurecodes '.
            'WHERE modulename = "voicemail" AND featurename = "myvoicemail"';
        $tupla = $db->getFirstRowQuery($sql, TRUE);
        $db->disconnect();
        if (!is_array($tupla)) {
            $this->errMsg = $db->errMsg;
            return FALSE;
        }
        if (isset($tupla['customcode']) && !is_null($tupla['customcode']))
            $target = $tupla['customcode'];
        elseif (isset($tupla['defaultcode']) && !is_null($tupla['defaultcode']))
            $target = $tupla['defaultcode'];

        return $this->callExtension($source, $target);
    }
}
?>
