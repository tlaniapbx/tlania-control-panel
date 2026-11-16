<?php
// Fake getTrunks(): rows array(trunkid, "TECH/channelid") as in reports
function getTrunks($oDB)
{
    return isset($GLOBALS['AMI_TEST_TRUNKS']) ? $GLOBALS['AMI_TEST_TRUNKS'] : array();
}
