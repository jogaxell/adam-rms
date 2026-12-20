<?php
// Test-only: runs the v2 booking classes (src/common/libs/Booking) from the command line, so specs can check them directly.
//   php booking.php shortages <units json> <lines json>
//   php booking.php tight <units json> <lines json> <line id> <buffer hours>
//   php booking.php steps <names json>
//   php booking.php project <projects_id>                  - {lines: forProject(), totals: BookingTotals::forProject() in pence}
//   php booking.php period <assetTypes_id> <stock instances_id> <start> <end> [<projects_id>]
//   php booking.php convert                                - assignSteps() + convertAssignments() in one transaction
// Prints JSON.
require_once __DIR__ . '/../../vendor/autoload.php';
require_once __DIR__ . '/../../src/common/libs/Booking/BookingAvailability.php';
require_once __DIR__ . '/../../src/common/libs/Booking/BookingConverter.php';
require_once __DIR__ . '/../../src/common/libs/Booking/BookingTotals.php';

// The same connection src/common/head.php makes
$DBLIB = new MysqliDb([
    'host' => getenv('DB_HOSTNAME'), 'username' => getenv('DB_USERNAME'), 'password' => getenv('DB_PASSWORD'),
    'db' => getenv('DB_DATABASE'), 'port' => getenv('DB_PORT') ?: 3306, 'charset' => 'utf8mb4',
]);
$units = fn() => json_decode($argv[2], true);
$lines = fn() => json_decode($argv[3], true);

switch ($argv[1] ?? "") {
    case "shortages":
        echo json_encode(BookingAvailability::shortages($units(), $lines()), JSON_FORCE_OBJECT);
        break;
    case "tight":
        $line = current(array_filter($lines(), fn($candidate) => $candidate['id'] === (int) $argv[4]));
        echo json_encode(BookingAvailability::tightReturn($units(), $lines(), $line, (int) $argv[5]));
        break;
    case "steps":
        echo json_encode(BookingConverter::stepsFor(json_decode($argv[2], true)));
        break;
    case "project":
        $totals = BookingTotals::forProject((int) $argv[2]);
        foreach ($totals as $key => $value) if ($value instanceof Money\Money) $totals[$key] = (int) $value->getAmount();
        echo json_encode(["lines" => BookingAvailability::forProject((int) $argv[2]), "totals" => $totals]);
        break;
    case "period":
        echo json_encode(BookingAvailability::forPeriod([(int) $argv[2]], (int) $argv[3], $argv[4], $argv[5], isset($argv[6]) ? (int) $argv[6] : null));
        break;
    case "convert":
        $db = new PDO(
            "mysql:host=" . getenv('DB_HOSTNAME') . ";port=" . (getenv('DB_PORT') ?: 3306) . ";dbname=" . getenv('DB_DATABASE'),
            getenv('DB_USERNAME'), getenv('DB_PASSWORD'),
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]
        );
        $converter = new BookingConverter($db);
        $db->beginTransaction();
        try {
            $converter->assignSteps();
            $result = $converter->convertAssignments();
            $db->commit();
            echo json_encode($result);
        } catch (Throwable $e) {
            $db->rollBack();
            echo json_encode(["error" => $e->getMessage()]);
        }
        break;
    default:
        exit("Unknown command\n");
}
