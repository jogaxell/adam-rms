<?php
if (basename(__FILE__) == basename($_SERVER["SCRIPT_FILENAME"])) require_once __DIR__ . '/../apiHeadSecure.php'; //Only if it wasn't included from somewhere else
require_once __DIR__ . '/../../common/libs/Booking/JobMaterial.php';
require_once __DIR__ . '/../../common/libs/Booking/JobTotals.php';
use Money\Currencies\ISOCurrencies;
use Money\Currency;
use Money\Money;
use Money\Formatter\IntlMoneyFormatter;

$array = [];
if (isset($_POST['formData'])) {
    foreach ($_POST['formData'] as $item) {
        $array[$item['name']] = $item['value'];
        $_GET[$item['name']] = $item['value'];
    }
}
if (isset($_POST['id'])) $_GET['id'] = $_POST['id'];
if (!$AUTH->instancePermissionCheck("PROJECTS:VIEW") or !isset($_GET['id'])) finish(false);

/** A job of the user's business with its type, client, manager, venue and status; null when there is none */
function projectRow(int $id): ?array
{
    global $DBLIB, $AUTH;
    $DBLIB->where("projects.instances_id", $AUTH->data['instance']['instances_id']);
    $DBLIB->where("projects.projects_deleted", 0);
    $DBLIB->where("projects.projects_id", $id);
    $DBLIB->join("projectsTypes", "projects.projectsTypes_id=projectsTypes.projectsTypes_id", "LEFT");
    $DBLIB->join("clients", "projects.clients_id=clients.clients_id", "LEFT");
    $DBLIB->join("users", "projects.projects_manager=users.users_userid", "LEFT");
    $DBLIB->join("locations","locations.locations_id=projects.locations_id","LEFT");
    $DBLIB->join("projectsStatuses", "projects.projectsStatuses_id=projectsStatuses.projectsStatuses_id", "LEFT");
    return $DBLIB->getone("projects", ["projects.*", "projectsTypes.*", "clients.clients_id", "clients_name","clients_website","clients_email","clients_notes","clients_address","clients_phone","users.users_userid", "users.users_name1", "users.users_name2", "users.users_email","locations.locations_name","locations.locations_address","projectsStatuses.projectsStatuses_id", "projectsStatuses.projectsStatuses_name", "projectsStatuses.projectsStatuses_foregroundColour","projectsStatuses.projectsStatuses_backgroundColour","projectsStatuses.projectsStatuses_stockEffect","projectsStatuses.projectsStatuses_description"]) ?: null;
}

//The project itself
$PAGEDATA['project'] = projectRow((int) $_GET['id']);
if (!$PAGEDATA['project']) $PAGEDATA['USE_TWIG_404'] ? die($TWIG->render('404.twig', $PAGEDATA)) : die("404");

//subprojects
$DBLIB->where("projects.instances_id", $AUTH->data['instance']['instances_id']);
$DBLIB->where("projects.projects_deleted", 0);
$DBLIB->where("projects.projects_parent_project_id", $_GET['id']);
$DBLIB->join("projectsStatuses", "projects.projectsStatuses_id=projectsStatuses.projectsStatuses_id", "LEFT");
$PAGEDATA['project']['subProjects'] = $DBLIB->get("projects", null, ["projects.*", "projectsStatuses.projectsStatuses_name", "projectsStatuses.projectsStatuses_foregroundColour","projectsStatuses.projectsStatuses_backgroundColour"]);

//Finances

