#!/bin/bash
# Comprobaciones estáticas de empaquetado de tlania-control-panel (Panel de Operadora) en EL10
# (AlmaLinux 10, dnf, PHP 8.5, Asterisk 24).
# Uso: bash tests/packaging_test.sh   (desde cualquier lugar; termina con 1 ante cualquier FAIL)
#        CP_REPO=<otra copia> bash tests/packaging_test.sh
set -u

REPO=${CP_REPO:-$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)}
SPEC=$REPO/tlania-control-panel.spec
INSTALLER=$REPO/setup/installer.php
MODULE=$REPO/control_panel
JS=$MODULE/themes/default/js/javascript.js
TPL=$MODULE/themes/default/panel.tpl

fails=0
pass() { echo "PASS: $*"; }
fail() { echo "FAIL: $*"; fails=$((fails + 1)); }
# check "description" command...: PASS cuando el comando tiene éxito
check() { local d=$1; shift; if "$@" >/dev/null 2>&1; then pass "$d"; else fail "$d"; fi; }
# refute "description" command...: PASS cuando el comando falla (patrón ausente)
refute() { local d=$1; shift; if "$@" >/dev/null 2>&1; then fail "$d"; else pass "$d"; fi; }

check "spec: tlania-control-panel.spec exists" test -f "$SPEC"
[ -f "$SPEC" ] || SPEC=/dev/null

# Spec sin %changelog (el historial puede mencionar cosas eliminadas).
BODY=$(sed '/^%changelog/,$d' "$SPEC")
# Solo scriptlets (%pre, %post, %preun, ...), hasta %files.
SCRIPTS=$(sed -n '/^%\(pre\|post\|preun\|postun\)\b/,/^%files/p' "$SPEC")
# Cuerpo del spec sin líneas de comentario.
CODE=$(grep -Ev '^[[:space:]]*#' <<<"$BODY")
# Solo la sección %files.
FILES=$(sed -n '/^%files/,/^%changelog/p' "$SPEC")

# --- spec: encabezado ---
check "spec: Name tlania-control-panel" grep -Eq '^Name:[[:space:]]*tlania-control-panel$' <<<"$BODY"
check "spec: Version 5.0.0" grep -Eq '^Version:[[:space:]]*5\.0\.0$' <<<"$BODY"
check "spec: Release 7" grep -Eq '^Release:[[:space:]]*7$' <<<"$BODY"
check "spec: obsoletes the old package name up to this release (D5)" \
    grep -Eq '^Obsoletes:[[:space:]]*issabel-control-panel[[:space:]]*<[[:space:]]*5\.0\.0-7$' <<<"$BODY"
check "spec: provides the old package name (D5)" \
    grep -Eq '^Provides:[[:space:]]*issabel-control-panel[[:space:]]*=[[:space:]]*%\{version\}-%\{release\}$' <<<"$BODY"
check "spec: %changelog entry for the rename" grep -Eq '^\* Sat Nov 21 2026 .* - 5\.0\.0-7$' "$SPEC"
check "spec: Operator grant only on first install" grep -Pzq 'if \[ \$1 -eq 1 \] ; then\n    if ! setsid -w runuser -u asterisk' <<<"$BODY"
check "spec: noarch" grep -Eq '^BuildArch:[[:space:]]*noarch$' <<<"$BODY"
check "spec: has a %changelog entry" grep -Eq '^\* .* - 5\.0\.0-1$' "$SPEC"

# --- spec: dependencias ---
refute "spec: no yum dependency" grep -Eq '^Requires(\([a-z,]+\))?:.*\byum\b' <<<"$BODY"
refute "spec: no file requires on /bin or /sbin paths" \
    grep -Eq '^(Requires|Requires\([a-z,]+\)):[[:space:]]*/(s?bin)/' <<<"$BODY"
check "spec: requires tlania-framework >= 5.0.0-11" \
    grep -Eq '^Requires:[[:space:]]*tlania-framework[[:space:]]*>=[[:space:]]*5\.0\.0-11' <<<"$BODY"
