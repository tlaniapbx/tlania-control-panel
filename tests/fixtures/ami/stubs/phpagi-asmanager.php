<?php
/*
 * Minimal stand-in for the AGI_AsteriskManager base class shipped by
 * issabelPBX (agi-bin/phpagi-asmanager.php). AGI_AsteriskManager2 implements
 * the socket handling and every AMI action the panel uses, so tests only
 * need the properties and the logger of the parent.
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