//Payments and also
function projectFinancials($project, JobMaterial $material) {
    global $DBLIB,$AUTH,$bCMS;
    $projectFinanceHelper = new projectFinance();
    $return = [];

    //create a formatter for money
    $numberFormatter = new \NumberFormatter('en_GB', \NumberFormatter::CURRENCY);
    $moneyFormatter = new IntlMoneyFormatter($numberFormatter, new ISOCurrencies());

    $DBLIB->where("payments.payments_deleted", 0);
    $DBLIB->orderBy("payments.payments_date", "ASC");
    $DBLIB->where("payments.projects_id", $project['projects_id']);
    $DBLIB->join("vehicles", "payments.payments_vehicles_id=vehicles.vehicles_id", "LEFT"); // transport lines (fork)
    $payments = $DBLIB->get("payments", null, ["payments.*", "vehicles.vehicles_name", "vehicles.vehicles_licensePlate", "vehicles.vehicles_brand", "vehicles.vehicles_model"]);
    $return['payments'] = ["received" => ["ledger" => [], "total" => new Money(null, new Currency($AUTH->data['instance']['instances_config_currency']))], "sales" => ["ledger" => [], "total" => new Money(null, new Currency($AUTH->data['instance']['instances_config_currency']))], "subHire" => ["ledger" => [], "total" => new Money(null, new Currency($AUTH->data['instance']['instances_config_currency']))], "staff" => ["ledger" => [], "total" => new Money(null, new Currency($AUTH->data['instance']['instances_config_currency']))], "transport" => ["ledger" => [], "total" => new Money(null, new Currency($AUTH->data['instance']['instances_config_currency']))]];
    foreach ($payments as $payment) {
        $payment['files'] = $bCMS->s3List(14, $payment['payments_id']);
        $key = false;
        switch ($payment['payments_type']) {
            case 1:
                $key = "received";
                break;
            case 2:
                $key = 'sales';
                break;
            case 3:
                $key = 'subHire';
                break;
            case 4:
                $key = 'staff';
                break;
            case 5:
                $key = 'transport'; // fork: a vehicle's price per km x the km driven
                break;
        }
        if ($key) {
            $payment['payments_amountTotal'] = projectFinance::paymentTotal($payment, $AUTH->data['instance']['instances_config_currency']);
            $payment['payments_amount'] = new Money($payment['payments_amount'], new Currency($AUTH->data['instance']['instances_config_currency']));
            $return['payments'][$key]['total'] = $payment['payments_amountTotal']->add($return['payments'][$key]['total']);
            $return['payments'][$key]['ledger'][] = $payment;
        } else throw new Exception("Unknown payment type found");
    }

    $return['priceMaths'] = $projectFinanceHelper->durationMathsForProject($project);
    $return['prices'] = ["subTotal" => $material->totals['subTotal'], "discounts" => $material->totals['discounts'], "total" => $material->totals['total']];
    $return['mass'] = $material->totals['mass'];
    $return['value'] = $material->totals['value'];

    // Crew (fork): bookings with a role or a day rate, priced at day rate x people x days, count towards the staff total
    $return['crew'] = [];
    $return['payments']['staff']['crewTotal'] = new Money(null, new Currency($AUTH->data['instance']['instances_config_currency']));
    $DBLIB->where("projectsResources.projects_id", $project['projects_id']);
    $DBLIB->where("projectsResources.projectsResources_deleted", 0);
    $DBLIB->where("(projectsResources.crewRoles_id IS NOT NULL OR projectsResources.projectsResources_dayRate IS NOT NULL)");
    $DBLIB->join("resourceTypes", "projectsResources.resourceTypes_id=resourceTypes.resourceTypes_id", "LEFT");
    $DBLIB->join("crewRoles", "projectsResources.crewRoles_id=crewRoles.crewRoles_id", "LEFT");
    $DBLIB->orderBy("projectsResources.projectsResources_start", "ASC");
    $DBLIB->orderBy("projectsResources.projectsResources_id", "ASC");
    $crewBookings = $DBLIB->get("projectsResources", null, ["projectsResources.projectsResources_id", "projectsResources.projectsResources_title", "projectsResources.projectsResources_start", "projectsResources.projectsResources_end", "projectsResources.projectsResources_status", "projectsResources.projectsResources_deleted", "projectsResources.projectsResources_quantity", "projectsResources.projectsResources_dayRate", "projectsResources.crewRoles_id", "COALESCE(crewRoles.crewRoles_name, NULLIF(projectsResources.projectsResources_title, ''), resourceTypes.resourceTypes_name) AS crewRoles_name"]);
    $crewPeople = $bCMS->resourcePeople(array_column($crewBookings, 'projectsResources_id'));
    require_once __DIR__ . '/../../common/libs/Booking/ResourcePeriods.php';
    $crewSlots = ResourcePeriods::slots(array_column($crewBookings, 'projectsResources_id'));
    foreach ($crewBookings as $booking) {
        $booking['slots'] = $crewSlots[$booking['projectsResources_id']] ?? [];
        $booking['days'] = projectFinance::bookingDays($booking);
        $booking['dayRanges'] = projectFinance::dayRanges($booking);
        $booking['dayRate'] = new Money((int) $booking['projectsResources_dayRate'], new Currency($AUTH->data['instance']['instances_config_currency']));
        $booking['price'] = projectFinance::crewResourcePrice($booking, $AUTH->data['instance']['instances_config_currency']);
        $booking['formattedPrice'] = $moneyFormatter->format($booking['price']);
        $booking['people'] = $crewPeople[$booking['projectsResources_id']] ?? [];
        $return['payments']['staff']['crewTotal'] = $return['payments']['staff']['crewTotal']->add($booking['price']);
        $return['crew'][] = $booking;
    }
    $return['payments']['staff']['total'] = $return['payments']['staff']['total']->add($return['payments']['staff']['crewTotal']);

    // Priced resources other than crew (v2): vehicles count towards transport, the rest are services
    $currency = new Currency($AUTH->data['instance']['instances_config_currency']);
    $return['transportBookings'] = [];
    $return['services'] = [];
    $return['payments']['services'] = ["ledger" => [], "total" => new Money(0, $currency)];
    $DBLIB->where("projectsResources.projects_id", $project['projects_id']);
    $DBLIB->where("projectsResources.projectsResources_deleted", 0);
    $DBLIB->where("projectsResources.projectsResources_dayRate IS NULL");
    $DBLIB->where("projectsResources.projectsResources_rate IS NOT NULL");
    $DBLIB->where("projectsResources.projectsResources_priceMethod", ["flat", "hour", "day", "km"], "IN");
    $DBLIB->join("resourceTypes", "projectsResources.resourceTypes_id=resourceTypes.resourceTypes_id", "LEFT");
    $DBLIB->join("vehicles", "projectsResources.vehicles_id=vehicles.vehicles_id", "LEFT");
    $DBLIB->orderBy("projectsResources.projectsResources_start", "ASC");
    $DBLIB->orderBy("projectsResources.projectsResources_id", "ASC");
    foreach ($DBLIB->get("projectsResources", null, ["projectsResources.*", "resourceTypes.resourceTypes_name", "resourceTypes.resourceTypes_kind", "vehicles.vehicles_name", "vehicles.vehicles_licensePlate"]) as $booking) {
        unset($booking['projectsResources_cost']); // Internal: JobCosts has it, for those who may see costs
        $booking['price'] = projectFinance::resourcePrice($booking, $currency->getCode());
        $booking['rate'] = new Money((int) $booking['projectsResources_rate'], $currency);
        $booking['units'] = projectFinance::resourceUnits($booking) + 0;
        $booking['dayRanges'] = projectFinance::dayRanges($booking);
        $booking['name'] = $booking['projectsResources_title'] ?: ($booking['vehicles_name'] ?: $booking['resourceTypes_name']);
        $booking['formattedPrice'] = $moneyFormatter->format($booking['price']);
        if ($booking['resourceTypes_kind'] === 'vehicle') {
            $return['transportBookings'][] = $booking;
            $return['payments']['transport']['total'] = $return['payments']['transport']['total']->add($booking['price']);
        } else {
            $return['services'][] = $booking;
            $return['payments']['services']['total'] = $return['payments']['services']['total']->add($booking['price']);
        }
    }

    // Sub-jobs (fork): each counts towards this job with its total and with what was paid on it
    $subJobs = projectFinance::subJobs($project['projects_id']);
    $return['payments']['subJobs'] = ["ledger" => [], "total" => new Money($subJobs['total'], $currency), "paid" => new Money($subJobs['paid'], $currency), "viaParent" => new Money($subJobs['viaParent'], $currency),
        "paidAltogether" => new Money($subJobs['paid'] + $subJobs['viaParent'], $currency), "outstanding" => new Money($subJobs['total'] - $subJobs['paid'] - $subJobs['viaParent'], $currency)];
    foreach ($subJobs['jobs'] as $job) {
        $job['total'] = new Money($job['contribution'], $currency);
        $job['outstanding'] = new Money($job['contribution'] - $job['paid'] - $job['viaParent'], $currency);
        $job['paidAltogether'] = new Money($job['paid'] + $job['viaParent'], $currency);
        $job['viaParent'] = new Money($job['viaParent'], $currency);
        $job['paid'] = new Money($job['paid'], $currency);
        $job['formattedTotal'] = $moneyFormatter->format($job['total']);
        $job['formattedPaid'] = $moneyFormatter->format($job['paid']);
        $job['formattedOutstanding'] = $moneyFormatter->format($job['outstanding']);
        unset($job['contribution']);
        $DBLIB->where("projects_id", $job['projects_id']);
        $DBLIB->where("payments_deleted", 0);
        $DBLIB->where("payments_type", 1);
        $DBLIB->orderBy("payments_date", "ASC");
        $job['payments'] = array_map(fn($payment) => ["payments_amount" => new Money($payment['payments_amount'] * $payment['payments_quantity'], $currency)] + $payment,
            $DBLIB->get("payments", null, ["payments_id", "payments_amount", "payments_quantity", "payments_date", "payments_method", "payments_reference", "payments_comment"]));
        $return['payments']['subJobs']['ledger'][] = $job;
    }

    // A sub-job: what it was paid through its main job's payments
    $cache = projectFinance::latestCache($project['projects_id']);
    $return['payments']['viaParent'] = ["total" => new Money($project['projects_parent_project_id'] ? max(0, (int) ($cache['projectsFinanceCache_allocated'] ?? 0)) : 0, $currency), "parent" => null];
    if ($project['projects_parent_project_id']) {
        $DBLIB->where("projects_id", $project['projects_parent_project_id']);
        $DBLIB->where("instances_id", $project['instances_id']);
        $return['payments']['viaParent']['parent'] = $DBLIB->getOne("projects", ["projects_id", "projects_number", "projects_name"]);
    }

    $return['payments']['subTotal'] = $return['prices']['total']->add($return['payments']['sales']['total'],$return['payments']['subHire']['total'],$return['payments']['staff']['total'],$return['payments']['transport']['total'],$return['payments']['services']['total'],$return['payments']['subJobs']['total']);
    $return['payments']['total'] = $return['payments']['subTotal']->subtract($return['payments']['received']['total'], $return['payments']['subJobs']['paid'], $return['payments']['viaParent']['total']);

    //add formatted values to everything
    $return['formattedValue'] = $moneyFormatter->format($return['value']);
    $return['formattedPrices'] = ["subTotal" => $moneyFormatter->format($return['prices']['subTotal']), "discounts" => $moneyFormatter->format($return['prices']['discounts']), "total" => $moneyFormatter->format($return['prices']['total'])];
    $return['formattedMass'] = number_format($return['mass'], 2, '.', '') . "kg";
    //format payments
    foreach ($return['payments'] as $key => $value) {
        if ($key == "subTotal") {
            $return['payments']['formattedSubTotal'] = $moneyFormatter->format($return['payments']["subTotal"]);
        } elseif ($key == "total"){
            $return['payments']['formattedTotal'] = $moneyFormatter->format($return['payments']["total"]);
        } else {
            $return['payments'][$key]['formattedTotal'] = $moneyFormatter->format($return['payments'][$key]['total']);
            if (isset($return['payments'][$key]['crewTotal'])) $return['payments'][$key]['formattedCrewTotal'] = $moneyFormatter->format($return['payments'][$key]['crewTotal']);
        }
    }
    
    return $return;
}
$PAGEDATA['MATERIAL'] = new JobMaterial($PAGEDATA['project'], (new projectFinance())->durationMathsForProject($PAGEDATA['project']), $AUTH->data['instance']['instances_config_currency']);
$PAGEDATA['FINANCIALS'] = projectFinancials($PAGEDATA['project'], $PAGEDATA['MATERIAL']);
// Jobs made by older versions may not have stored totals yet, or ones that were off
$storedTotals = projectFinance::latestCache($PAGEDATA['project']['projects_id']);
if (!$storedTotals or (int) $storedTotals['projectsFinanceCache_grandTotal'] !== (int) $PAGEDATA['FINANCIALS']['payments']['total']->getAmount()
    or (int) $storedTotals['projectsFinanceCache_equiptmentTotal'] !== (int) $PAGEDATA['FINANCIALS']['prices']['total']->getAmount()
    or (int) $storedTotals['projectsFinanceCache_value'] !== (int) $PAGEDATA['FINANCIALS']['value']->getAmount()
    or abs($storedTotals['projectsFinanceCache_mass'] - $PAGEDATA['FINANCIALS']['mass']) > 0.0001) JobTotals::refresh((int) $PAGEDATA['project']['projects_id']);

