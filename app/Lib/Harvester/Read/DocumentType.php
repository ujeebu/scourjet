<?php
namespace App\Lib\Harvester\Read;

/**
 * The document type of a link the engine could not read: pdf, doc (Word), ppt (PowerPoint), xls
 * (spreadsheet), image, video or other (another file), from its content type when known, else its
 * URL's extension; null for a web page (no file extension, or a page's own).
 */
final class DocumentType
{
    private const EXTENSIONS = [
        'pdf' => ['pdf'],
        'doc' => ['doc', 'docx', 'odt', 'rtf'],
        'ppt' => ['ppt', 'pptx', 'odp', 'key'],
        'xls' => ['xls', 'xlsx', 'ods', 'csv'],
        'image' => ['jpg', 'jpeg', 'png', 'gif', 'webp', 'svg', 'bmp', 'tif', 'tiff', 'avif', 'heic'],
        'video' => ['mp4', 'mov', 'avi', 'webm', 'mkv', 'm4v', 'wmv', 'flv'],
        'other' => ['zip', 'rar', '7z', 'gz', 'tar', 'epub', 'txt', 'xml', 'json', 'mp3', 'wav', 'ogg', 'exe', 'dmg', 'apk', 'ics'],
    ];

    /** What one of each type is called in a sentence: [singular, plural]. */
    public const NAMES = ['pdf' => ['PDF', 'PDFs'], 'doc' => ['Word file', 'Word files'], 'ppt' => ['slide deck', 'slide decks'],
        'xls' => ['spreadsheet', 'spreadsheets'], 'image' => ['image', 'images'], 'video' => ['video', 'videos'], 'other' => ['other file', 'other files']];

    public static function of(string $url, ?string $contentType = null): ?string
    {
        $ct = strtolower(trim((string) strtok((string) $contentType, ';')));
        if ($ct !== '') {
            $byType = match (true) {
                $ct === 'application/pdf' => 'pdf',
                str_contains($ct, 'msword') || str_contains($ct, 'wordprocessingml') || str_contains($ct, 'opendocument.text') => 'doc',
                str_contains($ct, 'powerpoint') || str_contains($ct, 'presentationml') => 'ppt',
                str_contains($ct, 'excel') || str_contains($ct, 'spreadsheetml') || $ct === 'text/csv' => 'xls',
                str_starts_with($ct, 'image/') => 'image',
                str_starts_with($ct, 'video/') => 'video',
                str_starts_with($ct, 'text/html') || str_contains($ct, 'xhtml') => null,
                default => 'other',
            };
            if ($byType !== null || str_starts_with($ct, 'text/html')) { return $byType; }
        }
        $path = rawurldecode((string) parse_url($url, PHP_URL_PATH));
        if (!preg_match('/\.([a-z0-9]{2,5})$/i', $path, $m)) { return null; }
        $ext = strtolower($m[1]);
        foreach (self::EXTENSIONS as $type => $exts) {
            if (in_array($ext, $exts, true)) { return $type; }
        }
        return null;
    }
}
