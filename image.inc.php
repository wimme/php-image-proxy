<?php

class ImageProxy {
    var $image = NULL;
    var $filepath = NULL;

    private function fileExtension($name) {
        $n = strrpos($name, '.');
        return ($n === false) ? '' : substr($name, $n+1);
    }

    public function load($filepath) {
        $this->destroy();
        $this->filepath = $filepath;
        $extension = $this->fileExtension($filepath);
        switch(strtolower($extension)) {
            case 'jpg':
            case 'jpeg':
                $this->image = imagecreatefromjpeg($filepath);
                break;
            case 'gif':
                $this->image = imagecreatefromgif($filepath);
                break;
            case 'png':
                $this->image = imagecreatefrompng($filepath);
                break;
            case 'bmp':
                $this->image = imagecreatefrombmp($filepath);
                break;
            case 'webp':
                $this->image = imagecreatefromwebp($filepath);
                break;
            case 'avif':
                $this->image = imagecreatefromavif($filepath);
                break;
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

    public function save($type = 'jpeg', $filename, $compression = 75) {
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

    public function resizeToWidth($width) {
        $ratio = $width / $this->getWidth();
        $height = round($this->getheight() * $ratio);
        $this->resize($width, $height);
    }

    public function scale($scale) {
        $width = round($this->getWidth() * $scale / 100);
        $height = round($this->getheight() * $scale / 100);
        $this->resize($width, $height);
    }

    public function resize($width, $height) {
        $new_image = imagecreatetruecolor($width, $height);
        imagecopyresampled($new_image, $this->image, 0, 0, 0, 0, $width, $height, $this->getWidth(), $this->getHeight());
        imagedestroy($this->image);
        $this->image = $new_image;
    }

    public function destroy() {
        if($this->image) {
            imagedestroy($this->image);
            $this->image = NULL;
        }
        $this->filepath = NULL;
    }
}

?>
