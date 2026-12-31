<?php
require_once __DIR__ . '/common.php';

/* Adds a free text line: an item with its own quantity and price that isn't in stock */
materialRequire("PROJECTS:PROJECT_ASSETS:EDIT:FREE_LINES_AND_GROUPS");
$values = [];
foreach (["name", "quantity", "customPrice", "discount", "comment", "mass"] as $field) $values[$field] = materialValue($field, $_POST[$field] ?? ($field === "quantity" ? "1" : null));
materialChange(fn($job) => $job->addText($values['name'], $values['quantity'] ?? 1, $values['customPrice'] ?? 0, $values['discount'], $values['comment'], $values['mass'], materialAddSection(), ($_POST['dispatch'] ?? '1') === '1'), "line");
