```
  ___               _          _ 
 |_ _|___ ___  __ _| |__   ___| |
  | |/ __/ __|/ _` | '_ \ / _ \ |
  | |\__ \__ \ (_| | |_) |  __/ |
 |___|___/___/\__,_|_.__/ \___|_|
```

Tlania es una distribución y una interfaz gráfica de código abierto para sistemas de comunicaciones unificadas, basada en [Issabel](https://www.issabel.org/ "Sitio de Issabel").

Usa como núcleo el software de PBX de código abierto [Asterisk©](http://www.asterisk.org/ "Página de Asterisk").

Panel operador
----

Módulo **Operator Panel** (`control_panel`, menú PBX): muestra en tiempo real extensiones,
colas, troncales, conferencias y llamadas estacionadas, y permite originar llamadas
arrastrando una extensión sobre otra, colgar (doble clic sobre el teléfono, con
confirmación), enviar al buzón de voz y reiniciar las estadísticas de una cola.

El panel original lo mantiene la comunidad de Issabel (gracias a Julio Pacheco y a la comunidad de Issabel en Telegram, https://t.me/IssabelPBXip).

Modernización (rama `modernization`)
----

Este fork porta el módulo a **AlmaLinux 10 + PHP 8.5 (Remi) + MariaDB 11.8 + Asterisk 24**,
junto con los forks `framework`, `firstboot`, `config_helpers`, `tlaniaPBX`, `pbx`, `system`
y `my_extension`. Upstream retiró el panel del módulo PBX (`pbx`); aquí vuelve como paquete propio.

- **Empaquetado:** RPM propio `tlania-control-panel` (`tlania-control-panel.spec`); ya no se
  copia la carpeta a mano ni se editan `acl.db`/`menu.db` con `sqlite3`. El `%post` registra el
  menú (`menu.xml`, bajo PBX) y corre `setup/installer.php` como el usuario `asterisk`, que da al
  grupo Operator acceso al panel y sus privilegios. La base `control_panel_design` la sigue
  instalando `tlania-pbx`. Requiere `tlania-framework >= 5.0.0-7`, `tlania-pbx`,
  `tlania-reports` (`paloSantoTrunk`) y `tlaniaPBX` (`phpagi-asmanager`).
- **Seguridad:** se eliminaron `libs/utilities.php` (ejecutaba `asterisk -rx` con datos del
  pedido, sin autenticación) y `libs/config.php`. El reinicio de estadísticas de cola pasa por
  `index.php?action=resetQueueStats` (AMI `QueueReset`, nombre de cola validado) y los datos de
  colas por `index.php?action=queueStats`, ambos detrás de la sesión. Toda acción POST exige el
  token CSRF de la sesión (campo `control_panel_csrf` o cabecera `X-CSRF-Token`); GET solo lee.
  Los nombres de miembros de cola y de paneles se muestran escapados.
- **Permisos por acción:** privilegios del módulo `callcontrol` (originar, colgar, buzón de voz,
  reiniciar colas) y `editlayout` (renombrar y redimensionar paneles, mover extensiones),
  asignables por grupo en Permisos de grupo; administrador y Operator los tienen por omisión.
- **PHP 8.5 y Asterisk 24:** el módulo corre sin avisos con `E_ALL`, usa `paloDB` (PDO) en lugar
  de una ruta SQLite fija, y la vista en tiempo real se adapta a los eventos de Asterisk 24
  (PJSIP, puentes, estacionamiento, ConfBridge).

Las bibliotecas de interfaz (jQuery 1.8.3, Ember 1.5.1, Handlebars 1.3) siguen incluidas en el
módulo; su actualización queda pendiente porque implica reescribir la interfaz.

**Instalación:** `dnf install tlania-control-panel` (o el RPM construido desde este
repositorio con `rpmbuild`).

**Pruebas:** `bash tests/packaging_test.sh`, `php tests/web_actions_test.php` y
`php tests/web_installer_test.php` (más las pruebas `tests/ami_*` y `tests/sse_*`).

License
----

GPLv2 or Later

>This program is free software; you can redistribute it and/or
>modify it under the terms of the GNU General Public License
>as published by the Free Software Foundation; either version 2
>of the License, or (at your option) any later version.

>This program is distributed in the hope that it will be useful,
>but WITHOUT ANY WARRANTY; without even the implied warranty of
>MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
>GNU General Public License for more details.

>You should have received a copy of the GNU General Public License
>along with this program; if not, write to the Free Software
>Foundation, Inc., 51 Franklin Street, Fifth Floor, Boston, MA  02110-1301, USA.

### jQuery 3 (noviembre 2026)

Requiere `tlania-framework >= 5.0.0-11` (jQuery 3.7.1, jQuery UI 1.14.2). Ember 1.5.1 parchado para arrancar con jQuery 3; se eliminó la copia de jQuery 1.8.3 y las APIs obsoletas.
- AMI: cada acción lleva un `ActionID` y espera su propia respuesta; una respuesta tardía ya no se toma como la de la acción siguiente.
- Troncales PJSIP que registran contra un proveedor: el panel muestra el estado de ese registro saliente (antes aparecían sin estado si no tenían un contacto calificado).

Créditos y licencia
----

Tlania está basada en [Issabel](https://www.issabel.org/) y es software de código abierto. Este repositorio conserva las licencias y los avisos de copyright del software original (ver la etiqueta `License` del paquete y las cabeceras de cada archivo).

La modernización de esta versión (AlmaLinux 10, PHP 8.5, Asterisk 24 y MariaDB 11.8) fue realizada por **Evert Daniel Romero Garrido** ([taniapbx@gmail.com](mailto:taniapbx@gmail.com)).
