<?php

class ImageProxy {
    var $image = NULL;
    var $filepath = NULL;

    private function fileExtension($name) {
        $n = strrpos($name, '.');
        return ($n === false) ? '' : substr($name, $n+1);
    }

    public function getInfo($filepath) {
        $types = array(
            'jpg' => IMAGETYPE_JPEG,
            'jpeg' => IMAGETYPE_JPEG,
            'gif' => IMAGETYPE_GIF,
            'png' => IMAGETYPE_PNG,
            'bmp' => IMAGETYPE_BMP,
            'webp' => IMAGETYPE_WEBP,
            'avif' => IMAGETYPE_AVIF
        );
        $extension = strtolower($this->fileExtension($filepath));
        if(!isset($types[$extension])) {
            return false;
        }

        $info = getimagesize($filepath);
        if(!$info || $info[2] !== $types[$extension]) {
            return false;
        }
        $info['orientation'] = 1;
        if($info[2] === IMAGETYPE_JPEG) {
            if(!function_exists('exif_read_data')) {
                throw new RuntimeException('Error: EXIF extension is required for JPEG images.');
            }
            $exif = exif_read_data($filepath, 'IFD0');
            if(isset($exif['Orientation'])) {
                $orientation = filter_var($exif['Orientation'], FILTER_VALIDATE_INT);
                if($orientation === false || $orientation < 1 || $orientation > 8) {
                    error_log('Invalid EXIF orientation: ' . $filepath);
                }
                else {
                    $info['orientation'] = $orientation;
                }
            }
            if($info['orientation'] >= 5) {
                list($info[0], $info[1]) = array($info[1], $info[0]);
            }
        }
        return $info;
    }

    public function load($filepath, $orientation = 1) {
        $this->destroy();
        $this->filepath = $filepath;
        $decoders = array(
            'jpg' => 'imagecreatefromjpeg',
            'jpeg' => 'imagecreatefromjpeg',
            'gif' => 'imagecreatefromgif',
            'png' => 'imagecreatefrompng',
            'bmp' => 'imagecreatefrombmp',
            'webp' => 'imagecreatefromwebp',
            'avif' => 'imagecreatefromavif'
        );
        $extension = strtolower($this->fileExtension($filepath));
        if(!isset($decoders[$extension])) {
            return false;
        }
        $decoder = $decoders[$extension];
        if(!function_exists($decoder)) {
            error_log('Image decoder is unavailable: ' . $decoder);
            return false;
        }

        $this->image = $decoder($filepath);
        if(!$this->image) {
            return false;
        }
        if(in_array($orientation, array(2, 5, 7), true) && !imageflip($this->image, IMG_FLIP_HORIZONTAL)) {
            throw new RuntimeException('Error: Not able to orient image.');
        }
        if($orientation === 4 && !imageflip($this->image, IMG_FLIP_VERTICAL)) {
            throw new RuntimeException('Error: Not able to orient image.');
        }
        $angle = 0;
        if($orientation === 3) {
            $angle = 180;
        }
        else if($orientation === 5 || $orientation === 8) {
            $angle = 90;
        }
        else if($orientation === 6 || $orientation === 7) {
            $angle = 270;
        }
        if($angle !== 0) {
            $rotated = imagerotate($this->image, $angle, 0);
            if(!$rotated) {
                throw new RuntimeException('Error: Not able to orient image.');
            }
            $this->image = $rotated;
        }
        return $this->image;
    }

    public function outputHeader($type = 'jpeg') {
        switch($type) {
            case 'avif':
                header('Content-Type: image/avif');
                break;
            case 'webp':
                header('Content-Type: image/webp');
                break;
            case 'jpeg':
                header('Content-Type: image/jpeg');
                break;
        }
    }

    public function output($type = 'jpeg', $compression = 75) {
        $this->outputHeader($type);
        return $this->save($type, NULL, $compression);
    }

    public function save($type, $filename, $compression = 75) {
        if($type === 'avif' || $type === 'webp') {
            if(!imageistruecolor($this->image) && !imagepalettetotruecolor($this->image)) {
                throw new RuntimeException('Error: Not able to convert palette image.');
            }
            imagesavealpha($this->image, true);
        }
        switch($type) {
            case 'avif':
                return imageavif($this->image, $filename, $compression);
            case 'webp':
                return imagewebp($this->image, $filename, $compression);
            case 'jpeg':
                return imagejpeg($this->image, $filename, $compression);
        }
    }

    public function getLastModified() {
        return filemtime($this->filepath);
    }

    public function getWidth() {
        return imagesx($this->image);
    }

    public function getHeight() {
        return imagesy($this->image);
    }

    public function resizeToHeight($height) {
        $ratio = $height / $this->getHeight();
        $width = round($this->getWidth() * $ratio);
        $this->resize($width, $height);
    }

    public function resizeToWidth($width, $preserveAlpha = false) {
        $ratio = $width / $this->getWidth();
        $height = max(1, round($this->getheight() * $ratio));
        $this->resize($width, $height, $preserveAlpha);
    }

    public function scale($scale) {
        $width = round($this->getWidth() * $scale / 100);
        $height = round($this->getheight() * $scale / 100);
        $this->resize($width, $height);
    }

    public function resize($width, $height, $preserveAlpha = false) {
        $new_image = imagecreatetruecolor($width, $height);
        if($preserveAlpha) {
            imagealphablending($new_image, false);
            imagesavealpha($new_image, true);
            $transparent = imagecolorallocatealpha($new_image, 0, 0, 0, 127);
            imagefill($new_image, 0, 0, $transparent);
        }
        imagecopyresampled($new_image, $this->image, 0, 0, 0, 0, $width, $height, $this->getWidth(), $this->getHeight());
        $this->image = $new_image;
    }

    public function destroy() {
        $this->image = NULL;
        $this->filepath = NULL;
    }
}

?>
