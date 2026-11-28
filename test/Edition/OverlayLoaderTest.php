<?php
namespace App\Test\Edition;

use App\Lib\Account\Edition;
use App\Lib\Edition\{Extensions, OverlayLoader, Registry};
use App\Lib\Edition\SelfHosted\{LocalAccounts, LocalKnowledge, NoBilling, NoOperations, NoPages, OwnKeys};
use App\Lib\Production\StartupCheck;
use App\Test\Support\TestDir;
use PHPUnit\Framework\TestCase;

/**
 * The seam between the open core and an overlay (docs/editions.md): without one the core runs whole on its self-hosted
 * defaults and is never hosted, whatever it is told; with one, its composer.json names its entry class and settings, its
 * entry class fills every extension point, and those answer only while the edition is hosted. A fake overlay in a temp
 * folder stands for the hosted one, so this runs in the public tree too.
 */
final class OverlayLoaderTest extends TestCase
{
    private string $dir = '';

    protected function setUp(): void
    {
        putenv('SCOURJET_EDITION');
        Edition::setConfig(null);
    }

    protected function tearDown(): void
    {
        putenv('SCOURJET_EDITION');
        OverlayLoader::pretendAbsent(false);
        OverlayLoader::useDir(null);
        Edition::setConfig(null);
        if ($this->dir !== '') { TestDir::remove($this->dir, 'sj_overlay_'); }
    }

    public function test_without_an_overlay_the_core_is_self_hosted_on_its_defaults_whatever_it_is_told(): void
    {
        OverlayLoader::pretendAbsent(true);
        putenv('SCOURJET_EDITION=hosted');
        $this->assertFalse(OverlayLoader::present());
        $this->assertFalse(Edition::isHosted(), 'no overlay, no hosted edition');
        $this->assertSame([], Edition::config(), 'the hosted settings are the overlay\'s');
        $this->assertInstanceOf(LocalAccounts::class, Extensions::accounts());
        $this->assertInstanceOf(NoBilling::class, Extensions::billing());
        $this->assertInstanceOf(LocalKnowledge::class, Extensions::knowledge());
        $this->assertInstanceOf(OwnKeys::class, Extensions::keys());
        $this->assertInstanceOf(NoPages::class, Extensions::pages());
        $this->assertInstanceOf(NoOperations::class, Extensions::operations());
        $this->assertSame([], Extensions::jobs());
        $this->assertNull(Extensions::ofOverlay('billing'));
    }

    public function test_the_self_hosted_defaults_bill_nothing_refuse_nothing_and_add_nothing(): void
    {
        OverlayLoader::pretendAbsent(true);
        $keys = Extensions::keys();
        $this->assertSame(['serp' => ['ujeebu-prod', 'serper']], $keys->providerSelection(['serp' => ['ujeebu-prod', 'serper']]), 'the providers as configured');
        $this->assertSame(['A' => '1'], $keys->providerEnv('ws', ['A' => '1']), 'the keys the install was given');
        $this->assertSame(['in_flight' => ['search' => 4], 'scope' => ''], $keys->pacing('ws', ['search' => 4]));
        $this->assertSame(2.5, $keys->aiPassCap('ws', 2.5), 'the search\'s own cap');
        $this->assertNull($keys->workerKeyMissing('/nowhere', 'run', 'r1'));
        $this->assertFalse(Extensions::operations()->readinessRefuse('a test'));
        $this->assertSame(42, Extensions::billing()->withinPassEnd(static fn(): int => 42), 'no billing to wait on');
        $this->assertSame([], Extensions::pages()->routes());
        $this->assertFalse(Extensions::api()->handles('/v2/searches'));
        $this->assertSame(404, Extensions::api()->problem('not_found')->getStatusCode());
        $this->assertSame('', Extensions::policy()->accountOf());
        $this->assertNull(Extensions::accounts()->workspaceId(), 'the one default workspace');
    }

    public function test_a_hosted_production_without_the_overlay_refuses_to_start(): void
    {
        OverlayLoader::pretendAbsent(true);
        $p = StartupCheck::problems(['SCOURJET_MODE' => 'production', 'SCOURJET_EDITION' => 'hosted', 'SCOURJET_HASH_SALT' => str_repeat('k7', 20)]);
        $this->assertSame(['SCOURJET_EDITION says hosted, but this tree has no hosted overlay (hosted/).'], $p);
    }

    public function test_an_overlay_fills_every_point_and_answers_only_while_hosted(): void
    {
        OverlayLoader::useDir($this->fakeOverlay());
        $this->assertTrue(OverlayLoader::present());
        $this->assertFalse(Edition::isHosted(), 'its settings say self-hosted');
        $this->assertInstanceOf(NoBilling::class, Extensions::billing(), 'self-hosted: the defaults, the overlay not even loaded');
        $this->assertFalse(OverlayLoader::loaded());

        putenv('SCOURJET_EDITION=hosted');
        $this->assertTrue(Edition::isHosted());
        $this->assertSame('fake', Extensions::billing()->balanceUnreadMessage(), 'hosted: the overlay\'s');
        $this->assertTrue(OverlayLoader::loaded());
        $this->assertSame(['fake job'], array_map(static fn($j) => $j->name(), Extensions::jobs()));
        $this->assertSame('overlay settings', Edition::get('marker'), 'the settings file its composer.json names');
        $this->assertNotNull(Extensions::ofOverlay('billing'));

        putenv('SCOURJET_EDITION');
        $this->assertInstanceOf(NoBilling::class, Extensions::billing(), 'self-hosted again: the default');
    }

