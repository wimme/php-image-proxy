<?php

if(isset($argv[1]) && $argv[1] === '--request') {
    chdir($argv[8] === 'elsewhere' ? dirname($argv[2]) : $argv[2]);
    if($argv[6] === '-') {
        unset($_SERVER['REQUEST_URI']);
    }
    else {
        $_SERVER['REQUEST_URI'] = $argv[6] . '?' . $argv[3];
    }
    parse_str($argv[3], $_GET);
    if($argv[4] !== '-') {
        $_SERVER['HTTP_ACCEPT'] = $argv[4];
    }
    if($argv[5] !== '-') {
        $_SERVER['HTTP_SEC_CH_DPR'] = $argv[5];
    }
    foreach(json_decode($argv[7], true, 512, JSON_THROW_ON_ERROR) as $name => $value) {
        $_SERVER[$name] = $value;
    }
    if(isset($_SERVER['TEST_EMPTY_ENCODER'])) {
        function imagewebp($image, $file = NULL, $quality = -1) {
            return true;
        }
    }
    if(isset($_SERVER['TEST_METADATA_RACE'])) {
        function getimagesize($file) {
            touch($file, time() - 5);
            return array(400, 100, IMAGETYPE_PNG);
        }
    }
    if(isset($_SERVER['TEST_DECODE_RACE'])) {
        function imagecreatefrompng($file) {
            touch($file, time() - 5);
            return imagecreatetruecolor(400, 100);
        }
    }
    register_shutdown_function(function() {
        fwrite(STDERR, 'status=' . (http_response_code() ?: 200) . "\n");
    });
    require $argv[2] . '/index.php';
    exit;
}

$tempFile = tempnam(sys_get_temp_dir(), 'image-proxy-test-');
if($tempFile === false || !unlink($tempFile) || !mkdir($tempFile)) {
    throw new RuntimeException('Unable to create test directory');
}
$directory = $tempFile;

