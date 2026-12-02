<?php
namespace App\Lib\Harvester\Service\Usage;

use App\Lib\Harvester\Domain\Run;

/**
 * What the self-hosted install's own search and page providers cost (Serper, ScrapingBee and the others: every one but
 * Ujeebu, whose credits the cost lines count), in dollars, as each finished run recorded it (its summary's `providers`: each
 * connection's calls and dollars at the rates ScourJet knows for it, EngineRunExecutor::providerUsage). Credits are Ujeebu's
 * unit alone: these are never turned into credits.
 */
final class ProviderSpend
{
    /**
     * Each connection's dollars and calls over $runs, the biggest first; with $month ("2026-12"), the runs started in that UTC
     * month only.
     *
     * @param iterable<Run> $runs
     * @return array<string, array{usd: float, requests: int}> connection id => its spend
     */
    public static function ofRuns(iterable $runs, ?string $month = null): array
    {
        $out = [];
        foreach ($runs as $r) {
            if ($month !== null && !str_starts_with((string) ($r->startedAt ?? ''), $month)) { continue; }
            foreach ((array) ($r->summary['providers'] ?? []) as $id => $p) {
                if (!is_array($p)) { continue; }
                $cur = $out[(string) $id] ?? ['usd' => 0.0, 'requests' => 0];
                $out[(string) $id] = ['usd' => $cur['usd'] + (float) ($p['usd'] ?? 0), 'requests' => $cur['requests'] + (int) ($p['requests'] ?? 0)];
            }
        }
        uasort($out, static fn(array $a, array $b): int => $b['usd'] <=> $a['usd']);
        return $out;
    }

    /** The dollars of $spend added up. @param array<string, array{usd: float, requests: int}> $spend */
    public static function total(array $spend): float
    {
        return array_sum(array_column($spend, 'usd'));
    }

    /**
     * Their dollars per UTC day over the last 14 days, oldest first, each run's on the day it started.
     *
     * @param iterable<Run> $runs
     * @return list<array{day: string, usd: float}>
     */
    public static function daily(iterable $runs, int $now): array
    {
        $byDay = [];
        foreach ($runs as $r) {
            $day = substr((string) ($r->startedAt ?? ''), 0, 10);
            if ($day === '') { continue; }
            $byDay[$day] = ($byDay[$day] ?? 0.0) + self::total(self::ofRuns([$r]));
        }
        $out = [];
        for ($i = 13; $i >= 0; $i--) {
            $d = gmdate('Y-m-d', $now - $i * 86400);
            $out[] = ['day' => $d, 'usd' => (float) ($byDay[$d] ?? 0.0)];
        }
        return $out;
    }

    /** A connection's name as the install has it (its label in Settings), else its provider's, else its id. */
    public static function label(string $id, ?\App\Lib\Settings\Routing $routing = null): string
    {
        $c = $routing?->connection($id);
        if ($c !== null) { return $c->label; }
        return \App\Lib\Settings\Adapters::exists($id) ? \App\Lib\Settings\Adapters::label($id) : ucfirst($id);
    }

    /** The provider a connection is of (its icon), '' when unknown. */
    public static function adapter(string $id, ?\App\Lib\Settings\Routing $routing = null): string
    {
        $c = $routing?->connection($id);
        if ($c !== null) { return $c->adapter; }
        return \App\Lib\Settings\Adapters::exists($id) ? $id : '';
    }
}
