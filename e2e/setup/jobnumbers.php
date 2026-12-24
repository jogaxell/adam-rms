<?php
// Test-only: takes job numbers as if it were another day, so the specs can see a counter restart.
//   php jobnumbers.php <instances_id> <date>... - one number for each date, taken like a new project takes it
require_once __DIR__ . '/../../vendor/autoload.php';
require_once __DIR__ . '/../../src/common/libs/bCMS/jobNumbers.php';

$DBLIB = new MysqliDb(["host" => getenv('DB_HOSTNAME'), "username" => getenv('DB_USERNAME'), "password" => getenv('DB_PASSWORD'), "db" => getenv('DB_DATABASE'), "port" => getenv('DB_PORT') ?: 3306, "charset" => "utf8mb4"]);
$DBLIB->where("instances_id", (int) $argv[1]);
$settings = $DBLIB->getOne("instances");

$numbers = [];
foreach (array_slice($argv, 2) as $date) {
    $DBLIB->startTransaction();
    $numbers[] = JobNumbers::reserve($settings, null, strtotime($date));
    $DBLIB->commit();
}
echo json_encode($numbers);
