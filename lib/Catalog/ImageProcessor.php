<?php

namespace Catalog;

/**
 * Конвертация загрузок в WebP и генерация большого / -sm кадра.
 * Кадр — квадрат: фото вписывается целиком (масштаб по длинной стороне, пропорции сохраняются, по центру),
 * пустые поля по краям прозрачные. Ничего не обрезается. Прозрачность исходника (PNG/WebP) сохраняется.
 * Предпочитает GD; иначе ImageMagick CLI (magick/convert).
 */
final class ImageProcessor
{
    /**
     * @return array{driver: string, webp: bool}|null null — обработчик недоступен
     */
    public static function capabilities(): ?array
    {
        if (extension_loaded('gd') && function_exists('imagewebp')) {
            $info = function_exists('gd_info') ? gd_info() : [];
            if (!empty($info['WebP Support'])) {
                return ['driver' => 'gd', 'webp' => true];
            }
        }

        $bin = self::magickBinary();
        if ($bin !== null) {
            return ['driver' => 'imagemagick', 'webp' => true, 'binary' => $bin];
        }

        return null;
    }

    public static function unavailableMessage(): string
    {
        return 'Нет обработчика изображений: нужен PHP GD с WebP или ImageMagick (magick/convert) в PATH.';
    }

    /**
     * Создаёт {base}.webp и {base}-sm.webp. $sourcePath — временный загруженный файл.
     *
     * @param array{large: int, small: int, quality: int} $sizes
     * @return array{large: string, small: string} абсолютные пути
     */
    public static function convertToWebpPair(string $sourcePath, string $destDir, string $baseName, array $sizes): array
    {
        $caps = self::capabilities();
        if ($caps === null) {
            throw new \RuntimeException(self::unavailableMessage());
        }

        if (!is_dir($destDir) && !mkdir($destDir, 0775, true) && !is_dir($destDir)) {
            throw new \RuntimeException('Не удалось создать каталог media');
        }

        $largePath = $destDir . '/' . $baseName . '.webp';
        $smallPath = $destDir . '/' . $baseName . '-sm.webp';

        if ($caps['driver'] === 'gd') {
            self::gdFitSquareWebp($sourcePath, $largePath, $sizes['large'], $sizes['quality']);
            self::gdFitSquareWebp($sourcePath, $smallPath, $sizes['small'], $sizes['quality']);
        } else {
            self::magickFitSquareWebp($caps['binary'], $sourcePath, $largePath, $sizes['large'], $sizes['quality']);
            self::magickFitSquareWebp($caps['binary'], $sourcePath, $smallPath, $sizes['small'], $sizes['quality']);
        }

        return ['large' => $largePath, 'small' => $smallPath];
    }

    private static function magickBinary(): ?string
    {
        foreach (['magick', 'convert'] as $bin) {
            $path = self::which($bin);
            if ($path !== null) {
                return $path;
            }
        }

        return null;
    }

    private static function which(string $bin): ?string
    {
        $out = [];
        $code = 0;
        exec('command -v ' . escapeshellarg($bin) . ' 2>/dev/null', $out, $code);
        if ($code === 0 && isset($out[0]) && is_executable($out[0])) {
            return $out[0];
        }

        return null;
    }

    /**
     * Размер вписанного фото и его смещение в квадрате $size×$size (по центру).
     * Масштаб — по длинной стороне; маленькие фото увеличиваются, как и раньше.
     *
     * @return array{w: int, h: int, x: int, y: int}
     */
    private static function fitBox(int $sw, int $sh, int $size): array
    {
        $scale = $size / max($sw, $sh);
        $w = max(1, min($size, (int) round($sw * $scale)));
        $h = max(1, min($size, (int) round($sh * $scale)));

        return ['w' => $w, 'h' => $h, 'x' => intdiv($size - $w, 2), 'y' => intdiv($size - $h, 2)];
    }

    /** Квадрат $size×$size: фото целиком по центру, поля по краям прозрачные. */
    private static function gdFitSquareWebp(string $source, string $dest, int $size, int $quality): void
    {
        $raw = @file_get_contents($source);
        if ($raw === false) {
            throw new \RuntimeException('Не удалось прочитать загруженный файл');
        }
        $src = @imagecreatefromstring($raw);
        if ($src === false) {
            throw new \RuntimeException('Файл не является изображением');
        }
        if (!imageistruecolor($src)) {
            imagepalettetotruecolor($src);
        }
        // исходник читается «как есть»: его прозрачность при копировании заменяет прозрачный фон
        imagealphablending($src, false);
        imagesavealpha($src, true);

        $sw = imagesx($src);
        $sh = imagesy($src);
        if ($sw < 1 || $sh < 1) {
            throw new \RuntimeException('Пустое изображение');
        }

        $dst = imagecreatetruecolor($size, $size);
        if ($dst === false) {
            throw new \RuntimeException('Не удалось создать изображение');
        }
        imagealphablending($dst, false);
        imagesavealpha($dst, true);
        $transparent = imagecolorallocatealpha($dst, 0, 0, 0, 127);
        imagefilledrectangle($dst, 0, 0, $size - 1, $size - 1, $transparent);

        $box = self::fitBox($sw, $sh, $size);
        imagecopyresampled($dst, $src, $box['x'], $box['y'], 0, 0, $box['w'], $box['h'], $sw, $sh);
        if (!imagewebp($dst, $dest, $quality)) {
            throw new \RuntimeException('Не удалось записать WebP');
        }
    }

    /** Квадрат $size×$size: фото целиком по центру, поля по краям прозрачные (-background none). */
    private static function magickFitSquareWebp(string $binary, string $source, string $dest, int $size, int $quality): void
    {
        $geom = $size . 'x' . $size;
        // -resize WxH без «^» — вписать целиком (по длинной стороне); -extent — прозрачные поля вокруг, по центру
        $cmd = sprintf(
            '%s %s -auto-orient -resize %s -background none -gravity center -extent %s -quality %d %s',
            escapeshellcmd($binary),
            escapeshellarg($source),
            escapeshellarg($geom),
            escapeshellarg($geom),
            $quality,
            escapeshellarg($dest)
        );
        $out = [];
        $code = 0;
        exec($cmd . ' 2>&1', $out, $code);
        if ($code !== 0 || !is_file($dest)) {
            throw new \RuntimeException('ImageMagick: ' . implode(' ', $out));
        }
    }
}
