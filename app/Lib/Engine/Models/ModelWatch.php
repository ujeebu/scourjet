<?php

declare(strict_types=1);

namespace App\Lib\Engine\Models;

use App\Lib\Clock;
use App\Lib\Engine\Price\PriceBook;

/**
 * The daily look at which AI models exist and what the price file covers. It detects and records;
 * it never switches a route (route evals and switching come with the tuning step).
 */
final class ModelWatch
{
    private const SOURCE = 'models-api';
    private const SEED_REASON = 'seeded from prices.json';

    /** @param callable():list<string> $fetchModels the model ids the provider offers now */
    public function __construct(
        private readonly \PDO $db,
        private readonly PriceBook $prices,
        private $fetchModels,
    ) {
    }

    /**
     * Compare the offered models with the last snapshot. The first run stores a snapshot and reports no change.
     * unpriced lists the offered models the price file lacks that are new since the last look; unpriced_total counts all of them.
     * A new snapshot is stored only when something was added or removed ($dry: nothing is written).
     *
     * @return array{new: list<string>, gone: list<string>, unpriced: list<string>, unpriced_total: int, price_file_age_days: int, changed: bool, first?: true}
     */
    public function check(bool $dry = false): array
    {
        $ids = array_values(array_unique(array_map('strval', ($this->fetchModels)())));
        $last = $this->lastSnapshot();
        $new = $last === null ? [] : array_values(array_diff($ids, $last));
        $gone = $last === null ? [] : array_values(array_diff($last, $ids));
        $priced = array_keys($this->prices->models());
        $unpricedAll = array_values(array_filter($ids, fn (string $id): bool => !$this->isPriced($id, $priced)));
        // only what appeared since the last look (everything on the first run), so a daily run does not repeat itself
        $unpriced = $last === null ? $unpricedAll : array_values(array_intersect($unpricedAll, $new));
        $asOf = (new \DateTimeImmutable($this->prices->asOf() . ' 00:00:00', new \DateTimeZone('UTC')))->getTimestamp();
        $age = max(0, intdiv(Clock::now() - $asOf, 86400));

        $out = [
            'new' => $new,
            'gone' => $gone,
            'unpriced' => $unpriced,
            'unpriced_total' => count($unpricedAll),
            'price_file_age_days' => $age,
            'changed' => $new !== [] || $gone !== [],
        ];
        if ($last === null) {
            $out['first'] = true;
        }
        if (!$dry && ($last === null || $out['changed'])) {
            $this->db->prepare('INSERT INTO price_snapshots (taken_at, source, body) VALUES (?, ?, ?)')
                ->execute([Clock::now(), self::SOURCE, json_encode(['models' => $ids], JSON_UNESCAPED_SLASHES)]);
        }
        return $out;
    }

    /** @return array<string, string> route => model; seeded from the price file's default routes when the table is empty */
    public function routes(): array
    {
        if ((int) $this->db->query('SELECT COUNT(*) FROM model_routes')->fetchColumn() === 0) {
            $ins = $this->db->prepare('INSERT INTO model_routes (route, model, since, reason) VALUES (?, ?, ?, ?)');
            foreach ($this->prices->defaultRoutes() as $route => $model) {
                $ins->execute([$route, $model, Clock::now(), self::SEED_REASON]);
            }
        }
        $routes = [];
        foreach ($this->db->query('SELECT route, model FROM model_routes ORDER BY since, route') as $row) {
            $routes[(string) $row['route']] = (string) $row['model'];
        }
        return $routes;
    }

    /** @return list<string>|null the ids of the newest snapshot, null when there is none */
    private function lastSnapshot(): ?array
    {
        $body = $this->db->query('SELECT body FROM price_snapshots ORDER BY id DESC LIMIT 1')->fetchColumn();
        if ($body === false) {
            return null;
        }
        $models = json_decode((string) $body, true)['models'] ?? [];
        return array_values(array_map('strval', (array) $models));
    }

    /** A dated alias (base id plus -YYYYMMDD) counts as priced when its base id is. @param list<string> $priced */
    private function isPriced(string $id, array $priced): bool
    {
        return in_array($id, $priced, true) || in_array(preg_replace('/-\d{8}$/', '', $id), $priced, true);
    }
}