usort($PAGEDATA['FINANCIALS']['payments']['subHire']['ledger'], function ($a, $b) {
    // Sort sub-hires in order of supplier so you can do supplier headings
    return $a['payments_supplier'] <=> $b['payments_supplier'];
});
usort($PAGEDATA['FINANCIALS']['payments']['sales']['ledger'], function ($a, $b) {
    // Sort sub-hires in order of supplier so you can do supplier headings
    return $a['payments_supplier'] <=> $b['payments_supplier'];
});
usort($PAGEDATA['FINANCIALS']['payments']['staff']['ledger'], function ($a, $b) {
    // Sort sub-hires in order of supplier so you can do supplier headings
    return $a['payments_supplier'] <=> $b['payments_supplier'];
});

//Notes
$DBLIB->where("projectsNotes_deleted", 0);
$DBLIB->where("projects_id", $PAGEDATA['project']['projects_id']);
$DBLIB->orderBy("projectsNotes_id", "ASC");
$PAGEDATA['project']['notes'] = $DBLIB->get("projectsNotes");

//Crew
$DBLIB->where("projects_id", $PAGEDATA['project']['projects_id']);
$DBLIB->where("crewAssignments.crewAssignments_deleted", 0);
$DBLIB->join("users", "crewAssignments.users_userid=users.users_userid", "LEFT");
$DBLIB->orderBy("crewAssignments.crewAssignments_rank", "ASC");
$DBLIB->orderBy("crewAssignments.crewAssignments_id", "ASC");
$PAGEDATA['project']['crewAssignments'] = $DBLIB->get("crewAssignments", null, ["crewAssignments.*", "users.users_name1", "users.users_name2", "users.users_email"]);

