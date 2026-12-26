<?php
/*
 * Created on   : Sat Dec 26 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : AttachmentFailure.php
 * License      : AGPL-3.0-or-later
 * License Uri  : https://www.gnu.org/licenses/agpl-3.0.html
 */

declare(strict_types=1);

namespace PDFToolkit\Enums;

/**
 * Warum sich eine eingebettete Datei nicht entnehmen ließ. Die Helfer liefern
 * den Grund über einen optionalen Referenzparameter ($failure).
 */
enum AttachmentFailure: string {
    /** Das Werkzeug fehlt, die PDF ist nicht lesbar oder den Anhang gibt es nicht */
    case Unreadable = 'unreadable';

    /** Der Anhang ist entpackt größer als {@see \PDFToolkit\Helper\AttachmentLimit} zulässt */
    case TooLarge = 'too-large';

    public function description(): string {
        return match ($this) {
            self::Unreadable => 'Die eingebettete Datei ließ sich nicht lesen.',
            self::TooLarge => 'Die eingebettete Datei ist entpackt zu groß.',
        };
    }
}
