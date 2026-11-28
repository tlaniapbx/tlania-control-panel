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
 * SPDX-FileCopyrightText: 2026 Evert Daniel Romero Garrido <tlaniapbx@gmail.com>
 * SPDX-License-Identifier: GPL-2.0-only
 */
/* vim: set expandtab tabstop=4 softtabstop=4 shiftwidth=4:
  Codificación: UTF-8
  +----------------------------------------------------------------------+
  | Issabel version 5.0                                                  |
  | http://www.issabel.org                                               |
  +----------------------------------------------------------------------+
  | The contents of this file are subject to the General Public License  |
  | (GPL) Version 2 (the "License"); you may not use this file except in |
  | compliance with the License. You may obtain a copy of the License at |
  | http://www.opensource.org/licenses/gpl-license.php                   |
  +----------------------------------------------------------------------+
*/

/*
 * Instalador del módulo tlania-control-panel. El %post del RPM lo ejecuta como
 * usuario asterisk (setsid -w runuser -u asterisk -- /usr/bin/php installer.php)
 * después de tlania-menumerge, nunca como root: acl.db pertenece a asterisk. No ejecuta
 * comandos de shell; SQLite se accede mediante PDO.
 *
 * Concede al grupo Operator el Panel de Operadora (recurso control_panel)
 * y sus privilegios de módulo (callcontrol, editlayout), una sola vez. Los grupos distintos
 * de Operator quedan a cargo del administrador (Group Permission).
 *
 * La base de datos control_panel_design la instala tlania-pbx.
 *
 * Uso: php installer.php [directorio de la base de datos, por defecto /var/www/db]
 * Estado de salida: 0 si tiene éxito (un acl.db ausente es solo un aviso), 1 en caso contrario.
 */

if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
    fwrite(STDERR, "installer.php must not run as root; run it as the asterisk user\n");
    exit(1);
}

$DataBaseRoot = (isset($argv[1]) && $argv[1] !== '') ? rtrim($argv[1], '/') : '/var/www/db';

try {
    grantOperatorControlPanel("$DataBaseRoot/acl.db");
} catch (Throwable $e) {
    fwrite(STDERR, "ERROR: acl.db: ".$e->getMessage()."\n");
    exit(1);
}
exit(0);

function grantOperatorControlPanel($aclDB)
{
    if (!file_exists($aclDB)) {
        echo "NOTICE: $aclDB not found, skipping Operator Panel permissions\n";
        return;
    }
    $db = new PDO("sqlite:$aclDB");
    $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $db->beginTransaction();

    // Acceso al menú
    $n = $db->exec(
        "INSERT INTO acl_group_permission (id_action, id_group, id_resource) ".
        "SELECT 1, g.id, r.id FROM acl_group g, acl_resource r ".
        "WHERE g.name = 'Operator' AND r.name = 'control_panel' ".
        "AND NOT EXISTS (SELECT 1 FROM acl_group_permission p ".
        "WHERE p.id_group = g.id AND p.id_resource = r.id)");
    if ($n > 0) echo "granted the Operator Panel to group Operator\n";

    // Privilegios de módulo declarados en menu.xml (creados por tlania-menumerge)
    $n = $db->exec(
        "INSERT INTO acl_module_group_permissions (id_group, id_module_privilege) ".
        "SELECT g.id, mp.id FROM acl_group g, acl_module_privileges mp, acl_resource r ".
        "WHERE g.name = 'Operator' AND r.name = 'control_panel' ".
        "AND mp.id_resource = r.id AND mp.privilege IN ('callcontrol', 'editlayout') ".
        "AND NOT EXISTS (SELECT 1 FROM acl_module_group_permissions gp ".
        "WHERE gp.id_group = g.id AND gp.id_module_privilege = mp.id)");
    if ($n > 0) echo "granted $n Operator Panel privilege(s) to group Operator\n";

    $db->commit();
}
