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
 * paloDB simulado: responde consultas desde $GLOBALS['AMI_TEST_DB'], una lista de
 * pares array(subcadena sql, filas). Gana la primera entrada que coincida.
 */
class paloDB
{
    public $errMsg = '';
    public $dsn;

    function __construct($dsn) { $this->dsn = $dsn; }

    private function _match($sql)
    {
        $tables = isset($GLOBALS['AMI_TEST_DB']) ? $GLOBALS['AMI_TEST_DB'] : array();
        foreach ($tables as $entry) {
            if (strpos($sql, $entry[0]) !== FALSE) return $entry[1];
        }
        return array();
    }

    function fetchTable($sql, $assoc = FALSE, $params = array()) { return $this->_match($sql); }

    function getFirstRowQuery($sql, $assoc = FALSE, $params = array())
    {
        $rows = $this->_match($sql);
        return count($rows) ? $rows[0] : array();
    }

    function genQuery($sql, $params = array()) { return TRUE; }
    function disconnect() {}
}
