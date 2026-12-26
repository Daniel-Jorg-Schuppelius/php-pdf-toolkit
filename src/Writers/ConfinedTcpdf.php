<?php
/*
 * Created on   : Sat Dec 26 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : ConfinedTcpdf.php
 * License      : AGPL-3.0-or-later
 * License Uri  : https://www.gnu.org/licenses/agpl-3.0.html
 */

declare(strict_types=1);

namespace PDFToolkit\Writers;

use TCPDF;

/**
 * TCPDF, das Bilder aus HTML und SVG nur aus genannten Ordnern liest; als
 * data:-URI eingebettete Bilder gehen immer.
 *
 * Von sich aus liest TCPDF jede Bilddatei unter dem Arbeitsverzeichnis (Fassung 7)
 * oder auf der ganzen Platte (Fassung 6). Die Sperre sitzt hier und nicht in
 * einem Filter über das HTML: Pfade stehen auch in Listenzeichen und in SVG
 * innerhalb einer data:-URI.
 *
 * @internal nur für {@see TcpdfWriter}
 */
final class ConfinedTcpdf extends TCPDF {
    private const array RASTER_TYPES = [IMAGETYPE_GIF, IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP, IMAGETYPE_BMP];

    /** Läuft gerade ein erlaubtes Image()? Dann sind weitere Aufrufe die Zwischendateien von TCPDF 6. */
    private bool $insideImage = false;

    /**
     * @param list<string> $imageRoots Aufgelöste Ordner, aus denen Bilder kommen dürfen
     * @param string|array<mixed> $format
     */
    public function __construct(private readonly array $imageRoots, string $orientation, string $unit, string|array $format) {
        parent::__construct($orientation, $unit, $format, true, 'UTF-8', false);
    }

    /**
     * TCPDF 7 fragt diese Liste für alles, was HTML, CSS und SVG nennen.
     *
     * @return array<int, string>
     */
    protected function fileMarkupAllowedPaths(): array {
        return $this->imageRoots;
    }

    /** TCPDF 6 lädt jedes Bild über die drei folgenden Methoden. */
    public function Image(mixed $file, mixed ...$arguments): mixed {
        if ($this->insideImage) {
            return parent::Image($file, ...$arguments);
        }
        if (!$this->isAllowed($file)) {
            return false;
        }
        if (is_string($file) && $file[0] === '@' && !self::isRasterImage(substr($file, 1))) {
            // TCPDF 6 gäbe den Inhalt an Imagick, das Verweise auf lokale Dateien darin auflöst
            return stripos($file, '<svg') === false ? false : $this->ImageSVG($file, ...array_slice($arguments, 0, 4));
        }

        $this->insideImage = true;
        try {
            return parent::Image($file, ...$arguments);
        } finally {
            $this->insideImage = false;
        }
    }

    public function ImageSVG(mixed $file, mixed ...$arguments): mixed {
        return $this->isAllowed($file) ? parent::ImageSVG($file, ...$arguments) : false;
    }

    public function ImageEps(mixed $file, mixed ...$arguments): mixed {
        return $this->isAllowed($file) ? parent::ImageEps($file, ...$arguments) : false;
    }

    private static function isRasterImage(string $data): bool {
        $info = @getimagesizefromstring($data);

        return $info !== false && in_array($info[2], self::RASTER_TYPES, true);
    }

    private function isAllowed(mixed $file): bool {
        if (!is_string($file) || $file === '') {
            return false;
        }
        if ($file[0] === '@') {
            return true;
        }

        $path = realpath($file);
        if ($path === false) {
            return false;
        }
        foreach ($this->imageRoots as $root) {
            if (str_starts_with($path, rtrim($root, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR)) {
                return true;
            }
        }

        return false;
    }
}
