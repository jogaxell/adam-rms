<?php
require_once __DIR__ . '/common.php';

/* Adds a section, or renames the one sent */
materialRequire("PROJECTS:PROJECT_ASSETS:EDIT:FREE_LINES_AND_GROUPS");
$name = trim((string) ($_POST['name'] ?? ''));
if ($name === '' or mb_strlen($name) > 100) materialFail("A section needs a name of up to 100 characters");
materialChange(fn($job) => $job->saveSection(materialSection(), $name), "section");
