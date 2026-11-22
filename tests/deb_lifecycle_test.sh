#!/bin/bash
# shellcheck disable=SC2016,SC2317,SC2034  # check() evaluates its condition text later, in eval (variables are read there)
# Installed tlania-control-panel and its dpkg lifecycle (T15.4c Verify, D25, D40): the
# tlania-framework pass created the menu row and ran setup/installer.php as asterisk on the
# first install (the Operator group granted the panel); remove takes the row out and keeps the
# grants; a reinstall runs "update", never "install", and does not run the installer again (an
# administrator's revocation survives); purge deletes the module record. Runs as root with the
# built package in $TLANIA_DEB_DIR and tlania-pbx, tlania-reports and tlaniapbx installed
# (listed in .github/ci/skip until the deb13 workflow installs them); leaves it installed.
set -u
top=$(cd "$(dirname "$0")/.." && pwd)
pass=0; fail=0
ok()  { pass=$((pass + 1)); echo "PASS: $*"; }
bad() { fail=$((fail + 1)); echo "FAIL: $*"; }
check() { if eval "$2"; then ok "$1"; else bad "$1"; fi; }
finish() { echo "tests: pass=$pass fail=$fail"; [ "$fail" -eq 0 ]; exit $?; }

P=tlania-control-panel
STATE=/var/lib/tlania/modules; LOG=/var/log/tlania/module-sync.log;
[ "$(id -u)" = 0 ] || { bad "runs as root (.github/ci/asroot)"; finish; }
ver=$(dpkg-parsechangelog -l "$top/debian/changelog" -S Version)
deb=${TLANIA_DEB_DIR:-}/${P}_${ver}_all.deb
[ -f "$deb" ] || { bad "built package $deb (TLANIA_DEB_DIR)"; finish; }
[ "$(dpkg-query -W -f='${db:Status-Status}' $P 2>/dev/null)" = installed ] \
    || dpkg -i "$deb" >/dev/null 2>&1
T=$(mktemp -d)
status() { dpkg-query -W -f='${db:Status-Status}' "$P" 2>/dev/null; }
cleanup() { [ "$(status)" = installed ] || dpkg -i "$deb" >/dev/null 2>&1; rm -rf "$T"; }
trap cleanup EXIT

# tlania-menuremove needs the profile tables of tlania-system (not installed here; guide 6.4)
if [ -z "$(sqlite3 /var/www/db/acl.db "select name from sqlite_master where name='acl_user_profile'")" ]; then
    runuser -u asterisk -- sqlite3 /var/www/db/acl.db "CREATE TABLE IF NOT EXISTS acl_profile_properties (id_profile INTEGER NOT NULL,
        property VARCHAR(32) NOT NULL, value VARCHAR(256), PRIMARY KEY (id_profile, property));
        CREATE TABLE IF NOT EXISTS acl_user_profile (id_profile INTEGER NOT NULL, id_user INTEGER NOT NULL,
        id_resource INTEGER NOT NULL, profile VARCHAR(32) NOT NULL, PRIMARY KEY (id_profile));"
fi
menu() { sqlite3 /var/www/db/menu.db "select count(*) from menu where id='$1'"; }
lastlog() { grep " $P " "$LOG" | tail -1; }
opgrant() { sqlite3 /var/www/db/acl.db "select count(*) from acl_group_permission p join acl_resource r on r.id = p.id_resource join acl_group g on g.id = p.id_group where r.name = 'control_panel' and g.name = 'Operator'"; }
# the two privileges only setup/installer.php grants to Operator (menu.xml grants them to administrator)
opprivs() { sqlite3 /var/www/db/acl.db "select count(*) from acl_module_group_permissions gp join acl_module_privileges mp on mp.id = gp.id_module_privilege join acl_resource r on r.id = mp.id_resource join acl_group g on g.id = gp.id_group where r.name = 'control_panel' and g.name = 'Operator' and mp.privilege in ('callcontrol', 'editlayout')"; }
revoke() { runuser -u asterisk -- sqlite3 /var/www/db/acl.db "delete from acl_group_permission where id_resource = (select id from acl_resource where name = 'control_panel') and id_group = (select id from acl_group where name = 'Operator');
    delete from acl_module_group_permissions where id_group = (select id from acl_group where name = 'Operator') and id_module_privilege in (select mp.id from acl_module_privileges mp join acl_resource r on r.id = mp.id_resource where r.name = 'control_panel')"; }

# installed state
check "installed" '[ "$(status)" = installed ]'
check "menu row control_panel present under pbxconfig after the framework pass" '[ "$(menu control_panel)" = 1 ]'
check "installer.php ran as asterisk on the first install: Operator granted the panel and both privileges" '[ "$(opgrant)" -ge 1 ] && [ "$(opprivs)" = 2 ]'
check "module record = installed version" '[ "$(cat "$STATE/$P.version")" = "$ver" ]'
check "tlania-module-sync --check exits 0" 'tlania-module-sync --check >/dev/null'
check "module files root-owned and not writable by the web user" '[ "$(stat -c "%U:%G %a" /var/www/html/modules/control_panel/index.php)" = "root:root 644" ]'

# the administrator revokes the Operator grant: installer=install never grants it again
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
# remove deletes the module's menu and ACL rows (D40); the update recreates them from menu.xml
# (panel access for administrator and Operator, privileges for administrator only) and must
# not run setup/installer.php (installer=install): Operator gets no privilege back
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
check "tlania-module-sync --check exits 0 at the end" 'tlania-module-sync --check >/dev/null'
finish
