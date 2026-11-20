<?php
// getTrunks() simulado: filas array(trunkid, "TECH/channelid") como en los reportes
function getTrunks($oDB)
{
    return isset($GLOBALS['AMI_TEST_TRUNKS']) ? $GLOBALS['AMI_TEST_TRUNKS'] : array();
}
