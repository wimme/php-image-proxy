<?php

if(!@include './config.inc.php')
    throw new RuntimeException('Error: Not able to read config.inc.php');
if(!@include './image.inc.php')
    throw new RuntimeException('Error: Not able to read image.inc.php');

error_reporting(E_ALL);
ini_set('display_errors', TRUE);
ini_set('display_startup_errors', TRUE);
ini_set('memory_limit', '256M');

header('Accept-CH: Sec-CH-Viewport-Width, Sec-CH-Width, Sec-CH-DPR');

function showError() {
    http_response_code(404);
    die();
}

$request = rawurldecode(strtok($_ENV['REQUEST_URI'], '?'));

if(empty($request) || $request === '/') {
    echo '<h1>WIMME.net Image Proxy</h1>';
}
else {
    $filepath = $GLOBALS['path'] . $request;

    if(str_contains('..', $request)
        || !file_exists($filepath)) {
        showError();
    }

    $image = new ImageProxy();
    if(!$image->load($filepath)) {
        showError();
    }

    $lastModified = $image->getLastModified();
    $etag = '"' . $lastModified . '"';
    $ifNoneMatch = isset($_SERVER['HTTP_IF_NONE_MATCH']) ? array_map('trim', explode(',', trim($_SERVER['HTTP_IF_NONE_MATCH']))) : array();
    if((isset($_SERVER['HTTP_IF_MODIFIED_SINCE']) && strtotime($_SERVER['HTTP_IF_MODIFIED_SINCE']) >= $lastModified)
        || in_array($etag, $ifNoneMatch, true)
        || (count($ifNoneMatch) === 1 && in_array('*', $ifNoneMatch, true))) {
        // if the browser has a cached version of this image, send 304
        header('Last-Modified: ' . gmdate('r', $lastModified), true, 304);
    }
    else {
        header('Last-Modified: ' . gmdate('r', $lastModified));
        header('Cache-Control: max-age=604800, public');
        header('Etag: ' . $etag);
        header('Vary: Sec-CH-Viewport-Width, Sec-CH-Width, Sec-CH-DPR');

        $imageWidth = $image->getWidth();
        $reqWidth = 0;
        $dpr = 1;

        if(isset($_SERVER['HTTP_SEC_CH_VIEWPORT_WIDTH'])) {
            $reqWidth = intval($_SERVER['HTTP_SEC_CH_VIEWPORT_WIDTH']);
        }
        if(isset($_GET['vw'])) {
            $reqWidth = intval($_GET['vw']);
        }
        if(isset($_SERVER['HTTP_SEC_CH_DPR'])) {
            $dpr = intval($_SERVER['HTTP_SEC_CH_DPR']);
        }
        if(isset($_GET['dpr'])) {
            $dpr = intval($_GET['dpr']);
        }
        if($dpr > 1) {
            $reqWidth = $reqWidth * $dpr;
        }
        if(isset($_GET['p'])) {
            $reqWidth = ceil($reqWidth * intval($_GET['p']) * 0.01);
        }
        if(isset($_SERVER['HTTP_SEC_CH_WIDTH'])) {
            $reqWidth = intval($_SERVER['HTTP_SEC_CH_WIDTH']);
        }
        if(isset($_GET['w'])) {
            $reqWidth = intval($_GET['w']);
        }
        if($reqWidth <= 0) {
            $reqWidth = 300;
        }

        $use_cache = !empty($GLOBALS['cached_widths']);

        if($use_cache) {
            foreach($GLOBALS['cached_widths'] as $value) {
                if($value >= $reqWidth) {
                    $reqWidth = $value;
                    break;
                }
            }
        }

        if($reqWidth > $imageWidth) {
            $reqWidth = $imageWidth;
        }

        $outputType = 'jpeg';
        if(isset($_SERVER['HTTP_ACCEPT'])) {
            if(strpos($_SERVER['HTTP_ACCEPT'], 'image/avif') !== false && function_exists('imageavif')) {
                $outputType = 'avif';
            }
            else if(strpos($_SERVER['HTTP_ACCEPT'], 'image/webp') !== false) {
                $outputType = 'webp';
            }
        }

        if($use_cache) {
            $cached_file = $GLOBALS['path'] . '/cache/' . $reqWidth . '/' . $request . '.' . $outputType;

            if(!file_exists($cached_file) || filemtime($cached_file) < $lastModified) {
                if(!is_writable($GLOBALS['path'])) {
                    throw new RuntimeException('Error: Not able to write to cache directory.');
                }

                $cache_folder = dirname($cached_file);
                if(!is_dir($cache_folder) && !mkdir($cache_folder, 0755, true)) {
                    showError();
                }

                if($reqWidth < $imageWidth) {
                    $image->resizeToWidth($reqWidth);
                }

                if(!$image->save($outputType, $cached_file, 92)) {
                    showError();
                }
            }

            $image->outputHeader($outputType);

            if(!readfile($cached_file)) {
                showError();
            }
        }
        else {
            if($reqWidth < $imageWidth) {
                $image->resizeToWidth($reqWidth);
            }

            if(!$image->output($outputType, 92)) {
                showError();
            }
        }
    }

    $image->destroy();
}

?>
