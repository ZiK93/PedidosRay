<?php  


require_once("../config.php");
$conn = connect_to_database();

if (db_execute($conn, 'UPDATE cliente SET completado = 0')) {
    echo getActualDate();
}


function getActualDate(){
    $date = new DateTime(date('d-M-Y H:i:s'));
    $date->setTimezone(new DateTimeZone("America/Costa_Rica"));


    return strval($date->format('d-M-Y H:i:s'));
}
?>