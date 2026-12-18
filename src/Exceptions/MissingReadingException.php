<?php
/*
 * Created on   : Fri Dec 18 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : MissingReadingException.php
 * License      : AGPL-3.0-or-later
 * License Uri  : https://www.gnu.org/licenses/agpl-3.0.html
 */

declare(strict_types=1);

namespace PDFToolkit\Exceptions;

use RuntimeException;

/**
 * Ein aus Lesungen gebauter {@see \PDFToolkit\Helper\PDFTextProvider} wurde
 * nach einer Lesung gefragt, die nicht mitgeschnitten ist. Er liest die Datei
 * nie selbst: eine fehlende Lesung ist eine Lücke im Mitschnitt, keine leere
 * Extraktion.
 */
final class MissingReadingException extends RuntimeException {
    public function __construct(public readonly string $reading, string $pdfPath) {
        parent::__construct("Lesung '{$reading}' fehlt im Mitschnitt: {$pdfPath}");
    }
}
