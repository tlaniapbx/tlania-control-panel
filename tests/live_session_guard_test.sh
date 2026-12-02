#!/usr/bin/env bash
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
# Verificación en vivo: sin una sesión, la API del Panel del Operador y sus
# bibliotecas y configuraciones PHP no son accesibles. Se ejecuta contra un servidor real; se omite sin PANEL_URL.
#   PANEL_URL=https://<server> bash tests/live_session_guard_test.sh
# Los recursos estáticos de JS/CSS permanecen públicos a propósito (no contienen datos).
[ -n "${PANEL_URL:-}" ] || { echo "SKIP: set PANEL_URL=https://<server> to run"; exit 0; }
fail=0
check() { if [ "$2" = "$3" ]; then echo "PASS: $1"; else echo "FAIL: $1 (got '$2', want '$3')"; fail=1; fi; }
get() { curl -sk --max-time 15 "$PANEL_URL$1"; }
code() { curl -sk --max-time 15 -o /dev/null -w '%{http_code}' "$PANEL_URL$1"; }
for a in getAllData status; do
    out=$(get "/index.php?menu=control_panel&rawmode=yes&action=$a")
    case $out in *'"statusResponse":"ERROR_SESSION"'*) r=ERROR_SESSION ;; *) r="${out:0:80}" ;; esac
    check "rawmode action $a without session answers ERROR_SESSION" "$r" ERROR_SESSION
done
out=$(get "/index.php?menu=control_panel")
case $out in *input_user*) r=login ;; *) r=other ;; esac
check "panel page without session shows the login form" "$r" login
for f in libs/paloControlPanelStatus.class.php libs/paloControlPanelUtils.class.php configs/default.conf.php; do
    check "modules/control_panel/$f is forbidden" "$(code "/modules/control_panel/$f")" 403
done
check "modules/control_panel/index.php alone prints nothing" "$(get /modules/control_panel/index.php | wc -c | tr -d ' ')" 0
exit $fail
