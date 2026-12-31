<?php
require_once 'head.php';
require_once __DIR__ . '/../../common/libs/Booking/Vacancies.php';
if (!Vacancies::publicSiteOn($PAGEDATA['INSTANCE'])) die("Disabled by your AdamRMS administrator");

$PAGEDATA['pageConfig'] = ["TITLE" => "Open crew places", "BREADCRUMB" => false];
$PAGEDATA['roles'] = Vacancies::onPublicSite((int) $PAGEDATA['INSTANCE']['instances_id']);
$PAGEDATA['applications'] = Vacancies::applicationsOn($PAGEDATA['INSTANCE']);
$PAGEDATA['showClients'] = !empty($PAGEDATA['INSTANCE']['publicData']['showVacancyClients']);

echo $TWIG->render('public/embed/jobsPublic.twig', $PAGEDATA);
?>
