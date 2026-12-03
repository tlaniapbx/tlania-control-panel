#!/bin/bash
# Tlania PBX
# Open Source IP Telephony and Unified Communications
# https://github.com/tlaniapbx
# Based on Issabel 5
#
# Copyright (C) 2026 Evert Daniel Romero Garrido <tlaniapbx@gmail.com>
#
# This program is free software; you can redistribute it and/or modify
# it under the terms of the GNU General Public License as published by
# the Free Software Foundation; either version 2 of the License, or
# (at your option) any later version.
#
# This program is distributed in the hope that it will be useful,
# but WITHOUT ANY WARRANTY; without even the implied warranty of
# MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
# GNU General Public License for more details.
#
# SPDX-FileCopyrightText: 2026 Evert Daniel Romero Garrido <tlaniapbx@gmail.com>
# SPDX-License-Identifier: GPL-2.0-or-later
# shellcheck disable=SC2016,SC2317,SC2034  # check() evalúa el texto de su condición más tarde, con eval (ahí se leen las variables)
# Ciclo de vida de dpkg de tlania-control-panel instalado: la fase de
# tlania-framework creó la fila de menú y ejecutó setup/installer.php como asterisk en la
# primera instalación (se otorgó el panel al grupo Operator); remove elimina la fila y conserva los
# permisos; una reinstalación ejecuta "update", nunca "install", y no vuelve a ejecutar el instalador (la
# revocación de un administrador sobrevive); purge elimina el registro del módulo. Se ejecuta como root con el
# paquete construido en $TLANIA_DEB_DIR (.github/ci/asroot: la CI deb13 lo ejecuta después de instalar
# tlania-framework y tlania-config-helpers); tlania-pbx y tlania-reports se construyen desde los
# clones hermanos y se instalan, tlaniapbx es un paquete de sustitución vacío; deja el paquete instalado.
set -u
top=$(cd "$(dirname "$0")/.." && pwd)
pass=0; fail=0
ok()  { pass=$((pass + 1)); echo "PASS: $*"; }
bad() { fail=$((fail + 1)); echo "FAIL: $*"; }
check() { if eval "$2"; then ok "$1"; else bad "$1"; return 1; fi; }
finish() { echo "tests: pass=$pass fail=$fail"; [ "$fail" -eq 0 ]; exit $?; }

P=tlania-control-panel
STATE=/var/lib/tlania/modules; LOG=/var/log/tlania/module-sync.log;
[ "$(id -u)" = 0 ] || { bad "runs as root (.github/ci/asroot)"; finish; }
ver=$(dpkg-parsechangelog -l "$top/debian/changelog" -S Version)
deb=${TLANIA_DEB_DIR:-}/${P}_${ver}_all.deb
[ -f "$deb" ] || { bad "built package $deb (TLANIA_DEB_DIR)"; finish; }
T=$(mktemp -d)
# los paquetes de Tlania de los que depende este paquete, salvo que estén instalados: tlania-pbx (crea el
# menú pbxconfig bajo el cual va el panel) y tlania-reports se construyen desde los clones hermanos junto
# a este repositorio (el flujo deb13 los clona); tlaniapbx depende (Depends) de tlania-asterisk, que
# el flujo no construye, por lo que es un paquete de sustitución vacío (el procesamiento de módulos no lo necesita), igual
# que tlania-pbx y tlania-reports cuando falta su clon.
installed() { dpkg-query -W -f='${Status}' "$1" 2>/dev/null | grep -q 'ok installed'; }
stub() { # <paquete> <versión>: imprime el .deb de sustitución
    mkdir -p "$T/stub-$1/DEBIAN"
    printf 'Package: %s\nVersion: %s\nArchitecture: all\nMaintainer: test <test@localhost>\nDescription: stand-in for the lifecycle test of %s\n' \
        "$1" "$2" "$P" > "$T/stub-$1/DEBIAN/control"
    dpkg-deb --build "$T/stub-$1" "$T/$1_$2_all.deb" >/dev/null && echo "$T/$1_$2_all.deb"
}
sibling() { # <paquete> <versión> <repositorio>: imprime el .deb construido desde ../<repositorio>, o bien uno de sustitución
    if [ -f "$top/../$3/debian/control" ]; then
        mkdir -p "$T/src" && cp -a "$top/../$3" "$T/src/" \
            && (cd "$T/src/$3" && dpkg-buildpackage -us -uc -b) > "$T/build-$3.log" 2>&1 \
            && ls "$T/src/$1"_*_all.deb && return 0
        tail -20 "$T/build-$3.log" >&2; return 1
    fi
    stub "$1" "$2"
}
debs=""
installed tlaniapbx || debs="$debs $(stub tlaniapbx 2.12.0.27)"
installed tlania-pbx || debs="$debs $(sibling tlania-pbx 5.0.0.20 tlania-pbx)" || { bad "build tlania-pbx"; finish; }
installed tlania-reports || debs="$debs $(sibling tlania-reports 5.0.0.14 tlania-reports)" || { bad "build tlania-reports"; finish; }
export DEBIAN_FRONTEND=noninteractive
if [ -n "${debs// }" ]; then
    apt-get -y -q install $debs > "$T/deps.log" 2>&1 || { tail -20 "$T/deps.log"; bad "install of$debs"; finish; }
