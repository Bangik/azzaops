<?php

if (!function_exists('pdf_image_path')) {
    /**
     * Resize image for PDF embedding (dompdf holds decoded bitmaps in memory).
     * Returns cached thumbnail path, or original path if GD unavailable/failed.
     * ponytail: fixed 400px JPEG cache; switch to streamed generation if PDFs get huge.
     */
    function pdf_image_path(string $path, int $maxSize = 400): string
    {
        $full = public_path(ltrim($path, '/'));

        if (!is_file($full)) {
            return $full;
        }

        $info = @getimagesize($full);
        if (!$info || !in_array($info[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP], true)) {
            return $full;
        }

        // Small enough already — skip cache
        if (max($info[0], $info[1]) <= $maxSize && filesize($full) <= 150 * 1024) {
            return $full;
        }

        if (!function_exists('imagecreatetruecolor')) {
            return $full;
        }

        $cacheDir = storage_path('app/public/pdf-thumbs');
        if (!is_dir($cacheDir) && !@mkdir($cacheDir, 0755, true)) {
            return $full;
        }

        $hash = md5($path . filesize($full) . filemtime($full) . $maxSize);
        $cached = $cacheDir . '/' . $hash . '.jpg';
        if (is_file($cached)) {
            return $cached;
        }

        $src = match ($info[2]) {
            IMAGETYPE_JPEG => @imagecreatefromjpeg($full),
            IMAGETYPE_PNG => @imagecreatefrompng($full),
            IMAGETYPE_WEBP => @imagecreatefromwebp($full),
            default => null,
        };

        if (!$src) {
            return $full;
        }

        $scale = min(1, $maxSize / max($info[0], $info[1]));
        $w = max(1, (int) round($info[0] * $scale));
        $h = max(1, (int) round($info[1] * $scale));

        $dst = imagecreatetruecolor($w, $h);
        // Keep PNG transparency as white for JPEG
        $white = imagecolorallocate($dst, 255, 255, 255);
        imagefill($dst, 0, 0, $white);
        imagecopyresampled($dst, $src, 0, 0, 0, 0, $w, $h, $info[0], $info[1]);

        $ok = imagejpeg($dst, $cached, 75);
        imagedestroy($src);
        imagedestroy($dst);

        return $ok ? $cached : $full;
    }
}