    public function test_an_overlay_that_leaves_a_point_out_fails_loudly(): void
    {
        OverlayLoader::useDir($this->fakeOverlay(['knowledge']));
        putenv('SCOURJET_EDITION=hosted');
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('registers no knowledge');
        Extensions::knowledge();
    }

    public function test_the_registry_takes_each_point_once(): void
    {
        $r = new Registry();
        $r->billing(new NoBilling());
        $this->expectException(\LogicException::class);
        $r->billing(new NoBilling());
    }

    /**
     * An overlay in a temp folder: composer.json naming its entry class (which registers the self-hosted defaults, a
     * billing whose unread-balance message is "fake", and one job) and its settings. @param list<string> $omit points it leaves out
     */
    private function fakeOverlay(array $omit = []): string
    {
        $this->dir = TestDir::make('sj_overlay_');
        $ns = 'SjFakeOverlay' . bin2hex(random_bytes(4));
        mkdir($this->dir . '/src', 0775, true);
        mkdir($this->dir . '/config', 0775, true);
        file_put_contents($this->dir . '/composer.json', json_encode([
            'name' => 'test/overlay',
            'autoload' => ['psr-4' => [$ns . '\\' => 'src/']],
            'extra' => ['scourjet' => ['overlay' => $ns . '\\Entry', 'settings' => 'config/settings.json']],
        ]));
        file_put_contents($this->dir . '/config/settings.json', json_encode(['edition' => 'self-hosted', 'marker' => 'overlay settings']));
        $points = array_values(array_diff(Registry::POINTS, $omit));
        $calls = '';
        $impls = ['accounts' => 'new \App\Lib\Edition\SelfHosted\LocalAccounts()', 'billing' => 'new FakeBilling()',
            'knowledge' => 'new \App\Lib\Edition\SelfHosted\LocalKnowledge()', 'keys' => 'new \App\Lib\Edition\SelfHosted\OwnKeys()',
            'pages' => 'new \App\Lib\Edition\SelfHosted\NoPages()', 'api' => 'new \App\Lib\Edition\SelfHosted\NoApi()',
            'policy' => 'new \App\Lib\Edition\SelfHosted\NoPolicyHooks()', 'operations' => 'new \App\Lib\Edition\SelfHosted\NoOperations()'];
        foreach ($points as $p) { $calls .= '        $r->' . $p . '(' . $impls[$p] . ");\n"; }
        file_put_contents($this->dir . '/src/Entry.php', "<?php\nnamespace $ns;\n"
            . "final class Entry implements \\App\\Lib\\Edition\\Overlay {\n    public function register(\\App\\Lib\\Edition\\Registry \$r): void {\n"
            . $calls . "        \$r->job(new FakeJob());\n    }\n}\n");
        file_put_contents($this->dir . '/src/FakeJob.php', "<?php\nnamespace $ns;\n"
            . "final class FakeJob implements \\App\\Lib\\Edition\\ScheduledJob {\n"
            . "    public function name(): string { return 'fake job'; }\n"
            . "    public function run(\\App\\Lib\\Harvester\\Service\\RunService \$svc, \\Closure \$say): void {}\n}\n");
        // A billing that answers as self-hosted except for one sentence, to tell it apart.
        file_put_contents($this->dir . '/src/FakeBilling.php', "<?php\nnamespace $ns;\n"
            . "final class FakeBilling implements \\App\\Lib\\Edition\\BillingLedger {\n"
            . "    private \\App\\Lib\\Edition\\SelfHosted\\NoBilling \$b;\n"
            . "    public function __construct() { \$this->b = new \\App\\Lib\\Edition\\SelfHosted\\NoBilling(); }\n"
            . "    public function __call(string \$m, array \$a): mixed { return \$this->b->\$m(...\$a); }\n"
            . self::delegations() . "}\n");
        return $this->dir;
    }

    /** FakeBilling's methods: each BillingLedger method passed to NoBilling, but balanceUnreadMessage. */
    private static function delegations(): string
    {
        $out = '';
        foreach ((new \ReflectionClass(\App\Lib\Edition\BillingLedger::class))->getMethods() as $m) {
            $params = [];
            $args = [];
            foreach ($m->getParameters() as $p) {
                $params[] = ($p->hasType() ? self::type($p->getType()) . ' ' : '') . '$' . $p->getName()
                    . ($p->isDefaultValueAvailable() ? ' = ' . var_export($p->getDefaultValue(), true) : '');
                $args[] = '$' . $p->getName();
            }
            $ret = $m->hasReturnType() ? ': ' . self::type($m->getReturnType()) : '';
            $body = $m->getName() === 'balanceUnreadMessage' ? "return 'fake';"
                : (($ret === ': void') ? '$this->b->' . $m->getName() . '(' . implode(', ', $args) . ');'
                    : 'return $this->b->' . $m->getName() . '(' . implode(', ', $args) . ');');
            $out .= '    public function ' . $m->getName() . '(' . implode(', ', $params) . ')' . $ret . ' { ' . $body . " }\n";
        }
        return $out;
    }

    private static function type(\ReflectionType $t): string
    {
        if ($t instanceof \ReflectionNamedType) {
            $n = $t->isBuiltin() ? $t->getName() : '\\' . $t->getName();
            return ($t->allowsNull() && $t->getName() !== 'mixed' && $t->getName() !== 'null' ? '?' : '') . $n;
        }
        return (string) $t;
    }
}
