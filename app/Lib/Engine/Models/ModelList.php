<?php

declare(strict_types=1);

namespace App\Lib\Engine\Models;

/** Reads the provider's whole model list, page by page; never returns a truncated one. */
final class ModelList
{
    public const MAX_PAGES = 20;

    /**
     * @param callable(?string):array $page fn(?string $afterId): one decoded page ({data: [{id}], has_more, last_id})
     * @return list<string>
     */
    public static function collect(callable $page, int $maxPages = self::MAX_PAGES): array
    {
        $ids = [];
        $after = null;
        for ($n = 0; $n < $maxPages; $n++) {
            $p = $page($after);
            foreach ((array) ($p['data'] ?? []) as $row) {
                $id = is_array($row) ? trim((string) ($row['id'] ?? '')) : '';
                if ($id !== '') {
                    $ids[] = $id;
                }
            }
            if (empty($p['has_more'])) {
                if ($ids === []) {
                    throw new \RuntimeException('the models list was empty');
                }
                return array_values(array_unique($ids));
            }
            $after = trim((string) ($p['last_id'] ?? ''));
            if ($after === '') {
                throw new \RuntimeException('the models list says there is more but gives no cursor');
            }
        }
        throw new \RuntimeException("the models list is longer than $maxPages pages");
    }
}