//Files
$PAGEDATA['files'] = array_merge($bCMS->s3List(7, $PAGEDATA['project']['projects_id']), $bCMS->s3List(27, $PAGEDATA['project']['projects_id'], 's3files_meta_uploaded', 'DESC')); // Crewmail versions (v2) are among the job's files

$PAGEDATA['invoices'] = $bCMS->s3List(20, $PAGEDATA['project']['projects_id'],'s3files_meta_uploaded', 'DESC');
$PAGEDATA['quotes'] = $bCMS->s3List(21, $PAGEDATA['project']['projects_id'],'s3files_meta_uploaded', 'DESC');
$PAGEDATA['deliveryNotes'] = $bCMS->s3List(22, $PAGEDATA['project']['projects_id'],'s3files_meta_uploaded', 'DESC');
$PAGEDATA['pickingLists'] = $bCMS->s3List(23, $PAGEDATA['project']['projects_id'], 's3files_meta_uploaded', 'DESC');
$PAGEDATA['returnNotes'] = $bCMS->s3List(24, $PAGEDATA['project']['projects_id'], 's3files_meta_uploaded', 'DESC');

$DBLIB->orderBy("assetsAssignmentsStatus_order","ASC");
$DBLIB->where("assetsAssignmentsStatus_deleted", 0);
$DBLIB->where("instances_id", $AUTH->data['instance']['instances_id']);
$PAGEDATA['assetsAssignmentsStatus'] = $DBLIB->get("assetsAssignmentsStatus");


