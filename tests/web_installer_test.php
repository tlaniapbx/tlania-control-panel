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
 * Prueba de setup/installer.php: la concesión del Panel de Operadora al grupo
 * Operator en el %post del RPM, contra un acl.db simulado (PDO SQLite).
 *
 * Cubierto: acceso al menú (acl_group_permission) y los privilegios de módulo
 * callcontrol/editlayout (acl_module_group_permissions) concedidos solo a
 * Operator, idempotente en una segunda ejecución, sin efecto sin un grupo Operator, aviso
 * y salida 0 sin acl.db, salida 1 con un acl.db dañado, rechaza root.
 *
 * Uso: php tests/web_installer_test.php
 *        CP_REPO=<otra copia> php tests/web_installer_test.php
 * Termina con 1 cuando alguna aserción falla. Los archivos temporales viven en un directorio nuevo
 * bajo el directorio temporal del sistema y se eliminan al salir.
 */

error_reporting(E_ALL);

$repo = getenv('CP_REPO') ? rtrim(getenv('CP_REPO'), '/') : dirname(__DIR__);
$installer = "$repo/setup/installer.php";

$failures = 0;
function check($name, $ok, $detail = '')
{
    global $failures;
    echo ($ok ? 'PASS' : 'FAIL').": $name".((!$ok && $detail !== '') ? "\n  $detail" : '')."\n";
    if (!$ok) $failures++;
}

$scratch = sys_get_temp_dir().'/cp_installer_test_'.bin2hex(random_bytes(6));
mkdir($scratch, 0700);
register_shutdown_function(function () use ($scratch) {
    foreach (glob("$scratch/*/*") as $f) unlink($f);
    foreach (glob("$scratch/*") as $d) rmdir($d);
    rmdir($scratch);
});

/* Ejecuta el instalador en $dir; devuelve array(estado de salida, salida). */
function runInstaller($installer, $dir)
{
    $out = array(); $rc = 0;
    exec(escapeshellarg(PHP_BINARY).' '.escapeshellarg($installer).' '.escapeshellarg($dir).' 2>&1', $out, $rc);
    return array($rc, implode("\n", $out));
}

/* acl.db con las tablas del framework que toca el instalador. */
function makeAclDB($dir, $withOperator = TRUE)
{
    mkdir($dir, 0700);
    $db = new PDO("sqlite:$dir/acl.db");
    $db->exec('CREATE TABLE acl_group (id INTEGER PRIMARY KEY, name VARCHAR(50), description TEXT)');
    $db->exec('CREATE TABLE acl_resource (id INTEGER PRIMARY KEY, name VARCHAR(50), description VARCHAR(180))');
    $db->exec('CREATE TABLE acl_group_permission (id INTEGER PRIMARY KEY, id_action INTEGER NOT NULL, '.
        'id_group INTEGER NOT NULL, id_resource INTEGER NOT NULL)');
    $db->exec('CREATE TABLE acl_module_privileges (id INTEGER NOT NULL PRIMARY KEY, id_resource INTEGER NOT NULL, '.
        'privilege VARCHAR(32) NOT NULL, desc_privilege TEXT)');
    $db->exec('CREATE TABLE acl_module_group_permissions (id INTEGER NOT NULL PRIMARY KEY, '.
        'id_group INTEGER NOT NULL, id_module_privilege INTEGER NOT NULL)');
    $db->exec("INSERT INTO acl_group VALUES (1, 'administrator', ''), (3, 'extension', '')");
    if ($withOperator) $db->exec("INSERT INTO acl_group VALUES (2, 'Operator', '')");
    $db->exec("INSERT INTO acl_resource VALUES (10, 'voicemail', ''), (20, 'control_panel', '')");
    // Lo que deja tlania-menumerge: acceso de administrador y privilegios
    $db->exec("INSERT INTO acl_group_permission (id_action, id_group, id_resource) VALUES (1, 1, 20), (1, 2, 10)");
    $db->exec("INSERT INTO acl_module_privileges VALUES (5, 20, 'callcontrol', ''), (6, 20, 'editlayout', ''), ".
        "(7, 10, 'reportany', '')");
    $db->exec("INSERT INTO acl_module_group_permissions (id_group, id_module_privilege) VALUES (1, 5), (1, 6)");
}

function rows($dir, $sql)
{
    $db = new PDO("sqlite:$dir/acl.db");
    return $db->query($sql)->fetchAll(PDO::FETCH_NUM);
}

check('installer exists', is_file($installer));
if (is_file($installer)) {
    $src = file_get_contents($installer);
    check('installer: no shell execution functions',
        !preg_match('/(^|[^a-zA-Z_>:])(exec|system|passthru|shell_exec|popen|proc_open)\s*\(|`/', $src));
    check('installer: refuses to run as root', strpos($src, 'posix_geteuid() === 0') !== FALSE);

    $dir = "$scratch/ok";
    makeAclDB($dir);
    list($rc, $out) = runInstaller($installer, $dir);
    check('first run exits 0', $rc === 0, $out);
    check('first run reports the grants', strpos($out, 'granted') !== FALSE, $out);
    $perm = 'SELECT id_action, id_group, id_resource FROM acl_group_permission ORDER BY id_group, id_resource';
    $priv = 'SELECT id_group, id_module_privilege FROM acl_module_group_permissions ORDER BY id_group, id_module_privilege';
    check('Operator gets the control_panel resource',
        rows($dir, $perm) == array(array(1, 1, 20), array(1, 2, 10), array(1, 2, 20)), json_encode(rows($dir, $perm)));
    check('Operator gets callcontrol and editlayout only',
        rows($dir, $priv) == array(array(1, 5), array(1, 6), array(2, 5), array(2, 6)), json_encode(rows($dir, $priv)));

    list($rc, $out) = runInstaller($installer, $dir);
    check('second run exits 0', $rc === 0, $out);
    check('second run grants nothing', $out === '', $out);
    check('second run adds no rows', count(rows($dir, $perm)) == 3 && count(rows($dir, $priv)) == 4);

    $dir = "$scratch/nooperator";
    makeAclDB($dir, FALSE);
    list($rc, $out) = runInstaller($installer, $dir);
    check('without an Operator group: exit 0, nothing granted', $rc === 0 && $out === ''
        && count(rows($dir, $perm)) == 2 && count(rows($dir, $priv)) == 2, $out);

    mkdir("$scratch/empty", 0700);
    list($rc, $out) = runInstaller($installer, "$scratch/empty");
    check('without acl.db: notice and exit 0', $rc === 0 && strpos($out, 'NOTICE') !== FALSE, $out);

    mkdir("$scratch/broken", 0700);
    file_put_contents("$scratch/broken/acl.db", 'not a database');
    list($rc, $out) = runInstaller($installer, "$scratch/broken");
    check('broken acl.db: error and exit 1', $rc === 1 && strpos($out, 'ERROR') !== FALSE, $out);
}

echo ($failures == 0) ? "ALL PASS\n" : "$failures FAILED\n";
exit($failures == 0 ? 0 : 1);
