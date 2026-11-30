<?php
namespace Taphra\Ai\Wire;

/**
 * What an Anthropic model accepts, read from its model id.
 *
 * Model ids look like claude-opus-5-5, claude-sonnet-4-5-20250929, claude-3-5-haiku-20241022,
 * with an optional platform prefix (anthropic., us.anthropic.) or suffix (@20250514).
 * An id that is not an Anthropic model id is treated as accepting everything, so requests to proxies or
 * compatible servers are sent as the caller wrote them.
 */
final class AnthropicModels
{
    /** Families whose models never accept sampling settings. */
    private const NO_SAMPLING_FAMILIES = ['fable', 'mythos'];

    /**
     * True when the model accepts temperature, top_p and top_k. Anthropic models from Opus 4.7 on
     * models reject them with a 400, as do Fable and Mythos models.
     */
    public static function acceptsSampling(string $model): bool
    {
        $v = self::version($model);
        if ($v === null) {
            return true;
        }
        if (in_array($v['family'], self::NO_SAMPLING_FAMILIES, true)) {
            return false;
        }
        return $v['major'] < 4 || ($v['major'] === 4 && $v['minor'] <= 6);
    }

    /**
     * True when the model takes output_config.format for structured answers. Anthropic 3.x and
     * 4.0 models do not: they get the schema as a forced tool instead.
     */
    public static function supportsOutputFormat(string $model): bool
    {
        $v = self::version($model);
        if ($v === null) {
            return true;
        }
        return $v['major'] > 4 || ($v['major'] === 4 && $v['minor'] >= 1);
    }

    /**
     * @return array{family: string, major: int, minor: int}|null
     */
    public static function version(string $model): ?array
    {
        $id = strtolower(trim($model));
        $id = (string) preg_replace('/^(?:[a-z]{2,4}\.)?anthropic\./', '', $id);

        // claude-opus-4-5, claude-sonnet-4-20250514, claude-fable-5
        if (preg_match('/^claude-([a-z]+)-(\d+)(?:-(\d{1,2}))?(?=$|[-@:])/', $id, $m) === 1) {
            return ['family' => $m[1], 'major' => (int) $m[2], 'minor' => (int) ($m[3] ?? 0)];
        }
        // claude-3-5-sonnet-20241022, claude-3-haiku-20240307
        if (preg_match('/^claude-(\d+)(?:-(\d{1,2}))?-([a-z]+)(?=$|[-@:])/', $id, $m) === 1) {
            return ['family' => $m[3], 'major' => (int) $m[1], 'minor' => (int) ($m[2] ?? 0)];
        }
        return null;
    }
}
