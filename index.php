<?php

header_register_callback(function() {
    if(http_response_code() >= 400) {
        header('Cache-Control: no-store');
        header_remove('ETag');
        header_remove('Last-Modified');
    }
});

$localConfig = __DIR__ . '/config.local.php';
if(!is_file($localConfig))
    throw new RuntimeException('Error: Not able to read config.local.php');
require $localConfig;
if(!@include __DIR__ . '/image.inc.php')
    throw new RuntimeException('Error: Not able to read image.inc.php');

ini_set('memory_limit', '256M');

header('Accept-CH: Sec-CH-Viewport-Width, Sec-CH-Width, Sec-CH-DPR');

function showError() {
    http_response_code(404);
    die();
}

function positiveInteger($value) {
    if(!is_string($value) || !preg_match('/^[0-9]+$/D', $value)) {
        http_response_code(400);
        exit();
    }
    $value = ltrim($value, '0');
    $max = (string) PHP_INT_MAX;
    if($value === '' || strlen($value) > strlen($max)
        || (strlen($value) === strlen($max) && strcmp($value, $max) > 0)) {
        http_response_code(400);
        exit();
    }
    return (int) $value;
}

function positiveDpr($value) {
    if(!is_string($value) || !is_numeric($value)) {
        http_response_code(400);
        exit();
    }
    $value = (float) $value;
    if(!is_finite($value) || $value <= 0) {
        http_response_code(400);
        exit();
    }
    return $value;
}

function verifySourceVersion($filepath, $lastModified) {
    clearstatcache(true, $filepath);
    if(filemtime($filepath) !== $lastModified) {
        throw new RuntimeException('Error: Source image changed during processing.');
    }
}

function negotiateImageType($accept) {
    if($accept === null) {
        return 'jpeg';
    }

    $types = array('jpeg' => 'image/jpeg', 'webp' => 'image/webp');
    if(function_exists('imageavif')) {
        $types['avif'] = 'image/avif';
    }
    if(!function_exists('imagewebp')) {
        unset($types['webp']);
    }

    $matches = array();
    foreach($types as $type => $mediaType) {
        $matches[$type] = array('specificity' => -1, 'quality' => 0);
    }

    foreach(explode(',', strtolower($accept)) as $range) {
        $parts = explode(';', $range);
        $mediaRange = trim(array_shift($parts));
        $quality = 1.0;
        foreach($parts as $parameter) {
            $pair = explode('=', trim($parameter), 2);
            if(strtolower(trim($pair[0])) === 'q') {
                $value = isset($pair[1]) ? trim($pair[1]) : '';
                $quality = preg_match('/^(?:0(?:\.\d{0,3})?|1(?:\.0{0,3})?)$/D', $value)
                    ? (float) $value : 0;
                break;
            }
        }

        foreach($types as $type => $mediaType) {
            $specificity = $mediaRange === $mediaType ? 2
                : ($mediaRange === 'image/*' ? 1 : ($mediaRange === '*/*' ? 0 : -1));
            if($specificity >= 0
                && ($specificity > $matches[$type]['specificity']
                    || ($specificity === $matches[$type]['specificity'] && $quality > $matches[$type]['quality']))) {
                $matches[$type] = array('specificity' => $specificity, 'quality' => $quality);
            }
        }
    }

    $selected = null;
    $bestQuality = 0;
    $bestSpecificity = -1;
    foreach($matches as $type => $match) {
        if($match['quality'] > $bestQuality
            || ($match['quality'] > 0 && $match['quality'] === $bestQuality
                && ($match['specificity'] > $bestSpecificity
                    || ($match['specificity'] === 2 && $bestSpecificity === 2)))) {
            $selected = $type;
            $bestQuality = $match['quality'];
            $bestSpecificity = $match['specificity'];
        }
    }
    return $selected;
}

$requestUri = $_SERVER['REQUEST_URI'] ?? '/';
$queryPos = strpos($requestUri, '?');
if($queryPos !== false) {
    $requestUri = substr($requestUri, 0, $queryPos);
}
$request = rawurldecode($requestUri);

