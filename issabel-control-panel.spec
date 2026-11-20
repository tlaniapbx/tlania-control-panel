%define modname control_panel

Summary: Issabel Operator Panel (real-time PBX control panel)
Name: issabel-control-panel
Version: 5.0.0
Release: 5
License: GPL
Group:   Applications/System
Source0: %{name}-%{version}.tar.gz
BuildArch: noarch
# %%post: issabel-menumerge; setup/installer.php runs as asterisk through
# runuser/setsid (util-linux) with php-cli + PDO SQLite
Requires(post): issabel-framework >= 5.0.0-11
Requires(post): util-linux
Requires(post): php-cli
Requires(post): php-pdo
Requires(preun): issabel-framework >= 5.0.0-11
Requires: issabel-framework >= 5.0.0-11
# control_panel_design database (setup/db) and the PBX menu (pbxconfig)
Requires: issabel-pbx >= 5.0.0-6
# /var/www/html/libs/paloSantoTrunk.class.php
Requires: issabel-reports >= 5.0.0-4
# AGI_AsteriskManager: /var/lib/asterisk/agi-bin/phpagi-asmanager.php
Requires: issabelPBX >= 2.12.0
# paloDB over PDO; php-pdo also ships pdo_sqlite
Requires: php-pdo

%description
Issabel Operator Panel: real-time view of extensions, queues, trunks,
conferences and parked calls, with drag and drop call origination.

%prep
%setup -n %{name}-%{version}

%install
rm -rf %{buildroot}

# Web module
mkdir -p    %{buildroot}/var/www/html/modules/
mv control_panel %{buildroot}/var/www/html/modules/

# Data the %%post scriptlet needs (menu.xml, setup/installer.php)
mkdir -p    %{buildroot}/usr/share/issabel/module_installer/%{name}-%{version}-%{release}/
mv setup/   %{buildroot}/usr/share/issabel/module_installer/%{name}-%{version}-%{release}/
mv menu.xml %{buildroot}/usr/share/issabel/module_installer/%{name}-%{version}-%{release}/

%post
pathModule="/usr/share/issabel/module_installer/%{name}-%{version}-%{release}"

# Add the Operator Panel to the PBX menu.
issabel-menumerge "$pathModule/menu.xml"

# Grant the Operator group the panel and its privileges on first install
# only (an administrator's later revoke survives upgrades). acl.db belongs
# to asterisk, so it runs as asterisk, without a shell, in its own session.
if [ $1 -eq 1 ] ; then
    if ! setsid -w runuser -u asterisk -- /usr/bin/php "$pathModule/setup/installer.php" ; then
        echo "WARNING: $pathModule/setup/installer.php reported errors" >&2
    fi
fi

%clean
rm -rf %{buildroot}

%preun
if [ $1 -eq 0 ] ; then # Validation for desinstall this rpm
  echo "Delete Operator Panel menu"
  issabel-menuremove "%{modname}"
fi

%files
%defattr(-, root, root, -)
/var/www/html/modules/control_panel
/usr/share/issabel/module_installer/%{name}-%{version}-%{release}

%changelog
* Thu Nov 19 2026 Evert Daniel Romero Garrido <taniapbx@gmail.com> - 5.0.0-5
- AMI: every action carries an ActionID and waits for its own response; a
  reply that arrives after its wait timed out no longer answers the next
  action.
- PJSIP trunks that register to a provider show their outbound registration
  state (PJSIPShowRegistrationsOutbound at startup, Registry events).

* Wed Nov 18 2026 Evert Daniel Romero Garrido <taniapbx@gmail.com> - 5.0.0-4
- jQuery 3: control_panel: Ember 1.5.1 guarded for jQuery 3, $.browser hack
  removed, JSON.parse, Array.isArray, pagehide instead of unload; unused
  jQuery 1.8.3 removed.
- Requires issabel-framework >= 5.0.0-11 (jQuery 3.7.1, jQuery UI 1.14.2).

* Mon Nov 16 2026 Evert Daniel Romero Garrido <taniapbx@gmail.com> - 5.0.0-3
- Requires issabel-framework 5.0.0-8 (php-fpm flushes the SSE stream live);
  no notice from passing a temporary to paloACL.

* Mon Nov 16 2026 Evert Daniel Romero Garrido <taniapbx@gmail.com> - 5.0.0-2
- Queue members on load (QueueStatus sends Name/Location); panel
  descriptions without braces (Handlebars templates); HEAD no longer runs
  the event stream; Operator grant only on first install.

* Mon Nov 16 2026 Evert Daniel Romero Garrido <taniapbx@gmail.com> - 5.0.0-1
- First package of the Operator Panel (removed from issabel-pbx upstream),
  ported to AlmaLinux 10, PHP 8.5 and Asterisk 24: own menu entry under
  PBX, installer runs as asterisk and grants the Operator group; the
  unauthenticated libs/utilities.php (shell command with request data) and
  libs/config.php are gone, queue statistics reset goes through AMI
  QueueReset behind the module ACL; CSRF token on every POST action,
  per-action privileges (callcontrol, editlayout), escaped queue member
  and panel names.
