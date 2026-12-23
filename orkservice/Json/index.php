<?php

/*******************************************************************************


*******************************************************************************/

if (!defined('CONFIG')) {
    require_once("../svcutil.php");
} else {
    require_once(DIR_SERVICE.'svcutil.php');
    $DONOTWEBSERVICE = true;
}

require_once(DIR_SERVICE . 'Common.SOAP.php');

require_once(DIR_SERVICE.'Common.definitions.php');

$J = new JsonServer(array(
    'Administration',
    'Attendance',
    'Authorization',
    'AuthorizationGate',
    'Banner',
    'Award',
    'Calendar',
    'DataSet',
    'EraPhoeniceService',
    'Event',
    'Game',
    'Heraldry',
    'IdpIntegration',
    'Kingdom',
    'LiveService',
    'Map',
    'Park',
    'Player',
    'Principality',
    'Report',
    'RulesOfPlay',
    'SearchService',
    'SpellList',
    'Tournament',
    'Treasury',
    'Unit',
    'WeatherService',
));
$J->JsonHeader();
$J->RunServer();
