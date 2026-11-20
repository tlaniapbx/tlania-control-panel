<?php
// Sustitutos de prueba de las funciones auxiliares del framework usadas por las bibliotecas del panel
if (!function_exists('_tr')) {
    function _tr($s) { return $s; }
}
function generarDSNSistema($user, $db) { return "mysql://$user@localhost/$db"; }
function obtenerClaveAMIAdmin() { return 'test'; }
