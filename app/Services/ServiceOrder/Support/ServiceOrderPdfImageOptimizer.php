<?php

namespace App\Services\ServiceOrder\Support;

final class ServiceOrderPdfImageOptimizer
{
    public function resizeDataUri(?string $source, int $maxWidth, int $maxHeight): ?string
    {
        if ($source === null || ! preg_match('/^data:image\/[a-z0-9.+-]+;base64,(.*)$/is', $source, $matches)) {
            return $source;
        }

        $contents = base64_decode($matches[1], true);

        if ($contents === false || ! function_exists('imagecreatefromstring')) {
            return $source;
        }

        $dimensions = @getimagesizefromstring($contents);

        if (! $dimensions || ! in_array($dimensions['mime'], ['image/png', 'image/jpeg', 'image/gif', 'image/webp'], true)) {
            return $source;
        }

        $scale = min($maxWidth / $dimensions[0], $maxHeight / $dimensions[1], 1);

        if ($scale >= 1) {
            return $source;
        }

        $image = @imagecreatefromstring($contents);

        if ($image === false) {
            return $source;
        }

        $width = max(1, (int) floor($dimensions[0] * $scale));
        $height = max(1, (int) floor($dimensions[1] * $scale));
        $resized = imagecreatetruecolor($width, $height);

        try {
            imagealphablending($resized, false);
            imagesavealpha($resized, true);
            imagefill($resized, 0, 0, imagecolorallocatealpha($resized, 255, 255, 255, 127));
            imagecopyresampled($resized, $image, 0, 0, 0, 0, $width, $height, $dimensions[0], $dimensions[1]);

            ob_start();
            try {
                imagepng($resized);
                $optimized = ob_get_contents();
            } finally {
                ob_end_clean();
            }

            return 'data:image/png;base64,'.base64_encode($optimized);
        } finally {
            imagedestroy($image);
            imagedestroy($resized);
        }
    }
}