check "spec: requires tlania-pbx (control_panel_design schema)" grep -Eq '^Requires:[[:space:]]*tlania-pbx\b' <<<"$BODY"
check "spec: requires tlania-reports (paloSantoTrunk)" grep -Eq '^Requires:[[:space:]]*tlania-reports\b' <<<"$BODY"
check "spec: requires tlaniaPBX (phpagi-asmanager)" grep -Eq '^Requires:[[:space:]]*tlaniaPBX\b' <<<"$BODY"
check "spec: requires php-pdo" grep -Eq '^Requires:[[:space:]]*php-pdo$' <<<"$BODY"
check "spec: %post requires php-cli" grep -Eq '^Requires\(post\):[[:space:]]*php-cli' <<<"$BODY"
check "spec: %post requires php-pdo" grep -Eq '^Requires\(post\):[[:space:]]*php-pdo' <<<"$BODY"
check "spec: %post requires util-linux (runuser, setsid)" grep -Eq '^Requires\(post\):[[:space:]]*util-linux' <<<"$BODY"
refute "spec: no sqlite CLI dependency (installer uses PDO)" grep -Eq '^Requires(\([a-z,]+\))?:[[:space:]]*sqlite([[:space:]]|$)' <<<"$BODY"

# --- spec: scriptlets ---
refute "spec: no /tmp/ paths" grep -q '/tmp/' <<<"$BODY"
refute "spec: no /tmp/new_module" grep -q 'new_module' <<<"$BODY"
refute "spec: no backtick command substitution in scriptlets" grep -q '`' <<<"$SCRIPTS"
refute "spec: no \$( ) command substitution in scriptlets" grep -q '\$(' <<<"$SCRIPTS"
refute "spec: no sqlite3 CLI in scriptlets" grep -Eq '^[^#]*sqlite3' <<<"$SCRIPTS"
refute "spec: no chown in scriptlets" grep -Eq '(^|[[:space:]])chown[[:space:]]' <<<"$SCRIPTS"
refute "spec: no unescaped rpm query tags in scriptlets" grep -Eq '%\{(VERSION|RELEASE|NAME)\}' <<<"$SCRIPTS"
check "spec: %post runs tlania-menumerge on menu.xml" grep -Eq 'tlania-menumerge "\$pathModule/menu.xml"' <<<"$SCRIPTS"
check "spec: installer.php runs as asterisk without a shell" \
    grep -Eq 'setsid -w runuser -u asterisk -- /usr/bin/php "\$pathModule/setup/installer\.php"' <<<"$SCRIPTS"
check "spec: %preun removes the menu only on erase" grep -Eq 'tlania-menuremove "%\{modname\}"' <<<"$SCRIPTS"
check "spec: modname is control_panel" grep -Eq '^%define modname control_panel$' <<<"$BODY"
refute "spec: does not install the control_panel_design schema (tlania-pbx does)" \
    grep -Eq 'tlania-dbprocess|control_panel_design' <<<"$CODE"

# --- spec: %files ---
refute "%files: does not claim /var/www/html/modules/*" grep -Eq '^/var/www/html/modules/\*' <<<"$FILES"
check "%files: owns only the control_panel module" grep -Eq '^/var/www/html/modules/control_panel$' <<<"$FILES"
check "%files: root-owned by default" grep -Eq '^%defattr\(-, *root, *root' <<<"$FILES"
check "%files: owns its module_installer directory only" \
    grep -Eq '^/usr/share/tlania/module_installer/%\{name\}-%\{version\}-%\{release\}$' <<<"$FILES"
refute "%files: no module_installer/* glob" grep -Eq '^/usr/share/tlania/module_installer/\*' <<<"$FILES"
check "%install: moves only control_panel into modules" grep -Eq '^mv control_panel ' <<<"$BODY"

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

# --- módulos fuente ---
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
for f in $(find "$MODULE" "$REPO/setup" -name '*.php' -o -name '*.lang'); do
    check "php -l ${f#"$REPO"/}" php -l "$f"
done

if [ "$fails" -eq 0 ]; then echo "ALL PASS"; else echo "$fails FAILED"; fi
[ "$fails" -eq 0 ]
