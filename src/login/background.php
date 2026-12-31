<?php
// The uploaded background of the login pages, see LoginBackground
require_once __DIR__ . '/../common/head.php';
require_once __DIR__ . '/../common/libs/LoginBackground.php';

$image = LoginBackground::image();
if (!$image) {
	http_response_code(404);
	exit;
}
// Its address changes with the image
header_remove("Pragma");
header_remove("Expires");
header("Cache-Control: private, max-age=31536000, immutable");
header("Content-Type: " . $image['type']);
header("X-Content-Type-Options: nosniff");
header("Content-Length: " . strlen($image['body']));
echo $image['body'];
