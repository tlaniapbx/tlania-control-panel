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
 * Sustituto mínimo de la clase base AGI_AsteriskManager incluida con
 * tlaniaPBX (agi-bin/phpagi-asmanager.php). AGI_AsteriskManager2 implementa
 * el manejo de sockets y cada acción AMI que usa el panel, de modo que las pruebas solo
 * necesitan las propiedades y el logger del padre.
 */
class AGI_AsteriskManager
{
    public $socket = NULL;
    public $server;
    public $port;
    public $pagi = FALSE;
    public $event_handlers;
    public $logged = array();

    function __construct($config = NULL, $optconfig = array()) {}

    function log($message, $level = 1)
    {
        $this->logged[] = $message;
    }
}
