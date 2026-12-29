<?php
require_once __DIR__ . '/../common/headSecure.php';
require_once __DIR__ . '/../common/libs/Booking/Vacancies.php';

$PAGEDATA['pageConfig'] = ["TITLE" => "Public Site Settings", "BREADCRUMB" => false];

if (!$AUTH->instancePermissionCheck("BUSINESS:BUSINESS_SETTINGS:VIEW")) die($TWIG->render('404.twig', $PAGEDATA));

$PAGEDATA['publicData'] = $AUTH->data['instance']['publicData'];
$PAGEDATA['PUBLIC_ON'] = Vacancies::publicSiteOn($AUTH->data['instance']);
$PAGEDATA['LISTED'] = Vacancies::onPublicSite((int) $AUTH->data['instance']['instances_id']);
// "Open crew places", where they are chosen (same rule as that page)
$PAGEDATA['CAN_CHOOSE'] = ($AUTH->instancePermissionCheck("PROJECTS:PROJECT_CREW:EDIT:CREW_RECRUITMENT")
    and ($AUTH->instancePermissionCheck("PROJECTS:RESOURCES:VIEW") or $AUTH->instancePermissionCheck("PROJECTS:PROJECT_CREW:VIEW:VIEW_AND_APPLY_FOR_CREW_ROLES")));

echo $TWIG->render('instances/instances_public.twig', $PAGEDATA);
?>
