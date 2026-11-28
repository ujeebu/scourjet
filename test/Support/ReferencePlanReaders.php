<?php
namespace App\Test\Support;

/**
 * The files under $dirs that read the price file's reference plan (PriceBook::personPaysCredits, hostedMargin or
 * pricePerCredit): that plan prices the benchmarks only, never a customer, who pays their own plan's price per credit
 * (Harvester\Money\CreditRate). The core's test scans the core's folders, the overlay's test its own.
 */
final class ReferencePlanReaders
{
    /** @param list<string> $dirs folders under $root @return list<string> the files that read it, relative to $root */
    public static function in(string $root, array $dirs): array
    {
        $found = [];
        foreach ($dirs as $dir) {
            if (!is_dir($root . '/' . $dir)) { continue; }
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root . '/' . $dir, \FilesystemIterator::SKIP_DOTS)) as $f) {
                if ($f->getExtension() !== 'php' || str_ends_with($f->getPathname(), '/Engine/Price/PriceBook.php')) { continue; }
                $src = (string) file_get_contents($f->getPathname());
                if (preg_match('/->\s*(personPaysCredits|hostedMargin)\s*\(|PriceBook::[^;]*->\s*pricePerCredit\s*\(/', $src) === 1) {
                    $found[] = substr($f->getPathname(), strlen($root) + 1);
                }
            }
        }
        return $found;
    }
}