if(empty($request) || $request === '/') {
    echo '<h1>WIMME.net Image Proxy</h1>';
}
else {
    $imageRoot = realpath($GLOBALS['path']);
    if(!$imageRoot || !is_dir($imageRoot)
        || str_contains($request, "\0")
        || str_contains($request, '\\')
        || preg_match('#(^|/)\.\.(?:/|$)#', $request)) {
        showError();
    }

    $relativePath = ltrim(str_replace('/', DIRECTORY_SEPARATOR, $request), DIRECTORY_SEPARATOR);
    $filepath = realpath($imageRoot . DIRECTORY_SEPARATOR . $relativePath);
    $rootPrefix = rtrim($imageRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
    if(!$filepath
        || !is_file($filepath)
        || ($filepath !== $imageRoot && !str_starts_with($filepath, $rootPrefix))) {
        showError();
    }

    $lastModified = filemtime($filepath);
    if($lastModified === false) {
        throw new RuntimeException('Error: Not able to read image modification time.');
    }
    $image = new ImageProxy();
    $imageInfo = $image->getInfo($filepath);
    if(!$imageInfo) {
        showError();
    }
    verifySourceVersion($filepath, $lastModified);
    if(!isset($GLOBALS['max_source_pixels']) || !is_int($GLOBALS['max_source_pixels'])
        || $GLOBALS['max_source_pixels'] <= 0) {
        throw new RuntimeException('Error: Invalid source pixel limit.');
    }
    if($imageInfo[0] <= 0 || $imageInfo[1] <= 0
        || $imageInfo[0] > $GLOBALS['max_source_pixels'] / $imageInfo[1]) {
        error_log('Image exceeds source pixel limit: ' . $filepath);
        http_response_code(403);
        exit();
    }

    $imageWidth = $imageInfo[0];
    $reqWidth = 0;
    $dpr = 1;

    if(isset($_SERVER['HTTP_SEC_CH_VIEWPORT_WIDTH'])) {
        $reqWidth = positiveInteger($_SERVER['HTTP_SEC_CH_VIEWPORT_WIDTH']);
    }
    if(isset($_GET['vw'])) {
        $reqWidth = positiveInteger($_GET['vw']);
    }
    if(isset($_SERVER['HTTP_SEC_CH_DPR'])) {
        $dpr = positiveDpr($_SERVER['HTTP_SEC_CH_DPR']);
    }
    if(isset($_GET['dpr'])) {
        $dpr = positiveDpr($_GET['dpr']);
    }
    $percentage = 100;
    if(isset($_GET['p'])) {
        $percentage = positiveInteger($_GET['p']);
    }
    if($reqWidth > 0) {
        $reqWidth = $reqWidth * $dpr;
        $reqWidth = ceil($reqWidth * $percentage * 0.01);
        if(!is_finite($reqWidth) || $reqWidth <= 0) {
            http_response_code(400);
            exit();
        }
    }
    if(isset($_SERVER['HTTP_SEC_CH_WIDTH'])) {
        $reqWidth = positiveInteger($_SERVER['HTTP_SEC_CH_WIDTH']);
    }
    if(isset($_GET['w'])) {
        $reqWidth = positiveInteger($_GET['w']);
    }
    if($reqWidth <= 0) {
        $reqWidth = 300;
    }

    $use_cache = !empty($GLOBALS['cached_widths']);

    if($use_cache) {
        $reqWidth = min($reqWidth, max($GLOBALS['cached_widths']));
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
    $reqWidth = (int) ceil($reqWidth);

    $outputType = negotiateImageType($_SERVER['HTTP_ACCEPT'] ?? null);
    if($outputType === null) {
        header('Vary: Accept');
        http_response_code(406);
        $image->destroy();
        exit();
    }

    $quality = array('avif' => 65, 'webp' => 80, 'jpeg' => 82)[$outputType];
    $cacheVersion = 'v4';
    $etag = '"' . $lastModified . '-' . $cacheVersion . '-' . $reqWidth . '-' . $outputType . '-' . $quality . '"';
    $ifNoneMatch = isset($_SERVER['HTTP_IF_NONE_MATCH']) ? array_map('trim', explode(',', trim($_SERVER['HTTP_IF_NONE_MATCH']))) : array();
    header('Last-Modified: ' . gmdate('r', $lastModified));
    header('Cache-Control: max-age=604800, public');
    header('ETag: ' . $etag);
    header('Vary: Accept, Sec-CH-Viewport-Width, Sec-CH-Width, Sec-CH-DPR');

    // Modification dates alone cannot distinguish images encoded by older gateway versions.
    if(in_array($etag, $ifNoneMatch, true)
        || (count($ifNoneMatch) === 1 && in_array('*', $ifNoneMatch, true))) {
        http_response_code(304);
    }
    else if($use_cache) {
        $cacheRoot = $imageRoot . DIRECTORY_SEPARATOR . 'cache';
        if(!is_dir($cacheRoot) && !@mkdir($cacheRoot, 0755, true) && !is_dir($cacheRoot)) {
            throw new RuntimeException('Error: Not able to create cache directory.');
        }
        $cacheRoot = realpath($cacheRoot);
        if(!$cacheRoot
            || ($cacheRoot !== $imageRoot && !str_starts_with($cacheRoot, $rootPrefix))) {
            throw new RuntimeException('Error: Invalid cache directory.');
        }

        $sourceKey = hash('sha256', substr($filepath, strlen($rootPrefix)));
        $cached_file = $cacheRoot . DIRECTORY_SEPARATOR . $cacheVersion . '-q' . $quality
            . DIRECTORY_SEPARATOR . $reqWidth . DIRECTORY_SEPARATOR
            . $sourceKey . '-' . $lastModified . '.' . $outputType;

        if(!file_exists($cached_file) || filemtime($cached_file) < $lastModified) {
            if(!is_writable($cacheRoot)) {
                throw new RuntimeException('Error: Not able to write to cache directory.');
            }

            $cachePrefix = rtrim($cacheRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
            $cache_folder = $cacheRoot;
            $directories = array($cacheVersion . '-q' . $quality, (string) $reqWidth);
            foreach($directories as $directory) {
                if($directory === '' || $directory === '.') {
                    continue;
                }
                $nextDirectory = $cache_folder . DIRECTORY_SEPARATOR . $directory;
                if(!is_dir($nextDirectory) && !@mkdir($nextDirectory, 0755) && !is_dir($nextDirectory)) {
                    throw new RuntimeException('Error: Not able to create cache directory.');
                }
                $cache_folder = realpath($nextDirectory);
                if(!$cache_folder || !str_starts_with($cache_folder, $cachePrefix)) {
                    throw new RuntimeException('Error: Invalid cache directory.');
                }
            }
            $cached_file = $cache_folder . DIRECTORY_SEPARATOR . basename($cached_file);
            if(is_link($cached_file)) {
                showError();
            }

            if(!$image->load($filepath, $imageInfo['orientation'])) {
                showError();
            }
            verifySourceVersion($filepath, $lastModified);
            if($reqWidth < $imageWidth) {
                $image->resizeToWidth($reqWidth, $outputType !== 'jpeg');
            }
            $temporaryFile = tempnam($cache_folder, '.image-proxy-');
            if($temporaryFile === false) {
                throw new RuntimeException('Error: Not able to create temporary cache file.');
            }
            try {
                if(dirname($temporaryFile) !== $cache_folder) {
                    throw new RuntimeException('Error: Temporary cache file is outside the cache directory.');
                }
                if(!$image->save($outputType, $temporaryFile, $quality)) {
                    throw new RuntimeException('Error: Not able to write cached image.');
                }
                clearstatcache(true, $temporaryFile);
                $cacheSize = filesize($temporaryFile);
                if($cacheSize === false || $cacheSize === 0) {
                    throw new RuntimeException('Error: Cached image is empty.');
                }
                if(!rename($temporaryFile, $cached_file)) {
                    throw new RuntimeException('Error: Not able to publish cached image.');
                }
            }
            finally {
                if(file_exists($temporaryFile) && !unlink($temporaryFile)) {
                    error_log('Error: Not able to remove temporary cache file: ' . $temporaryFile);
                }
            }
        }

        $cachedRealPath = realpath($cached_file);
        $cachePrefix = rtrim($cacheRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
        if(!$cachedRealPath
            || ($cachedRealPath !== $cacheRoot && !str_starts_with($cachedRealPath, $cachePrefix))) {
            showError();
        }

        $image->outputHeader($outputType);

        if(!readfile($cachedRealPath)) {
            showError();
        }
    }
    else {
        if(!$image->load($filepath, $imageInfo['orientation'])) {
            showError();
        }
        verifySourceVersion($filepath, $lastModified);
        if($reqWidth < $imageWidth) {
            $image->resizeToWidth($reqWidth, $outputType !== 'jpeg');
        }

        if(!$image->output($outputType, $quality)) {
            showError();
        }
    }

    $image->destroy();
}

?>
