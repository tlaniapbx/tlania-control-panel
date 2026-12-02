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
# Verificación de relaciones del .deb construido de este repositorio: sin Provides/Replaces/Breaks/Conflicts, y ninguna
# relación de paquete nombra un paquete de la marca anterior (las líneas Obsoletes/Provides del spec se
# eliminan, no se traducen). Los nombres antiguos aparecen solo en la línea de esa verificación (la compuerta
# de marca conserva esa línea en tests/). Paquetes: $TLANIA_DEB_DIR (exportado por
# .github/ci/deb13.sh). Falla, nunca omite, cuando no está definido.
# Uso: TLANIA_DEB_DIR=<directorio con el .deb> bash tests/deb_relations_test.sh
set -u
top=$(cd "$(dirname "$0")/.." && pwd)
pass=0; fail=0
ok()  { pass=$((pass + 1)); echo "PASS: $*"; }
bad() { fail=$((fail + 1)); echo "FAIL: $*"; }
finish() { echo "tests: pass=$pass fail=$fail"; [ "$fail" -eq 0 ]; exit $?; }

[ -n "${TLANIA_DEB_DIR:-}" ] || { bad "TLANIA_DEB_DIR names the directory of the built packages"; finish; }
ver=$(dpkg-parsechangelog -l "$top/debian/changelog" -S Version 2>/dev/null)
for P in $(sed -n 's/^Package: *//p' "$top/debian/control"); do
    deb=$TLANIA_DEB_DIR/${P}_${ver}_all.deb
    [ -f "$deb" ] || { bad "built package $(basename "$deb") in $TLANIA_DEB_DIR"; continue; }
    rel=$(for f in Provides Replaces Breaks Conflicts; do dpkg-deb -f "$deb" "$f"; done)
    if [ -z "$rel" ]; then ok "$P: no Provides/Replaces/Breaks/Conflicts"; else bad "$P: relations $rel"; fi
    deps=$(for f in Depends Pre-Depends Recommends Suggests Enhances; do dpkg-deb -f "$deb" "$f"; done)
    if ! grep -qiE "issabel|elastix" <<< "$deps"; then ok "$P: R3: no relation names issabel or elastix"; else bad "$P: R3: no relation names issabel or elastix ($deps)"; fi
done
finish
