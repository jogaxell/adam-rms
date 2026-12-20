<?php
require_once __DIR__ . '/common.php';

/* Puts the sections in the order sent */
materialRequire("PROJECTS:PROJECT_ASSETS:EDIT:FREE_LINES_AND_GROUPS");
$sections = materialIds('order');
materialChange(function ($job) use ($sections) {
    $job->sortSections($sections);
});
