<?php
namespace App\Test\Eval\Replay;

use App\Lib\Harvester\Domain\{Dataset, PlanVersion};
use App\Lib\Harvester\HarvesterConfig;
use App\Lib\Harvester\Http\{HttpTransport, RetryingTransport};
use App\Lib\Harvester\JobConfig;
use App\Lib\Harvester\Read\PageCache;
use App\Lib\Harvester\Repository\SteeringProfileRepository;
use App\Lib\Harvester\Service\Engine\OrchestratorRunner;
use App\Lib\Harvester\Service\EngineRunExecutor;
use App\Lib\Harvester\Store\RowSink;
use Taphra\Ai\AI;
use Taphra\Ai\ProviderInterface;

/**
 * The production pass wiring (EngineRunExecutor) with its two ways out replaced: the HTTP
 * transport is the ReplayTransport (search answers from the run's records, every other call
 * refused; no retries, no pacing, no waiting), and every LLM the wiring configured is the
 * replay's provider: the OracleAiProvider (run 3, recorded before LLM answers were), or a
 * RefusingAiProvider when the answers come from the run's LLM recording (TaphraLlm answers from
 * it before reaching any provider). Everything in between is the real engine.
 */
final class ReplayExecutor extends EngineRunExecutor
{
    public function __construct(
        private readonly HttpTransport $transport,
        private readonly ProviderInterface $llm,
        ?HarvesterConfig $global = null,
        ?SteeringProfileRepository $steering = null,
        ?callable $beforeFirstPass = null,
        /** The battery replay's latency fake: the pass transport paces on its clock as a live pass does (its account spacing, slots, a site's spacing). */
        private readonly ?\App\Test\Eval\Battery\Replay\LatencyFake $latency = null,
    ) {
        parent::__construct($global, $steering);
        $this->beforeFirstPass = $beforeFirstPass;
    }

    /** @var callable(Dataset): void|null what to set up before the first pass reads anything (a recorded start state) */
    private $beforeFirstPass;

    public function execute(Dataset $d, PlanVersion $plan, callable $onEvent, callable $onRow): array
    {
        if ($this->beforeFirstPass !== null) {
            $setUp = $this->beforeFirstPass;
            $this->beforeFirstPass = null;
            $setUp($d);
        }
        return parent::execute($d, $plan, $onEvent, $onRow);
    }

    /** @var list<PageCache> the saved pages each pass read through (what they served: PageCache::served) */
    public array $caches = [];

    public function usePageCache(?PageCache $cache): void
    {
        parent::usePageCache($cache);
        if ($cache !== null) { $this->caches[] = $cache; }
    }

    protected function passTransport(HarvesterConfig $global): RetryingTransport
    {
        if ($this->latency !== null) {
            // As TransportFactory::forPass wires a live pass, on the fake's clock and sleep: every wait moves that clock.
            return new RetryingTransport($this->transport, $this->latency->sleeper(), 3, 0.25, $this->latency->clock(), $this->latency->pacer(), (float) $global->http()['rate_limit_cooldown']);
        }
        return new RetryingTransport($this->transport, static function (float $s): void {}, 0, 0.0, null, null, 0.0);
    }

    protected function buildOrchestrator(JobConfig $config, string $jobId, RowSink $sink, callable $onEvent): OrchestratorRunner
    {
        $orchestrator = parent::buildOrchestrator($config, $jobId, $sink, $onEvent);
        self::onlyOracle($this->llm);
        return $orchestrator;
    }

    /**
     * Every AI provider name resolves to $llm (the wiring just configured the real ones). The Anthropic client keeps the
     * model a pass configures it with (Llm\Models::fast()), so a call's request and its worst cost are sized for that
     * model as in a pass (a replay asks its recording's models: LlmReplay::recordedModel); an unknown stand-in name was
     * priced at the dearest rates a model of no known family gets.
     */
    public static function onlyOracle(ProviderInterface $llm): void
    {
        AI::configure(['default_provider' => 'anthropic', 'providers' => [
            'anthropic' => ['api_key' => '', 'model' => \App\Lib\Harvester\Llm\Models::fast()], 'openai' => ['api_key' => '', 'model' => 'replay'], 'ollama' => ['base_url' => 'http://127.0.0.1:9', 'model' => 'replay'],
        ]]);
        (new \ReflectionProperty(AI::class, 'instances'))->setValue(null, ['anthropic' => $llm, 'openai' => $llm, 'ollama' => $llm]);
    }
}