fi
[ "$(dpkg-query -W -f='${db:Status-Status}' $P 2>/dev/null)" = installed ] \
    || dpkg -i "$deb" > "$T/install.log" 2>&1 || { tail -20 "$T/install.log"; bad "install $deb"; finish; }
status() { dpkg-query -W -f='${db:Status-Status}' "$P" 2>/dev/null; }
cleanup() { [ "$(status)" = installed ] || dpkg -i "$deb" >/dev/null 2>&1; rm -rf "$T"; }
trap cleanup EXIT

# tlania-menuremove necesita las tablas de perfiles de tlania-system (no instalado aquí)
if [ -z "$(sqlite3 /var/www/db/acl.db "select name from sqlite_master where name='acl_user_profile'")" ]; then
    runuser -u asterisk -- sqlite3 /var/www/db/acl.db "CREATE TABLE IF NOT EXISTS acl_profile_properties (id_profile INTEGER NOT NULL,
        property VARCHAR(32) NOT NULL, value VARCHAR(256), PRIMARY KEY (id_profile, property));
        CREATE TABLE IF NOT EXISTS acl_user_profile (id_profile INTEGER NOT NULL, id_user INTEGER NOT NULL,
        id_resource INTEGER NOT NULL, profile VARCHAR(32) NOT NULL, PRIMARY KEY (id_profile));"
