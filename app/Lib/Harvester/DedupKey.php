<?php
namespace App\Lib\Harvester;

final class DedupKey
{
    /**
     * @param array<string,mixed> $data
     * @param list<string> $spec ordered key candidates; "a+b" means concat fields a and b
     */
    public static function for(array $data, array $spec): string
    {
        foreach ($spec as $candidate) {
            $parts = explode('+', $candidate);
            $values = [];
            foreach ($parts as $field) {
                $v = $data[$field] ?? null;
                if ($v === null || $v === '') {
                    $values = [];
                    break;
                }
                $values[] = self::norm((string) $v);
            }
            if ($values !== []) {
                return $candidate . ':' . implode('|', $values);
            }
        }
        return 'raw:' . md5(json_encode($data));
    }

    private static function norm(string $s): string
    {
        $s = mb_strtolower(trim($s));
        return preg_replace('/\s+/', ' ', $s);
    }
}