try {
    copy(__DIR__ . '/../index.php', $directory . '/index.php');
    copy(__DIR__ . '/../image.inc.php', $directory . '/image.inc.php');
    mkdir($directory . '/images');
    $imageRoot = $directory . '/images';
    $config = file_get_contents(__DIR__ . '/../config.local.example.php');
    if($config === false) {
        throw new RuntimeException('Unable to read example configuration');
    }
    $writeConfig = function($widths, $maxPixels = 25000000) use ($directory, $imageRoot, $config) {
        file_put_contents($directory . '/config.local.php', $config
            . "\n\$path = " . var_export($imageRoot, true) . ';'
            . "\n\$cached_widths = " . var_export($widths, true) . ';'
            . "\n\$max_source_pixels = " . $maxPixels . ";\n");
    };
    $writeConfig(array());
    $cacheFiles = array();
    $cachePath = function($source, $width, $type = 'jpeg', $mtime = null) use ($imageRoot, &$cacheFiles) {
        $quality = array('jpeg' => 82, 'webp' => 80, 'avif' => 65)[$type];
        $path = $imageRoot . '/cache/v4-q' . $quality . '/' . $width . '/'
            . hash('sha256', $source) . '-' . ($mtime ?? filemtime($imageRoot . '/' . $source)) . '.' . $type;
        $cacheFiles[$path] = true;
        return $path;
    };
    $image = imagecreatetruecolor(400, 100);
    imagepng($image, $imageRoot . '/image.png');
    imagepng($image, $directory . '/outside.png');
    imagejpeg($image, $imageRoot . '/image.jpg');
    imagegif($image, $imageRoot . '/image.gif');
    unset($image);
    $image = imagecreatetruecolor(400, 100);
    imagealphablending($image, false);
    imagesavealpha($image, true);
    imagefill($image, 0, 0, imagecolorallocatealpha($image, 0, 0, 0, 127));
    imagepng($image, $imageRoot . '/transparent.png');
    unset($image);
    $image = imagecreatetruecolor(400, 1);
    imagepng($image, $imageRoot . '/wide.png');
    unset($image);
    $image = imagecreate(20, 20);
    $transparent = imagecolorallocate($image, 255, 0, 0);
    imagecolortransparent($image, $transparent);
    imagefill($image, 0, 0, $transparent);
    imagegif($image, $imageRoot . '/palette.gif');
    imagepng($image, $imageRoot . '/palette.png');
    unset($image);
    $image = imagecreatetruecolor(60, 40);
    imagefilledrectangle($image, 0, 0, 29, 19, imagecolorallocate($image, 255, 0, 0));
    imagefilledrectangle($image, 30, 0, 59, 19, imagecolorallocate($image, 0, 255, 0));
    imagefilledrectangle($image, 0, 20, 29, 39, imagecolorallocate($image, 0, 0, 255));
    imagefilledrectangle($image, 30, 20, 59, 39, imagecolorallocate($image, 255, 255, 0));
    ob_start();
    imagejpeg($image, NULL, 100);
    $jpeg = ob_get_clean();
    unset($image);
    for($orientation = 1; $orientation <= 8; $orientation++) {
        $exif = "Exif\0\0II" . pack('vVv', 42, 8, 1)
            . pack('vvVv', 0x0112, 3, 1, $orientation) . "\0\0" . pack('V', 0);
        file_put_contents($imageRoot . '/orientation-' . $orientation . '.jpg',
            substr($jpeg, 0, 2) . "\xff\xe1" . pack('n', strlen($exif) + 2) . $exif . substr($jpeg, 2));
    }
    file_put_contents($imageRoot . '/not-an-image.txt', 'not an image');
    copy($imageRoot . '/image.png', $imageRoot . '/photo..png');
    copy($imageRoot . '/image.png', $imageRoot . '/wrong.jpg');
    symlink($directory . '/outside.png', $imageRoot . '/outside-link.png');

    $request = function($query, $accept = '-', $dpr = '-', $path = '/image.png', $headers = array(), $phpOptions = array(), $allowLog = false, $cwd = 'normal', $allowFailure = false) use ($directory) {
        $process = proc_open(
            array_merge(array(PHP_BINARY), $phpOptions, array(__FILE__, '--request', $directory, $query, $accept, $dpr, $path, json_encode($headers, JSON_THROW_ON_ERROR), $cwd)),
            array(1 => array('pipe', 'w'), 2 => array('pipe', 'w')),
            $pipes
        );
        if(!is_resource($process)) {
            throw new RuntimeException('Unable to start request');
        }
        $body = stream_get_contents($pipes[1]);
        $errors = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exitCode = proc_close($process);
        if((!$allowFailure && $exitCode !== 0) || !preg_match('/(?:^|\n)status=(\d+)\n$/D', $errors, $status)
            || (!$allowLog && $errors !== 'status=' . $status[1] . "\n")) {
            throw new RuntimeException('Request failed: ' . $errors);
        }
        return array((int) $status[1], $body, $errors, $exitCode);
    };
    $assert = function($condition, $message) {
        if(!$condition) {
            throw new RuntimeException($message);
        }
    };

    unlink($directory . '/config.local.php');
    list($status, $body, $errors, $exitCode) = $request('w=80', '*/*', '-', '/image.png', array(),
        array('-d', 'display_errors=0', '-d', 'log_errors=1'), true, 'normal', true);
    $assert($exitCode !== 0 && $body === '' && strpos($errors, 'Not able to read config.local.php') !== false,
        'Missing local configuration fails explicitly');
    $writeConfig(array());

    foreach(array('/', '-') as $path) {
        list($status, $body) = $request('', '*/*', '-', $path);
        $assert($status === 200 && strpos($body, 'Image Proxy') !== false, 'Root or missing request URI shows homepage');
    }

    list($status, $body) = $request('w=80', '*/*', '-', '/image.png', array(), array(), false, 'elsewhere');
    $info = getimagesizefromstring($body);
    $assert($status === 200 && $info[0] === 80, 'Includes work from another working directory');

    list($status, $body) = $request('vw=101&dpr=1.5');
    $info = getimagesizefromstring($body);
    $assert($status === 200 && $info[0] === 152 && $info['mime'] === 'image/jpeg', 'Fractional query DPR');

    list($status, $body) = $request('vw=101', '*/*', '1.25');
    $info = getimagesizefromstring($body);
    $assert($status === 200 && $info[0] === 127 && $info['mime'] === 'image/jpeg', 'Fractional header DPR');

    list($status, $body) = $request('vw=101&dpr=1.5&w=80', '*/*');
    $info = getimagesizefromstring($body);
    $assert($status === 200 && $info[0] === 80, 'Explicit width overrides DPR');

    list($status, $body) = $request('vw=101&dpr=1.5', '*/*', '2', '/image.png', array('HTTP_SEC_CH_VIEWPORT_WIDTH' => '60'));
    $info = getimagesizefromstring($body);
    $assert($status === 200 && $info[0] === 152, 'Query viewport and DPR override client hints');

    list($status, $body) = $request('vw=101&dpr=1.5', '*/*', '-', '/image.png', array('HTTP_SEC_CH_WIDTH' => '80'));
    $info = getimagesizefromstring($body);
    $assert($status === 200 && $info[0] === 80, 'Width client hint overrides viewport and DPR');

    list($status, $body) = $request('vw=1000&dpr=1.5', '*/*');
    $info = getimagesizefromstring($body);
    $assert($status === 200 && $info[0] === 400, 'Requested width is capped at source width');

    list($status, $body) = $request('vw=200&dpr=1.5&p=50', '*/*');
    $info = getimagesizefromstring($body);
    $assert($status === 200 && $info[0] === 150 && $info[1] === 38, 'Percentage resizing preserves aspect ratio');

    list($status, $body) = $request('w=1', '*/*', '-', '/wide.png');
    $info = getimagesizefromstring($body);
    $assert($status === 200 && $info[0] === 1 && $info[1] === 1, 'Extremely wide image keeps a nonzero height');

    list($status, $body) = $request('vw=200&dpr=0.5', '*/*');
    $info = getimagesizefromstring($body);
    $assert($status === 200 && $info[0] === 100, 'DPR below one reduces the requested width');

    list($status, $body) = $request('vw=200', '*/*', '0.5');
    $info = getimagesizefromstring($body);
    $assert($status === 200 && $info[0] === 100, 'DPR client hint below one reduces the requested width');

    foreach(array('dpr=1e1000', 'vw=1000&dpr=1e308', 'dpr=-1', 'w=abc', 'vw=0', 'p=0',
        'p=abc', 'w[]=1', 'vw[]=1', 'w=999999999999999999999999999') as $query) {
        list($status, $body) = $request($query, '*/*');
        $assert($status === 400 && $body === '', 'Invalid image parameters: ' . $query);
    }

    $writeConfig(array(), 40000);
    list($status, $body) = $request('w=80', '*/*');
    $assert($status === 200, 'Image at the source pixel limit is allowed');
    $writeConfig(array(), 39999);
    list($status, $body, $errors) = $request('w=80', '*/*', '-', '/image.png', array(), array('-d', 'disable_functions=imagecreatefrompng'), true);
    $assert($status === 403 && $body === '' && strpos($errors, 'source pixel limit') !== false,
        'Oversized image is rejected before decoding');
    $writeConfig(array());

    list($status, $body) = $request('w=80', 'image/avif;q=0,image/webp;q=0,image/jpeg;q=1');
    $info = getimagesizefromstring($body);
    $assert($status === 200 && $info['mime'] === 'image/jpeg', 'Excluded formats');

    list($status, $body) = $request('w=80', 'image/*;q=1,image/avif;q=0,image/webp;q=0,image/jpeg;q=0');
    $assert($status === 406 && $body === '', 'Specific exclusions override wildcard');

    foreach(array('application/json', 'image/jpeg;q=1.1', 'image/jpeg;q=invalid') as $accept) {
        list($status, $body) = $request('w=80', $accept);
        $assert($status === 406 && $body === '', 'Unsupported or invalid Accept: ' . $accept);
    }

    list($status, $body) = $request('w=80', ' IMAGE/JPEG ; Q=1.000 ');
    $info = getimagesizefromstring($body);
    $assert($status === 200 && $info['mime'] === 'image/jpeg', 'Accept is case-insensitive');

    if(function_exists('imagewebp')) {
        list($status, $body) = $request('w=80', 'image/webp;q=0.4,image/jpeg;q=0.9');
        $info = getimagesizefromstring($body);
        $assert($status === 200 && $info['mime'] === 'image/jpeg', 'Highest quality wins');

        list($status, $body) = $request('w=80', 'image/webp;q=1,image/jpeg;q=0.5');
        $info = getimagesizefromstring($body);
        $assert($status === 200 && $info['mime'] === 'image/webp', 'Preferred WebP');

        list($status, $body) = $request('w=80', 'image/*;q=0.8,image/jpeg;q=0,image/avif;q=0');
        $info = getimagesizefromstring($body);
        $assert($status === 200 && $info['mime'] === 'image/webp', 'Wildcard allows formats not explicitly excluded');
    }

    if(function_exists('imageavif')) {
        list($status, $body) = $request('w=80', 'image/avif;q=1,image/jpeg;q=0.5');
        $info = getimagesizefromstring($body);
        $assert($status === 200 && $info['mime'] === 'image/avif', 'Preferred AVIF');
    }

    $transparentFormats = array();
    if(function_exists('imagewebp')) {
        $transparentFormats[] = 'image/webp';
    }
    if(function_exists('imageavif')) {
        $transparentFormats[] = 'image/avif';
    }
    foreach($transparentFormats as $format) {
        foreach(array(10, 400) as $width) {
            list($status, $body) = $request('w=' . $width, $format, '-', '/transparent.png');
            $decoded = imagecreatefromstring($body);
            $pixel = imagecolorsforindex($decoded, imagecolorat($decoded, 0, 0));
            $assert($status === 200 && imagesx($decoded) === $width && $pixel['alpha'] >= 120,
                'Transparency survives ' . $format . ' output at width ' . $width);
            unset($decoded);
        }
        foreach(array('palette.gif', 'palette.png') as $source) {
            list($status, $body) = $request('w=20', $format, '-', '/' . $source);
            $decoded = imagecreatefromstring($body);
            $pixel = imagecolorsforindex($decoded, imagecolorat($decoded, 0, 0));
            $assert($status === 200 && imagesx($decoded) === 20 && $pixel['alpha'] >= 120,
                'Unresized transparent palette image encodes as ' . $format . ': ' . $source);
            unset($decoded);
        }
    }

    $corners = array(
        1 => 'RGBY', 2 => 'GRYB', 3 => 'YBGR', 4 => 'BYRG',
        5 => 'RBGY', 6 => 'BRYG', 7 => 'YGBR', 8 => 'GYRB'
    );
    foreach($corners as $orientation => $expected) {
        list($status, $body) = $request('w=400', 'image/jpeg', '-', '/orientation-' . $orientation . '.jpg');
        $decoded = imagecreatefromstring($body);
        $width = imagesx($decoded);
        $height = imagesy($decoded);
        $actual = '';
        foreach(array(array(5, 5), array($width - 6, 5), array(5, $height - 6), array($width - 6, $height - 6)) as $point) {
            $pixel = imagecolorsforindex($decoded, imagecolorat($decoded, $point[0], $point[1]));
            $actual .= $pixel['red'] > 160 && $pixel['green'] > 160 ? 'Y'
                : ($pixel['red'] > $pixel['green'] && $pixel['red'] > $pixel['blue'] ? 'R'
                    : ($pixel['green'] > $pixel['blue'] ? 'G' : 'B'));
        }
        $assert($status === 200 && $actual === $expected
            && $width === ($orientation >= 5 ? 40 : 60)
            && $height === ($orientation >= 5 ? 60 : 40), 'EXIF orientation ' . $orientation);
        unset($decoded);
    }
    list($status, $body) = $request('w=400', 'image/jpeg', '-', '/orientation-6.jpg',
        array('HTTP_IF_NONE_MATCH' => '*'), array('-d', 'disable_functions=imagecreatefromjpeg'));
    $assert($status === 304 && $body === '', 'Oriented JPEG conditional response avoids decoding');

    foreach(array('/../outside.png', '/%2e%2e%2foutside.png', '/outside-link.png', '/missing.png', '/not-an-image.txt', '/wrong.jpg') as $path) {
        list($status, $body) = $request('', '*/*', '-', $path);
        $assert($status === 404 && $body === '', 'Rejected path: ' . $path);
    }
    foreach(array('/image.jpg', '/image.gif') as $path) {
        list($status, $body) = $request('w=80', '*/*', '-', $path);
        $info = getimagesizefromstring($body);
        $assert($status === 200 && $info[0] === 80 && $info['mime'] === 'image/jpeg', 'Supported source format: ' . $path);
    }
    list($status, $body) = $request('w=80', '*/*', '-', '/photo..png');
    $info = getimagesizefromstring($body);
    $assert($status === 200 && $info[0] === 80, 'Filename containing two dots is allowed');

    $writeConfig(array(100, 200, 300));
    list($status, $firstBody) = $request('vw=101&dpr=1.5', '*/*');
    $info = getimagesizefromstring($firstBody);
    $cacheFile = $cachePath('image.png', 200);
    $assert($status === 200 && $info[0] === 200 && is_file($cacheFile), 'Fractional DPR cache miss');
    touch($cacheFile, time() + 10);
    clearstatcache(true, $cacheFile);
    $cacheTime = filemtime($cacheFile);
    list($status, $body) = $request('vw=101&dpr=1.5', '*/*');
    clearstatcache(true, $cacheFile);
    $assert($status === 200 && $body === $firstBody && filemtime($cacheFile) === $cacheTime, 'Cache hit reuses generated image');

    list($status, $body) = $request('vw=101&dpr=1.5', '*/*', '-', '/./image.png');
    $assert($status === 200 && $body === $firstBody && !file_exists($cachePath('./image.png', 200)),
        'Equivalent source paths share the canonical cache key');

    list($status, $body) = $request('vw=101&dpr=1.5', '*/*', '-', '/image.png', array(), array('-d', 'disable_functions=imagecreatefrompng'));
    $assert($status === 200 && $body === $firstBody, 'Cache hit does not decode the source image');

    list($status, $body) = $request('w=200', '*/*', '-', '/image.png', array('HTTP_IF_NONE_MATCH' => '*'), array('-d', 'disable_functions=imagecreatefrompng'));
    $assert($status === 304 && $body === '', 'Conditional response does not decode the source image');

    list($status, $body, $errors) = $request('w=200', '*/*', '-', '/photo..png', array(), array('-d', 'disable_functions=imagecreatefrompng'), true);
    $assert($status === 404 && $body === '' && strpos($errors, 'Image decoder is unavailable') !== false,
        'Unavailable decoder is logged and fails without a fatal error');

    touch($cacheFile, time() - 20);
    list($status, $body) = $request('vw=101&dpr=1.5', '*/*');
    clearstatcache(true, $cacheFile);
    $assert($status === 200 && $body === $firstBody && filemtime($cacheFile) > time() - 20, 'Stale cache is regenerated');

    $cachePath('image.png', 300);
    list($status, $body) = $request('w=350', '*/*');
    $info = getimagesizefromstring($body);
    $assert($status === 200 && $info[0] === 300
        && !file_exists($cachePath('image.png', 350)), 'Cache width is capped at the largest bucket');
    $cappedBody = $body;
    list($status, $body) = $request('w=301', '*/*');
    $assert($status === 200 && $body === $cappedBody
        && !file_exists($cachePath('image.png', 301)), 'Oversized widths share the capped cache entry');

    if(function_exists('imagewebp')) {
        foreach(array('palette.gif', 'palette.png') as $source) {
            $paletteCache = $cachePath($source, 20, 'webp');
            list($status, $body) = $request('w=20', 'image/webp', '-', '/' . $source);
            $decoded = imagecreatefromstring($body);
            $pixel = imagecolorsforindex($decoded, imagecolorat($decoded, 0, 0));
            $assert($status === 200 && $pixel['alpha'] >= 120 && filesize($paletteCache) > 0,
                'Cached palette output preserves transparency: ' . $source);
            unset($decoded);
        }
        $cachePath('transparent.png', 100, 'webp');
        list($status, $body) = $request('w=100', 'image/webp', '-', '/transparent.png');
        $decoded = imagecreatefromstring($body);
        $pixel = imagecolorsforindex($decoded, imagecolorat($decoded, 0, 0));
        $assert($status === 200 && imagesx($decoded) === 100 && $pixel['alpha'] >= 120,
            'Cached resized WebP preserves transparency');
        unset($decoded);

        copy($imageRoot . '/image.png', $imageRoot . '/empty-output.png');
        $emptyCache = $cachePath('empty-output.png', 100, 'webp');
        list($status, $body, $errors, $exitCode) = $request('w=100', 'image/webp', '-', '/empty-output.png',
            array('TEST_EMPTY_ENCODER' => '1'), array('-d', 'disable_functions=imagewebp'), true, 'normal', true);
        $assert($exitCode !== 0 && strpos($errors, 'Cached image is empty') !== false
            && !file_exists($emptyCache) && glob($imageRoot . '/cache/v4-q80/100/.image-proxy-*') === array(),
            'Empty encoded cache output is rejected and removed');
    }

    copy($imageRoot . '/image.png', $imageRoot . '/a.png');
    mkdir($imageRoot . '/a.png.jpeg');
    copy($imageRoot . '/image.png', $imageRoot . '/a.png.jpeg/b.png');
    foreach(array('a.png', 'a.png.jpeg/b.png') as $source) {
        $cachePath($source, 100);
        list($status, $body) = $request('w=100', 'image/jpeg', '-', '/' . $source);
        $info = getimagesizefromstring($body);
        $assert($status === 200 && $info[0] === 100, 'Cache path does not collide for ' . $source);
    }

    $generationSource = $imageRoot . '/generation.png';
    copy($imageRoot . '/image.png', $generationSource);
    $oldMtime = time() - 40;
    touch($generationSource, $oldMtime);
    $oldCache = $cachePath('generation.png', 100, 'jpeg', $oldMtime);
    list($status, $oldBody) = $request('w=100', 'image/jpeg', '-', '/generation.png');
    $assert($status === 200 && is_file($oldCache), 'Old source generation is cached');
    $image = imagecreatetruecolor(400, 100);
    imagefill($image, 0, 0, imagecolorallocate($image, 255, 0, 0));
    imagepng($image, $generationSource);
    unset($image);
    $newMtime = time() - 20;
    touch($generationSource, $newMtime);
    clearstatcache(true, $generationSource);
    $newCache = $cachePath('generation.png', 100, 'jpeg', $newMtime);
    list($status, $newBody) = $request('w=100', 'image/jpeg', '-', '/generation.png');
    $assert($status === 200 && $newBody !== $oldBody && is_file($newCache) && $oldCache !== $newCache,
        'Updated source uses a new cache generation');
    file_put_contents($oldCache, $oldBody);
    list($status, $body) = $request('w=100', 'image/jpeg', '-', '/generation.png');
    $assert($status === 200 && $body === $newBody, 'Late old-generation publication cannot replace the new generation');

    foreach(array('metadata' => 'getimagesize', 'decode' => 'imagecreatefrompng') as $phase => $disabledFunction) {
        $source = 'race-' . $phase . '.png';
        copy($imageRoot . '/image.png', $imageRoot . '/' . $source);
        $mtime = time() - 20;
        touch($imageRoot . '/' . $source, $mtime);
        $raceCache = $cachePath($source, 100, 'jpeg', $mtime);
        $header = $phase === 'metadata' ? 'TEST_METADATA_RACE' : 'TEST_DECODE_RACE';
        list($status, $body, $errors, $exitCode) = $request('w=100', 'image/jpeg', '-', '/' . $source,
            array($header => '1'), array('-d', 'disable_functions=' . $disabledFunction), true, 'normal', true);
        $assert($exitCode !== 0 && strpos($errors, 'Source image changed during processing') !== false
            && !file_exists($raceCache), 'Source changes during ' . $phase . ' cannot populate the cache');
    }

    $cachePath('photo..png', 100);
    $workers = array();
    $failures = array();
    try {
        for($i = 0; $i < 12; $i++) {
            $process = proc_open(
                array(PHP_BINARY, __FILE__, '--request', $directory, 'w=100', '*/*', '-', '/photo..png', '{}', 'normal'),
                array(1 => array('pipe', 'w'), 2 => array('pipe', 'w')),
                $pipes
            );
            if(!is_resource($process)) {
                throw new RuntimeException('Unable to start concurrent request');
            }
            $workers[] = array($process, $pipes);
        }
        foreach($workers as $key => $worker) {
            list($process, $pipes) = $worker;
            $body = stream_get_contents($pipes[1]);
            $errors = stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $exitCode = proc_close($process);
            unset($workers[$key]);
            $decoded = @imagecreatefromstring($body);
            if($exitCode !== 0 || $errors !== "status=200\n" || !$decoded || imagesx($decoded) !== 100) {
                $failures[] = 'Concurrent request failed: ' . $errors;
            }
            if($decoded) {
                unset($decoded);
            }
        }
    }
    finally {
        foreach($workers as $worker) {
            proc_terminate($worker[0]);
            foreach($worker[1] as $pipe) {
                fclose($pipe);
            }
            proc_close($worker[0]);
        }
    }
    $assert(empty($failures), implode("\n", $failures));
    $assert(glob($imageRoot . '/cache/v4-q82/100/.image-proxy-*') === array(), 'Temporary cache files are removed');

    $cacheLink = $cachePath('photo..png', 200);
    symlink($directory . '/outside.png', $cacheLink);
    list($status, $body) = $request('w=200', '*/*', '-', '/photo..png');
    $assert($status === 404 && $body === '', 'Cache symlink outside the root is rejected');

    $writeConfig(array(100, 200, 300), 40000);
    $image = imagecreatetruecolor(401, 100);
    imagepng($image, $imageRoot . '/oversized.png');
    unset($image);
    $cachePath('oversized.png', 100);
    $cachePath('image.png', 100);

    $server = proc_open(
        array(PHP_BINARY, '-d', 'display_errors=0', '-d', 'log_errors=1', '-S', '127.0.0.1:0', 'index.php'),
        array(0 => array('pipe', 'r'), 1 => array('pipe', 'w'), 2 => array('pipe', 'w')),
        $serverPipes,
        $directory
    );
    if(!is_resource($server)) {
        throw new RuntimeException('Unable to start HTTP server');
    }
    try {
        stream_set_timeout($serverPipes[2], 5);
        $startup = fgets($serverPipes[2]);
        if($startup === false || !preg_match('/127\.0\.0\.1:(\d+)/', $startup, $address)) {
            throw new RuntimeException('HTTP server failed to start: ' . $startup);
        }
        $httpRequest = function($path, $headers = array()) use ($address) {
            $context = stream_context_create(array('http' => array(
                'ignore_errors' => true,
                'timeout' => 5,
                'header' => implode("\r\n", $headers)
            )));
            $body = file_get_contents('http://127.0.0.1:' . $address[1] . $path, false, $context);
            if($body === false || !preg_match('/^HTTP\/\S+ (\d+)/', $http_response_header[0], $status)) {
                throw new RuntimeException('HTTP request failed: ' . $path);
            }
            $responseHeaders = array();
            foreach(array_slice($http_response_header, 1) as $header) {
                $parts = explode(':', $header, 2);
                if(count($parts) === 2) {
                    $responseHeaders[strtolower(trim($parts[0]))] = trim($parts[1]);
                }
            }
            return array((int) $status[1], $responseHeaders, $body);
        };

        rename($directory . '/config.local.php', $directory . '/config.local.saved.php');
        try {
            list($status, $headers, $body) = $httpRequest('/image.png?w=100', array('Accept: image/jpeg'));
            $assert($status === 500 && $body === '' && ($headers['cache-control'] ?? '') === 'no-store',
                'Missing local configuration returns a non-cacheable 500');
        }
        finally {
            rename($directory . '/config.local.saved.php', $directory . '/config.local.php');
        }

        list($status, $headers, $body) = $httpRequest('/image.png?vw=101&dpr=1.5', array('Accept: image/jpeg'));
        $assert($status === 200 && isset($headers['etag'], $headers['vary'], $headers['content-type'])
            && stripos($headers['vary'], 'Accept') !== false && $headers['content-type'] === 'image/jpeg'
            && ($headers['cache-control'] ?? '') === 'max-age=604800, public',
            'HTTP image response includes validators and Vary: Accept');
        $etag = $headers['etag'];

        list($status, $headers, $body) = $httpRequest('/image.png?vw=101&dpr=1.5', array('Accept: image/jpeg', 'If-None-Match: ' . $etag));
        $assert($status === 304 && $body === '' && ($headers['etag'] ?? null) === $etag
            && ($headers['cache-control'] ?? '') === 'max-age=604800, public', 'Matching ETag returns cacheable 304');

        list($status, $headers, $body) = $httpRequest('/image.png?vw=101&dpr=1.5', array('Accept: image/jpeg', 'If-None-Match: *'));
        $assert($status === 304 && $body === '', 'Wildcard ETag returns 304');

        list($status, $headers, $body) = $httpRequest('/image.png?w=300', array('Accept: image/jpeg', 'If-None-Match: ' . $etag));
        $assert($status === 200 && ($headers['etag'] ?? null) !== $etag, 'Different image width has a different ETag');

        if(function_exists('imagewebp')) {
            $cachePath('image.png', 200, 'webp');
            list($status, $headers, $body) = $httpRequest('/image.png?vw=101&dpr=1.5', array('Accept: image/webp', 'If-None-Match: ' . $etag));
            $assert($status === 200 && ($headers['etag'] ?? null) !== $etag
                && ($headers['content-type'] ?? null) === 'image/webp', 'Different output format has a different ETag');
        }

        list($status, $headers, $body) = $httpRequest('/image.png', array('Accept: image/jpeg;q=0,image/*;q=0,*/*;q=0'));
        $assert($status === 406 && $body === '' && stripos($headers['vary'] ?? '', 'Accept') !== false
            && ($headers['cache-control'] ?? '') === 'no-store', 'HTTP 406 varies by Accept and is not cacheable');

        list($status, $headers, $body) = $httpRequest('/image.png?w=invalid', array('Accept: image/jpeg'));
        $assert($status === 400 && ($headers['cache-control'] ?? '') === 'no-store', 'Invalid dimensions return a non-cacheable 400');

        list($status, $headers, $body) = $httpRequest('/oversized.png?w=100', array('Accept: image/jpeg'));
        $assert($status === 403 && ($headers['cache-control'] ?? '') === 'no-store', 'Oversized sources return a non-cacheable 403');

        list($status, $headers, $body) = $httpRequest('/photo..png?w=200', array('Accept: image/jpeg'));
        $assert($status === 404 && ($headers['cache-control'] ?? '') === 'no-store'
            && !isset($headers['etag']) && !isset($headers['last-modified']), 'HTTP 404 removes image cache headers');

        $cacheRoot = $imageRoot . '/cache';
        $permissions = fileperms($cacheRoot) & 0777;
        try {
            $assert(chmod($cacheRoot, 0555), 'Unable to make cache root read-only');
            clearstatcache(true, $cacheRoot);
            if(!is_writable($cacheRoot)) {
                list($status, $headers, $body) = $httpRequest('/image.png?w=100', array('Accept: image/jpeg'));
                $assert($status === 500 && ($headers['cache-control'] ?? '') === 'no-store'
                    && !isset($headers['etag']) && !isset($headers['last-modified']), 'Cache write failure is not cacheable');
            }
        }
        finally {
            chmod($cacheRoot, $permissions);
        }

        mkdir($imageRoot . '/nested/inside', 0755, true);
        copy($imageRoot . '/image.png', $imageRoot . '/nested/inside/image.png');
        mkdir($directory . '/outside-cache');
        $cacheFolder = $imageRoot . '/cache/v4-q82/100';
        rename($cacheFolder, $cacheFolder . '-saved');
        try {
            symlink($directory . '/outside-cache', $cacheFolder);
            list($status, $headers, $body) = $httpRequest('/nested/inside/image.png?w=100', array('Accept: image/jpeg'));
            $assert($status === 500 && count(scandir($directory . '/outside-cache')) === 2
                && ($headers['cache-control'] ?? '') === 'no-store'
                && !isset($headers['etag']) && !isset($headers['last-modified']),
                'Cache directory symlinks are rejected before creating outside files');
        }
        finally {
            unlink($cacheFolder);
            rename($cacheFolder . '-saved', $cacheFolder);
        }
    }
    finally {
        proc_terminate($server);
        foreach($serverPipes as $pipe) {
            fclose($pipe);
        }
        proc_close($server);
    }

    echo "Functional tests passed\n";
}
finally {
    foreach(array_keys($cacheFiles) as $file) {
        if(file_exists($file) || is_link($file)) {
            unlink($file);
        }
    }
    for($orientation = 1; $orientation <= 8; $orientation++) {
        $file = $imageRoot . '/orientation-' . $orientation . '.jpg';
        if(file_exists($file)) {
            unlink($file);
        }
    }
    foreach(array(
        'index.php', 'image.inc.php', 'config.local.php', 'outside.png',
        'images/image.png', 'images/image.jpg', 'images/image.gif', 'images/not-an-image.txt',
        'images/transparent.png', 'images/wide.png', 'images/wrong.jpg', 'images/palette.gif', 'images/palette.png', 'images/oversized.png',
        'images/empty-output.png', 'images/a.png', 'images/a.png.jpeg/b.png', 'images/generation.png',
        'images/race-metadata.png', 'images/race-decode.png',
        'images/photo..png', 'images/outside-link.png',
        'images/nested/inside/image.png'
    ) as $file) {
        if(file_exists($directory . '/' . $file) || is_link($directory . '/' . $file)) {
            unlink($directory . '/' . $file);
        }
    }
    foreach(array('images/cache/v4-q82/100', 'images/cache/v4-q82/200', 'images/cache/v4-q82/300', 'images/cache/v4-q82',
        'images/cache/v4-q80/20', 'images/cache/v4-q80/100', 'images/cache/v4-q80/200', 'images/cache/v4-q80', 'images/cache',
        'images/nested/inside', 'images/nested', 'images/a.png.jpeg', 'images', 'outside-cache/inside', 'outside-cache') as $folder) {
        if(is_dir($directory . '/' . $folder)) {
            rmdir($directory . '/' . $folder);
        }
    }
    rmdir($directory);
}