fi
# tlania-module-sync --check reporta cada módulo: este paquete no debe estar pendiente; lo que
# reporta para los módulos hermanos (tlania-pbx y tlania-reports, construidos aquí) se imprime, no se
# verifica (sin MariaDB en ejecución su SQL queda en cola)
nopending() { tlania-module-sync --check > "$T/check" 2>&1 && return 0; cat "$T/check"; ! grep -q "^pending: $P " "$T/check"; }
menu() { sqlite3 /var/www/db/menu.db "select count(*) from menu where id='$1'"; }
lastlog() { grep " $P " "$LOG" | tail -1; }
opgrant() { sqlite3 /var/www/db/acl.db "select count(*) from acl_group_permission p join acl_resource r on r.id = p.id_resource join acl_group g on g.id = p.id_group where r.name = 'control_panel' and g.name = 'Operator'"; }
# los dos privilegios que solo setup/installer.php otorga a Operator (menu.xml los otorga a administrator)
opprivs() { sqlite3 /var/www/db/acl.db "select count(*) from acl_module_group_permissions gp join acl_module_privileges mp on mp.id = gp.id_module_privilege join acl_resource r on r.id = mp.id_resource join acl_group g on g.id = gp.id_group where r.name = 'control_panel' and g.name = 'Operator' and mp.privilege in ('callcontrol', 'editlayout')"; }
revoke() { runuser -u asterisk -- sqlite3 /var/www/db/acl.db "delete from acl_group_permission where id_resource = (select id from acl_resource where name = 'control_panel') and id_group = (select id from acl_group where name = 'Operator');
    delete from acl_module_group_permissions where id_group = (select id from acl_group where name = 'Operator') and id_module_privilege in (select mp.id from acl_module_privileges mp join acl_resource r on r.id = mp.id_resource where r.name = 'control_panel')"; }

# installed state
check "installed" '[ "$(status)" = installed ]'
check "menu row control_panel present under pbxconfig after the framework pass" '[ "$(menu control_panel)" = 1 ]'
check "installer.php ran as asterisk on the first install: Operator granted the panel and both privileges" '[ "$(opgrant)" -ge 1 ] && [ "$(opprivs)" = 2 ]'
check "module record = installed version" '[ "$(cat "$STATE/$P.version")" = "$ver" ]'
check "tlania-module-sync --check: $P not pending" 'nopending'
check "module files root-owned and not writable by the web user" '[ "$(stat -c "%U:%G %a" /var/www/html/modules/control_panel/index.php)" = "root:root 644" ]'

# el administrador revoca el permiso de Operator: installer=install nunca lo otorga de nuevo
revoke
check "revoked the Operator grant and privileges" '[ "$(opgrant)" = 0 ] && [ "$(opprivs)" = 0 ]'
dpkg -i "$deb" > "$T/out" 2>&1; rc=$?
check "reinstall of the installed version: the revocation survives" '[ "$rc" = 0 ] && [ "$(opgrant)" = 0 ] && [ "$(opprivs)" = 0 ]'

dpkg -r $P > "$T/out" 2>&1; rc=$?
check "remove: dpkg succeeds" '[ "$rc" = 0 ]'
check "remove: the pass logged removed" 'lastlog | grep -q "$P removed ok"'
check "remove: menu row gone" '[ "$(menu control_panel)" = 0 ]'
check "remove: record kept with state removed" '[ -e "$STATE/$P.version" ] && [ -e "$STATE/$P.removed" ]'

dpkg -i "$deb" > "$T/out" 2>&1; rc=$?
check "reinstall after remove: dpkg succeeds" '[ "$rc" = 0 ]'
check "reinstall after remove: update, never install" 'lastlog | grep -q "$P update ok"'
check "reinstall after remove: menu row back" '[ "$(menu control_panel)" = 1 ] && [ ! -e "$STATE/$P.removed" ]'
# remove elimina las filas de menú y ACL del módulo; el update las recrea desde menu.xml
# (acceso al panel para administrator y Operator, privilegios solo para administrator) y no debe
# ejecutar setup/installer.php (installer=install): Operator no recupera ningún privilegio
check "reinstall after remove: installer not run again (no Operator privilege granted)" '[ "$(opprivs)" = 0 ]'
check "reinstall after remove: panel access back from menu.xml" '[ "$(opgrant)" -ge 1 ]'

dpkg -i "$deb" > "$T/out" 2>&1
n=$(grep -c " $P " "$LOG")
dpkg -i "$deb" > "$T/out" 2>&1
check "reinstall of the same version runs no tool" '[ "$(grep -c " $P " "$LOG")" = "$n" ] || lastlog | grep -q "$P current"'

dpkg --purge $P > "$T/out" 2>&1; rc=$?
check "purge: dpkg succeeds" '[ "$rc" = 0 ]'
check "purge: record and request gone" '[ -z "$(ls "$STATE" | grep "^$P\.")" ]'
check "purge: menu row gone" '[ "$(menu control_panel)" = 0 ]'
check "purge: nothing of the package left on disk" '[ ! -e /var/www/html/modules/control_panel ] && [ ! -e /usr/share/tlania/module_installer/$P ]'

dpkg -i "$deb" > "$T/out" 2>&1; rc=$?
check "install after purge: install action, menu rows present" '[ "$rc" = 0 ] && lastlog | grep -q "$P install ok" && [ "$(menu control_panel)" = 1 ]'
check "install after purge: the installer grants the Operator group again (first install)" '[ "$(opgrant)" -ge 1 ] && [ "$(opprivs)" = 2 ]'
check "tlania-module-sync --check: $P not pending at the end" 'nopending'
finish
