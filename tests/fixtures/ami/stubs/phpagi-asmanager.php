<?php
/*
 * Sustituto mínimo de la clase base AGI_AsteriskManager incluida con
 * issabelPBX (agi-bin/phpagi-asmanager.php). AGI_AsteriskManager2 implementa
 * el manejo de sockets y cada acción AMI que usa el panel, de modo que las pruebas solo
 * necesitan las propiedades y el logger del padre.
 */
class AGI_AsteriskManager
{
    public $socket = NULL;
    public $server;
    public $port;
    public $pagi = FALSE;
    public $event_handlers;
    public $logged = array();

    function __construct($config = NULL, $optconfig = array()) {}

    function log($message, $level = 1)
    {
        $this->logged[] = $message;
    }
}
