<?php

namespace App\Lib\I18n;

/**
 * A language's typography, applied to its catalog's text when it is shown, so a translation is written with plain spaces:
 * French puts a no-break space before a colon and inside « », a narrow no-break space before ; ? and !, and a no-break
 * hyphen in "e-mail". Values put into a message (a name, an address) are never touched: this runs on the message before
 * it is formatted.
 */
final class Typography
{
    public static function apply(string $message, string $lang): string
    {
        if ($lang !== 'fr') { return $message; }
        return strtr($message, [
            ' :' => "\u{00A0}:",
            ' ;' => "\u{202F};",
            ' ?' => "\u{202F}?",
            ' !' => "\u{202F}!",
            '« ' => "«\u{00A0}",
            ' »' => "\u{00A0}»",
            'e-mail' => "e\u{2011}mail",   // a no-break hyphen: "e-" never ends a line
            'E-mail' => "E\u{2011}mail",
        ]);
    }
}
