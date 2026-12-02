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
# shellcheck disable=SC2016,SC2317,SC2034  # dcheck() evalúa el texto de su condición más tarde, con eval (ahí se leen las variables)
# .deb construido de tlania-control-panel más verificaciones estáticas de menu.xml,
# setup/installer.php y las fuentes del módulo. Las verificaciones del paquete leen el propio paquete con
# dpkg-deb (sin analizar el spec). Paquetes: $TLANIA_DEB_DIR (exportado por .github/ci/deb13.sh).
# Falla, nunca omite, cuando no está definido.
# Uso: TLANIA_DEB_DIR=<directorio con el .deb> bash tests/packaging_test.sh
#        CP_REPO=<otra copia> TLANIA_DEB_DIR=... bash tests/packaging_test.sh
set -u

REPO=${CP_REPO:-$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)}
INSTALLER=$REPO/setup/installer.php
MODULE=$REPO/control_panel
JS=$MODULE/themes/default/js/javascript.js
TPL=$MODULE/themes/default/panel.tpl

fails=0; passes=0
pass() { echo "PASS: $*"; passes=$((passes + 1)); }
fail() { echo "FAIL: $*"; fails=$((fails + 1)); }
# check "descripción" comando...: PASS cuando el comando tiene éxito
check() { local d=$1; shift; if "$@" >/dev/null 2>&1; then pass "$d"; else fail "$d"; fi; }
# refute "descripción" comando...: PASS cuando el comando falla (patrón ausente)
refute() { local d=$1; shift; if "$@" >/dev/null 2>&1; then fail "$d"; else pass "$d"; fi; }
# dcheck "descripción" 'condición': PASS cuando el texto de la condición, evaluado, tiene éxito
dcheck() { if eval "$2" >/dev/null 2>&1; then pass "$1"; else fail "$1"; fi; }
finish() { echo "tests: pass=$passes fail=$fails"; [ "$fails" -eq 0 ]; exit $?; }

# --- menu.xml ---
check "menu.xml: well-formed" php -r 'exit(simplexml_load_file($argv[1]) === false ? 1 : 0);' "$REPO/menu.xml"
check "menu.xml: control_panel under pbxconfig" \
    grep -Eq 'menuid="control_panel"[^>]*parent="pbxconfig"' "$REPO/menu.xml"
check "menu.xml: Operator group listed" grep -Eq '<group id="2" name="Operator"' "$REPO/menu.xml"
check "menu.xml: callcontrol privilege" grep -q '<privilege name="callcontrol"' "$REPO/menu.xml"
check "menu.xml: editlayout privilege" grep -q '<privilege name="editlayout"' "$REPO/menu.xml"

# --- installer.php ---
check "installer: php -l" php -l "$INSTALLER"
refute "installer: no shell execution functions" \
    grep -Eq '(^|[^a-zA-Z_>:])(exec|system|passthru|shell_exec|popen|proc_open)[[:space:]]*\(|`' "$INSTALLER"
refute "installer: no /tmp paths" grep -q '/tmp' "$INSTALLER"
check "installer: refuses to run as root" grep -q 'posix_geteuid() === 0' "$INSTALLER"
check "installer: uses PDO" grep -q 'new PDO(' "$INSTALLER"

# --- module sources ---
refute "module: libs/utilities.php is gone" test -e "$MODULE/libs/utilities.php"
refute "module: libs/config.php is gone" test -e "$MODULE/libs/config.php"
refute "module: no shell execution in the module" \
    grep -REq '(^|[^a-zA-Z_>:])(shell_exec|passthru|popen|proc_open)[[:space:]]*\(' --include='*.php' "$MODULE"
refute "module: no hard-coded SQLite3 path in index.php" grep -q "new SQLite3(" "$MODULE/index.php"
refute "js: no request to utilities.php" grep -q 'utilities\.php' "$JS"
refute "js: no request to the missing buttonActions.php" grep -q 'buttonActions\.php' "$JS"
refute "js: no \$.post without the CSRF token" grep -q '\$\.post(' "$JS"
refute "js: no fetch() without the CSRF token" grep -q 'fetch(' "$JS"
check "js: POST helper sends the CSRF field" grep -q "data\['control_panel_csrf'\] = token" "$JS"
check "js: POST helper sends the X-CSRF-Token header" grep -q "'X-CSRF-Token': token" "$JS"
check "js: queue reset goes through index.php" grep -q "action:     'resetQueueStats'" "$JS"
check "js: queue statistics come from index.php" grep -q "action: 'queueStats'" "$JS"
check "js: double click calls hangupExtension" grep -Eq "^[[:space:]]+action:[[:space:]]+'hangupExtension'" "$JS"
check "js: queue member names are text nodes" grep -q 'document.createTextNode(text)' "$JS"
refute "js: no innerHTML built from queue member data" \
    grep -Eq 'member\.Name[[:space:]]*\+|\+[[:space:]]*item\.MemberName' "$JS"
check "js: only markupNode() assigns innerHTML" test "$(grep -c 'innerHTML' "$JS")" -eq 1
refute "js: no CDN references" grep -Eq "src=['\"]https?://|url:[[:space:]]*['\"]https?://" "$JS" "$TPL"
check "node --check javascript.js" node --check "$JS"
while IFS= read -r f; do
    check "php -l ${f#"$REPO"/}" php -l "$f"
done < <(find "$MODULE" "$REPO/setup" -name '*.php' -o -name '*.lang' | sort)


