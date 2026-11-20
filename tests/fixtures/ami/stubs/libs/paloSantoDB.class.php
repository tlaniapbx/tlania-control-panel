<?php
/*
 * paloDB simulado: responde consultas desde $GLOBALS['AMI_TEST_DB'], una lista de
 * pares array(subcadena sql, filas). Gana la primera entrada que coincida.
 */
class paloDB
{
    public $errMsg = '';
    public $dsn;

    function __construct($dsn) { $this->dsn = $dsn; }

    private function _match($sql)
    {
        $tables = isset($GLOBALS['AMI_TEST_DB']) ? $GLOBALS['AMI_TEST_DB'] : array();
        foreach ($tables as $entry) {
            if (strpos($sql, $entry[0]) !== FALSE) return $entry[1];
        }
        return array();
    }

    function fetchTable($sql, $assoc = FALSE, $params = array()) { return $this->_match($sql); }

    function getFirstRowQuery($sql, $assoc = FALSE, $params = array())
    {
        $rows = $this->_match($sql);
        return count($rows) ? $rows[0] : array();
    }

    function genQuery($sql, $params = array()) { return TRUE; }
    function disconnect() {}
}
