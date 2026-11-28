<?php
namespace App\Lib\Harvester\Llm;

/**
 * An AI call that reached the model while nothing counted it: no meter of its own, no pass meter
 * set (ActiveLlmMeter) and no spend probe open (SpendProbe). Its cost would be billed to nobody and
 * counted in no budget, so every such call is written to the error log ("SJ AI call metered
 * nowhere") with its role, model, dollars and the class that asked, and kept here for the tests
 * that prove every call in app/ is metered (MeteredAiCallsTest).
 */
final class Unmetered
{
    /** @var list<array{role: string, model: string, usd: float, caller: string}> */
    private static array $seen = [];

    public static function note(string $role, string $model, float $usd, string $caller): void
    {
        self::$seen[] = ['role' => $role, 'model' => $model, 'usd' => $usd, 'caller' => $caller];
        error_log(sprintf('SJ AI call metered nowhere: %s (%s), $%.6f, asked by %s', $role, $model, $usd, $caller !== '' ? $caller : 'an unknown caller'));
    }

    /** The calls seen since forget(). @return list<array{role: string, model: string, usd: float, caller: string}> */
    public static function seen(): array { return self::$seen; }

    public static function forget(): void { self::$seen = []; }
}