$DATA = [
    "project" => $PAGEDATA['project'],
    "files" => $PAGEDATA['files'],
    "assetsAssignmentsStatus" => $PAGEDATA['assetsAssignmentsStatus'],
    'FINANCIALS' => $PAGEDATA['FINANCIALS'],
    'MATERIAL' => ["sections" => array_values($PAGEDATA['MATERIAL']->sections), "totals" => $PAGEDATA['MATERIAL']->totals, "statuses" => array_values($PAGEDATA['MATERIAL']->statuses)],
]; //Data that's safe to return to the app
// Sub-hire costs only for those who may see costs
if (!$AUTH->instancePermissionCheck("PROJECTS:PROJECT_COSTS:VIEW")) {
    unset($DATA['MATERIAL']['totals']['subHireCost']);
    $withoutCosts = function (array $line) use (&$withoutCosts): array {
        $line['subHires'] = array_map(function ($subHire) {
            unset($subHire['projectsSubHires_cost']);
            return $subHire;
        }, $line['subHires'] ?? []);
        $line['children'] = array_map($withoutCosts, $line['children'] ?? []);
        return $line;
    };
    foreach ($DATA['MATERIAL']['sections'] as &$section) $section['lines'] = array_map($withoutCosts, $section['lines']);
    unset($section);
}


if (basename(__FILE__) == basename($_SERVER["SCRIPT_FILENAME"])) finish(true, null, $DATA);

/** @OA\Post(
 *     path="/projects/data.php", 
 *     summary="Data", 
 *     description="Get the data of a project  
Requires Instance Permission PROJECTS:VIEW
", 
 *     operationId="data", 
 *     tags={"projects"}, 
 *     @OA\Response(
 *         response="200", 
 *         description="Success",
 *         @OA\MediaType(
 *             mediaType="application/json", 
 *             @OA\Schema( 
 *                 type="object", 
 *                 @OA\Property(
 *                     property="result", 
 *                     type="boolean", 
 *                     description="Whether the request was successful",
 *                 ),
 *             ),
 *         ),
 *     ), 
 *     @OA\Response(
 *         response="404", 
 *         description="Permission Error",
 *     ), 
 *     @OA\Parameter(
 *         name="formData",
 *         in="query",
 *         description="Form Data",
 *         required="false", 
 *         @OA\Schema(
 *             type="object", 
 *             ),
 *     ), 
 *     @OA\Parameter(
 *         name="id",
 *         in="query",
 *         description="Project ID",
 *         required="false", 
 *         @OA\Schema(
 *             type="number"), 
 *         ), 
 * )
 */