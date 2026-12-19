<?php

// In production PHP configuration, also disable error display and enable error logging.
error_reporting(E_ALL);
ini_set('display_errors', FALSE);
ini_set('display_startup_errors', FALSE);
ini_set('log_errors', TRUE);

$path = '/path/to/my/images/folder';
$cached_widths = array(300, 600, 800, 1000, 1200, 1500, 2000, 3000, 5000);
$max_source_pixels = 25000000;

?>