# --- el paquete construido -------------------------------------------------------------------------
P=tlania-control-panel
[ -n "${TLANIA_DEB_DIR:-}" ] || { fail "TLANIA_DEB_DIR names the directory of the built packages"; finish; }
ver=$(dpkg-parsechangelog -l "$REPO/debian/changelog" -S Version 2>/dev/null)
deb=$TLANIA_DEB_DIR/${P}_${ver}_all.deb
[ -f "$deb" ] || { fail "built package $(basename "$deb") in $TLANIA_DEB_DIR"; finish; }
T=$(mktemp -d); trap 'rm -rf "$T"' EXIT
dpkg-deb -c "$deb" | awk '{ print $1, $2, $6 }' | sed 's| \./| /|' > "$T/list"
dpkg-deb -e "$deb" "$T/ctl"
has()   { awk '{ print $3 }' "$T/list" | grep -qx "$1"; }
field() { dpkg-deb -f "$deb" "$1"; }
inst=/usr/share/tlania/module_installer/$P

# campos de control
dcheck "version continues the RPM line (5.0.0-7 -> 5.0.0.8 or later)" 'dpkg --compare-versions "$ver" ge 5.0.0.8'
dcheck "changelog distribution trixie" '[ "$(dpkg-parsechangelog -l "$REPO/debian/changelog" -S Distribution)" = trixie ]'
dcheck "source format 3.0 (native)" '[ "$(cat "$REPO/debian/source/format")" = "3.0 (native)" ]'
dcheck "Architecture: all" '[ "$(field Architecture)" = all ]'
dcheck "Section: web" '[ "$(field Section)" = web ]'
dep=$(field Depends)
for p in tlania-framework tlania-config-helpers tlania-pbx tlania-reports tlaniapbx php-cli php8.4-cli php8.4-sqlite3; do
    dcheck "Depends names $p" 'tr "," "\n" <<< "$dep" | grep -qE "^ *$p( |\$)"'
done
dcheck "Depends: tlania-framework (>= 5.0.0.31) (corrected module trigger)" 'grep -q "tlania-framework (>= 5.0.0.31)" <<< "$dep"'
dcheck "Depends: tlania-pbx (>= 5.0.0.20) (control_panel_design database, pbxconfig menu)" 'grep -q "tlania-pbx (>= 5.0.0.20)" <<< "$dep"'
dcheck "Depends: tlania-reports (>= 5.0.0.14) (paloSantoTrunk.class.php)" 'grep -q "tlania-reports (>= 5.0.0.14)" <<< "$dep"'
dcheck "Depends: tlaniapbx (>= 2.12.0.27) (AGI_AsteriskManager)" 'grep -q "tlaniapbx (>= 2.12.0.27)" <<< "$dep"'

# contenido
dcheck "installer directory without version: menu.xml, module.conf, setup/installer.php" \
    'has "$inst/menu.xml" && has "$inst/module.conf" && has "$inst/setup/installer.php"'
dcheck "module files under /var/www/html/modules/control_panel" 'has /var/www/html/modules/control_panel/index.php'
dcheck "package owns nothing else under /var/www/html" '! awk "{print \$3}" "$T/list" | grep -E "^/var/www/html/" | grep -vqE "^/var/www/html/(modules/?|modules/control_panel(/.*)?)?\$"'
modconf=$(dpkg-deb --fsys-tarfile "$deb" | tar -xO ".$inst/module.conf")
dcheck "module.conf: menu_remove=control_panel" 'grep -qx "menu_remove=control_panel" <<< "$modconf"'
dcheck "module.conf: installer=install (Operator grant only on the first install)" 'grep -qx "installer=install" <<< "$modconf"'
dcheck "module.conf: no database of its own (control_panel_design ships with tlania-pbx)" 'grep -qx "db=" <<< "$modconf"'
dcheck "R9: nothing under /usr/local, /tftpboot or /etc/init.d" '! awk "{print \$3}" "$T/list" | grep -qE "^/(usr/local|tftpboot|etc/init\.d)(/|$)"'
dcheck "R7: every file root:root in the archive" '! awk "\$2 != \"root/root\"" "$T/list" | grep -q .'
dcheck "no world-writable file" '! awk "\$1 ~ /^-.......w/" "$T/list" | grep -q .'
dcheck "no executable file (PHP run by php-fpm or php, data files)" '! awk "\$1 ~ /^-..x/" "$T/list" | grep -q .'
dcheck "no conffiles" '[ ! -s "$T/ctl/conffiles" ]'
dcheck "no triggers file (a module never declares interest, R5)" '[ ! -e "$T/ctl/triggers" ]'

# scripts de mantenedor: solo la solicitud de purga de postrm
dcheck "no postinst/prerm of its own (debhelper adds none either)" '[ ! -e "$T/ctl/postinst" ] && [ ! -e "$T/ctl/prerm" ]'
for s in preinst postinst prerm postrm; do
    [ -f "$T/ctl/$s" ] || continue
    dcheck "$s: shellcheck -s sh clean" 'shellcheck -s sh "$T/ctl/$s"'
    dcheck "$s: set -e" 'grep -qx "set -e" "$T/ctl/$s"'
    dcheck "$s: never runs the menu/DB tools (R5)" '! grep -qE "tlania-(menumerge|menuremove|dbprocess)|installer\.php" "$T/ctl/$s"'
done
dcheck "postrm purge files the purge request and activates the trigger" \
    'grep -q "$P.purge" "$T/ctl/postrm" && grep -q "dpkg-trigger --no-await /usr/share/tlania/module_installer" "$T/ctl/postrm"'
dcheck "postrm handles every case of \$1 (R4)" 'grep -qE "remove\|upgrade\|failed-upgrade\|abort-install\|abort-upgrade\|disappear\)" "$T/ctl/postrm"'
finish
