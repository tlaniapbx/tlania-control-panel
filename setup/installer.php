<?php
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
 * issabel-control-panel module installer. The RPM %post runs it as the
 * asterisk user (setsid -w runuser -u asterisk -- /usr/bin/php installer.php)
 * after issabel-menumerge, never as root: acl.db belongs to asterisk. It runs
 * no shell commands; SQLite is accessed through PDO.
 *
 * It grants the Operator group the Operator Panel (resource control_panel)
 * and its module privileges (callcontrol, editlayout), once. Groups other
 * than Operator are left to the administrator (Group Permission).
 *
 * The control_panel_design database is installed by issabel-pbx.
 *
 * Usage: php installer.php [database directory, default /var/www/db]
 * Exit status: 0 on success (a missing acl.db is only a notice), 1 otherwise.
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

    // Menu access
    $n = $db->exec(
        "INSERT INTO acl_group_permission (id_action, id_group, id_resource) ".
        "SELECT 1, g.id, r.id FROM acl_group g, acl_resource r ".
        "WHERE g.name = 'Operator' AND r.name = 'control_panel' ".
        "AND NOT EXISTS (SELECT 1 FROM acl_group_permission p ".
        "WHERE p.id_group = g.id AND p.id_resource = r.id)");
    if ($n > 0) echo "granted the Operator Panel to group Operator\n";

    // Module privileges declared in menu.xml (created by issabel-menumerge)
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
