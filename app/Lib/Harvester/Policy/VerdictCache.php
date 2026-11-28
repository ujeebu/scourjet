<?php
namespace App\Lib\Harvester\Policy;

/**
 * The content check's verdicts, kept by sha256(policy version + kind of text + normalised text) in
 * <dir>/verdicts/ (spec 4.4, step 6): the same text checked again under the same policy calls no model
 * (a retry of planning, a second search with the same request); a new policy version checks it again.
 * The kind is "person" for text a person wrote (P0b adds the machine's). One small JSON file per
 * verdict, mode 600. Failures are never cached.
 *
 * Hosted, a verdict is its workspace's ($scope in the key, ContentPolicy::scopeOf): a cached verdict costs nothing and
 * says it was cached, so one shared across accounts would tell an account that another had asked the same text. The
 * self-hosted edition's keys are the ones they always were.
 */
final class VerdictCache
{
    public function __construct(private readonly string $dir) {}

    public static function key(string $policyVersion, string $kind, string $normalisedText, string $scope = ''): string
    {
        return hash('sha256', ($scope !== '' ? 'workspace ' . $scope . "\n" : '') . $policyVersion . "\n" . $kind . "\n" . $normalisedText);
    }

    public function get(string $key): ?Verdict
    {
        $f = $this->file($key);
        if (!is_file($f)) { return null; }
        $a = json_decode((string) @file_get_contents($f), true);
        return is_array($a) ? Verdict::fromArray($a) : null;
    }

    public function put(string $key, Verdict $v): void
    {
        $dir = $this->dir . '/verdicts';
        if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) {
            error_log('SJ policy: the verdict cache directory could not be made: ' . $dir);
            return;
        }
        $f = $this->file($key);
        $tmp = $f . '.' . bin2hex(random_bytes(4)) . '.tmp';
        if (@file_put_contents($tmp, (string) json_encode($v->toArray(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) === false) { return; }
        @chmod($tmp, 0600);
        @rename($tmp, $f);
    }

    private function file(string $key): string
    {
        return $this->dir . '/verdicts/' . preg_replace('/[^a-f0-9]/', '', $key) . '.json';
    }
}
