<?php
// Test stand-ins for the framework helpers used by the panel libraries
if (!function_exists('_tr')) {
    function _tr($s) { return $s; }
}
function generarDSNSistema($user, $db) { return "mysql://$user@localhost/$db"; }
function obtenerClaveAMIAdmin() { return 'test'; }
