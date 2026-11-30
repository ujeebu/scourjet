<?php
namespace App\Test\Support;

/**
 * The structural proof that every AI call of app/ is metered (MeteredAiCallsTest), over a set of PHP sources (the
 * tree as it is, or with a mutation applied):
 *
 * - A raw AI call is `$this->llm->extract(` or `->complete(` in a class that asks the AI, outside a metered span, in a
 *   class whose client is not built with a pass's meter (METERED_BY_CLIENT).
 * - A metered span is the argument list of `$this->act(` (an action: Service\AiActions) or of `passEndAi(` (a pass end,
 *   under the pass's meter and a probe), the argument list of a call to one of the named wrappers (WRAPPERS: `$this->m(` in
 *   the wrapper's own class, `$this->prop->m(` through the property's declared type), or the stretch from `SpendProbe::start(`
 *   to that probe's first `->stop()` after it. A closure kept in a variable and handed over in such an argument list is in
 *   the span too, unless the method also calls that variable itself.
 * - Each wrapper is held to its body (wrapperFaults()): its Closure parameter is called only inside a probe's stretch, or
 *   handed on as a whole argument to a method of its own class or to another wrapper that does the same. A wrapper that does
 *   not is a violation, and a call handed to it is not metered.
 * - A method reaches the AI unmetered (it is "AI-reaching") when it makes a raw AI call, or calls an AI-reaching method
 *   outside a metered span: `$this->m(`, `self::m(`, `static::m(`, or `$this->prop->m(` with the property's declared
 *   type (an interface: every class implementing it). Every caller is found, listed or not.
 * - A violation is an AI-reaching public method that is not one of the AI layer's own (AI_LAYER: the classes that ask the
 *   AI, and the few public methods whose every caller meters them, which the propagation then holds to it), nor an
 *   operator tool's (EXEMPT). A private one is caught through its callers.
 *
 * - A call through a local variable is followed when the method says its type: `$x = $this->prop;`, `$x = new X(`, or a
 *   typed parameter.
 * - A method that opens a spend probe and puts none of its reads to use (its dollars thrown away) is a violation too.
 *
 * What it cannot see: a call on a variable whose type the method does not state, or on a method's return value
 * (`$svc->steer(` after `$svc = RunServiceProvider::resolve()`, `$this->runs()->x(`): the facade's own methods are checked
 * instead, and the run through the web wiring (the dynamic test) and the error log's "metered nowhere" line cover the rest.
 */
final class MeteringProof
{
    /** Classes whose AI client is built with a pass's meter (MeteredAiCallsTest::CLIENTS 'meter'): metered at the source. */
    public const METERED_BY_CLIENT = ['LlmExtractor', 'RowJudge', 'CampaignEvaluator', 'SingleRecordExtractor', 'RevealDiscovery',
        'RecipeFieldMapper', 'RetrospectiveAnalyst', 'Reconsider'];

    /**
     * Calls of an AI-reaching method on an instance whose AI client is built with a pass's meter, though its class's other
     * instances are not (a KindCheck built for engine v2's judged samples, where the pass end's is metered by passEndAi):
     * "Caller::method -> Callee::method" => where the instance's client gets its meter. Each is checked to be built so
     * (MeteredAiCallsTest::CLIENTS 'meter').
     */
    public const METERED_CALLS = [
        'SourceSamples::judge -> KindCheck::check' => 'V2Pass::sampleClient builds its KindCheck\'s client on the pass\'s own LlmMeter, as Reconsider\'s',
    ];

    /** Public methods that reach the AI and are metered by every caller: the AI layer, Class::method or Class::* => why. */
    public const AI_LAYER = [
        'ConfigSynthesizer::*' => 'asks the AI; built for planning only (metered by its probe)',
        'Planner::*' => 'asks the AI; reached through the drafter',
        'FeedbackInterpreter::*' => 'asks the AI; every call is an action (AiActions)',
        'NoteSearches::*' => 'asks the AI; every call is an action (AiActions, kind notes: ReviewWorkflow::noteToSearches)',
        'ChangeInterpreter::*' => 'asks the AI; every call is handed by ChangeReader::read to a wrapper (PlanWorkflow::counted before the first pass, AiActions::run after it)',
        'SteerReader::*' => 'asks the AI; every call is handed by ChangeReader::readSteer to a wrapper (PlanWorkflow::counted before the first pass, AiActions::run after it)',
        'AnswerPrompt::*' => 'asks the AI; every call is handed by QuestionAnswers::answer to a wrapper (AiActions::run, kind answer)',
        'FeedbackProposer::*' => 'asks the AI; every call is an action',
        'CycleReviewer::*' => 'asks the AI; every call is an action',
        'KindCheck::*' => 'asks the AI; only at a pass end (passEndAi)',
        'AssignmentReader::*' => 'asks the AI; only by the Understander, which probes it',
        'PlannerPlanDrafter::draft' => 'the drafter port: called by PlanWorkflow::draftPlan only',
        'SourcePlanDrafter::draft' => 'the drafter port (engine v2): called by PlanWorkflow::draftPlan only, through EngineDrafter',
        'ConfigDatasetSynthesizer::synthesize' => 'the synthesizer port: called by planning, under its probe',
        'ConfigDatasetSynthesizer::synthesizeUnderstood' => 'the synthesizer port: called by planning, under its probe',
        'PlanWorkflow::draftPlan' => 'called by planning and by draftPlanCounted, each under a probe',
        'RelevanceCuts::apply' => 'the pass end cuts: called inside passEndAi',
        'LookJudge::judgeAgain' => 'a first look\'s rows judged again under a new plan: called only by planning (PlanWorkflow::planAndBegin), inside its probe, its dollars charged with the planning step',
        'PolicyClassifier::*' => 'asks the AI; called only by ContentPolicy::check, inside its spend probe',
    ];

    /**
     * The wrappers that meter the AI of the call they are handed (a Closure parameter), Class::method => how. Each one's body
     * is checked (wrapperFaults()), never trusted by its name alone.
     */
    public const WRAPPERS = [
        'PlanWorkflow::counted' => 'planning\'s AI before the first pass: its probe\'s dollars added to the search\'s planning',
        'AiActions::run' => 'a person\'s action outside a pass: its probe\'s dollars recorded as the action\'s own line and billed',
    ];

    /** Operator tools whose AI no account is billed for, Class or Class::method => why. */
    public const EXEMPT = [
        'HarvestInitCommand' => 'an operator CLI tool, billed to no account',
        'HarvestReviewCommand' => 'an operator CLI tool, billed to no account',
        'HarvestFeedbackCommand' => 'an operator CLI tool, billed to no account',
        'HarvestRunCommand' => 'an operator CLI tool, billed to no account',
        'HarvestCampaignCommand' => 'an operator CLI tool, billed to no account',
        'RunService::applyRelevance' => 'the offline relevance tool (bin/relevance-eval.php), billed to no account',
    ];

    /** @param array<string, string> $files path => source */
    public function __construct(private readonly array $files) {}

    /** The tree as it is: every PHP file under app/. @return array<string, string> */
    public static function tree(string $root): array
    {
        $out = [];
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root . '/app', \FilesystemIterator::SKIP_DOTS));
        foreach ($it as $f) {
            if (str_ends_with($f->getPathname(), '.php')) { $out[substr($f->getPathname(), strlen($root) + 1)] = (string) file_get_contents($f->getPathname()); }
        }
        ksort($out);
        return $out;
    }

    /** @var array<string, array{file: string, methods: array<string, array{0:int,1:int,2:string}>, props: array<string, list<string>>, implements: list<string>}> */
    private array $classes = [];

    /**
     * The violations: every AI-reaching public method outside the AI layer and the exemptions, with the path that reaches
     * the AI. @return array<string, string> Class::method => the call it reaches the AI by
     */
    public function violations(): array
    {
        $this->parse();
        $reach = $this->reaching();
        $out = $this->droppedProbes() + $this->wrapperFaults();
        foreach ($reach as $m => $why) {
            [$class, $method] = explode('::', $m);
            if ($this->classes[$class]['methods'][$method][2] !== 'public') { continue; }
            if (isset(self::EXEMPT[$class]) || isset(self::EXEMPT[$m]) || isset(self::AI_LAYER[$m]) || isset(self::AI_LAYER[$class . '::*'])) { continue; }
            $out[$m] = $why;
        }
        ksort($out);
        return $out;
    }

    /** Every AI-reaching method (Class::method => what it reaches the AI by). @return array<string, string> */
    public function reaching(): array
    {
        $this->parse();
        $reach = [];
        // Seeds: raw AI calls outside a metered span.
        foreach ($this->classes as $class => $c) {
            if (in_array($class, self::METERED_BY_CLIENT, true)) { continue; }
            $src = $this->files[$c['file']];
            if (!preg_match_all('/\$this->llm\??->(?:extract|complete)\(/', $src, $m, PREG_OFFSET_CAPTURE)) { continue; }
            foreach ($m[0] as [, $at]) {
                $method = $this->methodAt($class, $at);
                if ($method !== '' && !$this->metered($src, $class, $method, $at)) { $reach["$class::$method"] ??= 'a call of its AI client'; }
            }
        }
        // Propagation through every resolvable call (a call whose callee's client is built on the pass's meter carries none).
        $calls = $this->calls();
        do {
            $grew = false;
            foreach ($calls as [$caller, $callee, $metered]) {
                if ($metered || isset(self::METERED_CALLS[$caller . ' -> ' . $callee]) || !isset($reach[$callee]) || isset($reach[$caller])) { continue; }
                $reach[$caller] = 'calls ' . $callee;
                $grew = true;
            }
        } while ($grew);
        return $reach;
    }

    /** Every resolvable call: [caller Class::method, callee Class::method, inside a metered span]. @return list<array{0:string,1:string,2:bool}> */
    private function calls(): array
    {
        $out = [];
        foreach ($this->classes as $class => $c) {
            $src = $this->files[$c['file']];
            preg_match_all('/(\$this->(\w+)\??->|\$this->|self::|static::)(\w+)\(/', $src, $m, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
            foreach ($m as $hit) {
                $at = $hit[0][1];
                $caller = $this->methodAt($class, $at);
                if ($caller === '') { continue; }
                $name = $hit[3][0];
                $targets = [];
                if ($hit[2][1] >= 0 && $hit[2][0] !== '') {
                    foreach ($c['props'][$hit[2][0]] ?? [] as $type) {
                        foreach ($this->implementors($type) as $t) { if (isset($this->classes[$t]['methods'][$name])) { $targets[] = "$t::$name"; } }
                    }
                } elseif (isset($c['methods'][$name])) {
                    $targets[] = "$class::$name";
                }
                foreach (array_unique($targets) as $t) {
                    if ($t === "$class::$caller") { continue; }
                    $out[] = ["$class::$caller", $t, $this->metered($src, $class, $caller, $at)];
                }
            }
            // A call through a local variable whose type the method states: `$x = $this->prop;`, `$x = new X(`, or a typed parameter.
            preg_match_all('/\$(?!this\b)(\w+)\??->(\w+)\(/', $src, $lm, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
            foreach ($lm as $hit) {
                $at = $hit[0][1];
                $caller = $this->methodAt($class, $at);
                if ($caller === '') { continue; }
                $name = $hit[2][0];
                $targets = [];
                foreach ($this->localTypes($src, $class, $caller, $hit[1][0]) as $type) {
                    foreach ($this->implementors($type) as $t) { if (isset($this->classes[$t]['methods'][$name])) { $targets[] = "$t::$name"; } }
                }
                foreach (array_unique($targets) as $t) {
                    $out[] = ["$class::$caller", $t, $this->metered($src, $class, $caller, $at)];
                }
            }
        }
        return $out;
    }

    /** The types the method $class::$method gives its local variable $var (an assignment from a property or a `new`, a typed parameter). @return list<string> */
    private function localTypes(string $src, string $class, string $method, string $var): array
    {
        [$from, $to] = $this->classes[$class]['methods'][$method];
        $body = substr($src, $from, $to - $from);
        $types = [];
        if (preg_match_all('/\$' . $var . '\s*=\s*\$this->(\w+)\s*;/', $body, $m)) {
            foreach ($m[1] as $prop) { $types = [...$types, ...($this->classes[$class]['props'][$prop] ?? [])]; }
        }
        if (preg_match_all('/\$' . $var . '\s*=\s*\(?\s*new\s+\\\\?([\w\\\\]+)\s*\(/', $body, $m)) {
            foreach ($m[1] as $t) { $types[] = self::short($t); }
        }
        // A typed parameter of the method (or of a closure in it).
        if (preg_match_all('/[(,]\s*\??([\w\\\\]+)\s+\$' . $var . '\b/', $body, $m)) {
            foreach ($m[1] as $t) { $types[] = self::short($t); }
        }
        return array_values(array_unique($types));
    }

    /**
     * The methods that open a spend probe and throw its dollars away: no read of it (stop(), usd()) is put to use (assigned to a
     * variable used after, returned, passed on, or part of an expression). Such a probe counts the AI and bills it to no one.
     * @return array<string, string> Class::method => why
     */
    public function droppedProbes(): array
    {
        $this->parse();
        $out = [];
        foreach ($this->classes as $class => $c) {
            $src = $this->files[$c['file']];
            foreach ($c['methods'] as $method => [$from, $to]) {
                $body = substr($src, $from, $to - $from);
                if (!preg_match_all('/\$(\w+)\s*=\s*[\\\\\w]*SpendProbe::start\(/', $body, $starts)) { continue; }
                foreach (array_unique($starts[1]) as $p) {
                    if (!self::probeUsed($body, $p)) { $out["$class::$method"] = 'a probe whose dollars are thrown away ($' . $p . ')'; }
                }
            }
        }
        ksort($out);
        return $out;
    }

    /** True when some read of probe $p in $body ($p->stop() or $p->usd()) is put to use, or the probe is handed on to a call. */
    private static function probeUsed(string $body, string $p): bool
    {
        if (preg_match('/[(,]\s*\$' . $p . '\s*[,)]/', $body)) { return true; }   // handed on: its reader puts it to use
        preg_match_all('/\$' . $p . '->(?:stop|usd)\(\)/', $body, $m, PREG_OFFSET_CAPTURE);
        foreach ($m[0] as [$read, $at]) {
            $before = rtrim(substr($body, 0, $at));
            $after = ltrim(substr($body, $at + strlen($read)));
            // A bare statement: `$p->stop();` alone.
            if (str_starts_with($after, ';') && in_array(substr($before, -1), [';', '{', '}'], true)) { continue; }
            // Assigned to a variable: used only when the variable is read after it.
            if (preg_match('/\$(\w+)\s*=\s*$/', $before, $v) && str_starts_with($after, ';')) {
                $rest = substr($body, $at + strlen($read));
                if (preg_match('/\$' . $v[1] . '\b(?!\s*=[^=>])/', $rest)) { return true; }
                continue;
            }
            return true;   // part of an expression, an argument, a return, an array
        }
        return false;
    }

    /** The classes $type names: itself when it is a class, its implementors (and theirs) when it is an interface. @return list<string> */
    private function implementors(string $type): array
    {
        $out = isset($this->classes[$type]) ? [$type] : [];
        foreach ($this->classes as $class => $c) {
            if (in_array($type, $c['implements'], true)) { $out[] = $class; }
        }
        // An interface extending another (UnderstoodSynthesizer extends DatasetSynthesizer): its implementors count too.
        foreach ($this->interfaces[$type] ?? [] as $sub) { $out = [...$out, ...$this->implementors($sub)]; }
        return array_values(array_unique($out));
    }

    /** @var array<string, list<string>> interface => the interfaces extending it */
    private array $interfaces = [];

    /** True when offset $at of $class::$method lies in a metered span. */
    private function metered(string $src, string $class, string $method, int $at): bool
    {
        [$from, $to] = $this->classes[$class]['methods'][$method];
        $body = substr($src, $from, $to - $from);
        $rel = $at - $from;
        foreach (['$this->act(', 'passEndAi('] as $open) {
            $p = 0;
            while (($i = strpos($body, $open, $p)) !== false) {
                $start = $i + strlen($open);
                if (self::inArguments($body, $rel, $i, $start)) { return true; }
                $p = $start;
            }
        }
        // A call to a named wrapper that meters what it is handed (WRAPPERS, each held to its body).
        foreach ($this->wrapperCalls($class, $method, $body) as [$i, $start]) {
            if (self::inArguments($body, $rel, $i, $start)) { return true; }
        }
        $p = 0;
        while (($i = strpos($body, 'SpendProbe::start(', $p)) !== false) {
            $stop = strpos($body, '->stop()', $i);
            if ($rel > $i && $rel < ($stop === false ? strlen($body) : $stop)) { return true; }
            $p = $i + 1;
        }
        return false;
    }

    /**
     * True when offset $rel of $body lies in the argument list opened at $start (the call starting at $i), or in a closure kept in
     * a variable and handed over in it ($collect = function () {...}; passEndAi(.., $collect)) that the method never calls itself.
     */
    private static function inArguments(string $body, int $rel, int $i, int $start): bool
    {
        $end = self::closing($body, $start);
        if ($rel > $i && $rel < $end) { return true; }
        preg_match_all('/\$(\w+)/', substr($body, $start, $end - $start), $vars);
        foreach (array_unique($vars[1]) as $v) {
            if (!preg_match('/\$' . $v . '\s*=\s*(?:static\s+)?(function|fn)\b/', $body, $def, PREG_OFFSET_CAPTURE)) { continue; }
            if (preg_match('/\$' . $v . '\s*\(/', $body)) { continue; }   // called here too, outside the meter it is handed to
            $at0 = $def[0][1];
            $close = $def[1][0] === 'function'
                ? self::closingBrace($body, (int) strpos($body, '{', $at0) + 1)
                : (int) (strpos($body, ';', $at0) ?: strlen($body));
            if ($rel > $at0 && $rel < $close) { return true; }
        }
        return false;
    }

    /** @var array<string, list<array{0: int, 1: int}>> each method's calls to a trusted wrapper, as found */
    private array $wrapperCalls = [];

    /**
     * The calls in $class::$method's $body to a wrapper that meters what it is handed (WRAPPERS, not faulted): each one's offset
     * and its argument list's start. @return list<array{0: int, 1: int}>
     */
    private function wrapperCalls(string $class, string $method, string $body): array
    {
        if (isset($this->wrapperCalls["$class::$method"])) { return $this->wrapperCalls["$class::$method"]; }
        $out = [];
        $names = array_flip(array_map(static fn(string $w): string => explode('::', $w)[1], array_keys(self::WRAPPERS)));
        preg_match_all('/\$this->(?:(\w+)\??->)?(\w+)\(/', $body, $calls, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
        foreach ($calls as $hit) {
            if (!isset($names[$hit[2][0]])) { continue; }
            foreach ($this->targets($class, $hit[1][1] >= 0 ? $hit[1][0] : '', $hit[2][0]) as $t) {
                if (isset(self::WRAPPERS[$t]) && !isset($this->wrapperFaults()[$t])) { $out[] = [$hit[0][1], $hit[0][1] + strlen($hit[0][0])]; break; }
            }
        }
        return $this->wrapperCalls["$class::$method"] = $out;
    }

    /** The methods a call `$this->[$prop->]$name(` in $class reaches: Class::method. @return list<string> */
    private function targets(string $class, string $prop, string $name): array
    {
        if ($prop === '') { return isset($this->classes[$class]['methods'][$name]) ? ["$class::$name"] : []; }
        $out = [];
        foreach ($this->classes[$class]['props'][$prop] ?? [] as $type) {
            foreach ($this->implementors($type) as $t) { if (isset($this->classes[$t]['methods'][$name])) { $out[] = "$t::$name"; } }
        }
        return array_values(array_unique($out));
    }

    /** @var array<string, string>|null the wrappers that do not meter what they are handed, as found */
    private ?array $faults = null;

    /**
     * The wrappers (WRAPPERS) whose body does not meter the call it is handed: missing, with no Closure parameter, or one that
     * calls it outside a probe's stretch, or hands it anywhere else than a method of its own class or another wrapper that meters
     * it. @return array<string, string> Class::method => why
     */
    public function wrapperFaults(): array
    {
        if ($this->faults !== null) { return $this->faults; }
        $this->parse();
        $this->faults = [];
        foreach (array_keys(self::WRAPPERS) as $w) {
            [$class, $method] = explode('::', $w);
            $closures = isset($this->classes[$class]['methods'][$method]) ? array_keys(array_filter($this->parameters($class, $method),
                static fn(string $type): bool => self::short($type) === 'Closure')) : [];
            if ($closures === []) { $this->faults[$w] = 'a wrapper with no Closure parameter to meter'; continue; }
            foreach ($closures as $param) {
                if (!$this->meters($class, $method, $param)) { $this->faults[$w] = 'a wrapper that does not meter the call it is handed ($' . $param . ')'; }
            }
        }
        return $this->faults;
    }

    /**
     * True when $class::$method meters its parameter $param: it uses it at least once, and every use is a call inside a probe's
     * stretch or the whole argument of a call to a method of its own class (or a wrapper) that meters it in turn.
     * @param array<string, true> $seen
     */
    private function meters(string $class, string $method, string $param, array $seen = []): bool
    {
        if (isset($seen["$class::$method:$param"]) || count($seen) > 8) { return false; }
        $seen["$class::$method:$param"] = true;
        $code = $this->code($this->classes[$class]['file']);
        [$from, $to] = $this->classes[$class]['methods'][$method];
        $open = (int) strpos($code, '(', (int) strpos($code, 'function ' . $method, $from));
        $bodyFrom = (int) strpos($code, '{', self::closing($code, $open + 1));
        $body = substr($code, $bodyFrom, $to - $bodyFrom);
        if (!preg_match_all('/\$' . $param . '\b/', $body, $uses, PREG_OFFSET_CAPTURE)) { return false; }
        foreach ($uses[0] as [$use, $at]) {
            if (preg_match('/^\s*\(/', substr($body, $at + strlen($use)))) {
                if (!self::inProbe($body, $at)) { return false; }
                continue;
            }
            // Handed on: the whole argument of the call whose parenthesis encloses it.
            $call = self::enclosingCall($body, $at);
            if ($call === null) { return false; }
            [$prop, $name, $args] = $call;
            $index = array_search('$' . $param, $args, true);
            if ($index === false) { return false; }
            $next = array_filter($this->targets($class, $prop, $name), static fn(string $t): bool => $prop === '' || isset(self::WRAPPERS[$t]));
            if ($next === []) { return false; }
            foreach ($next as $t) {
                [$c, $m] = explode('::', $t);
                $names = array_keys($this->parameters($c, $m));
                if (!isset($names[$index]) || !$this->meters($c, $m, $names[$index], $seen)) { return false; }
            }
        }
        return true;
    }

    /** True when offset $at of $body lies between a `SpendProbe::start(` and that probe's first `->stop()` after it. */
    private static function inProbe(string $body, int $at): bool
    {
        $p = 0;
        while (($i = strpos($body, 'SpendProbe::start(', $p)) !== false && $i < $at) {
            $stop = strpos($body, '->stop()', $i);
            if ($stop === false || $stop > $at) { return true; }
            $p = $i + 1;
        }
        return false;
    }

    /**
     * The call `$this->[$prop->]$name(` whose argument list directly holds offset $at of $body (no bracket or brace between):
     * [prop ('' for its own class), name, its top-level arguments trimmed], or null. @return array{0: string, 1: string, 2: list<string>}|null
     */
    private static function enclosingCall(string $body, int $at): ?array
    {
        $depth = 0;
        for ($i = $at - 1; $i >= 0; $i--) {
            $ch = $body[$i];
            if ($ch === ')') { $depth++; continue; }
            if ($ch === '(' && $depth > 0) { $depth--; continue; }
            if ($depth === 0 && in_array($ch, ['[', '{', ';'], true)) { return null; }
            if ($ch === '(' && $depth === 0) {
                if (!preg_match('/\$this->(?:(\w+)\??->)?(\w+)\s*$/', substr($body, 0, $i), $m)) { return null; }
                return [$m[1], $m[2], self::arguments($body, $i + 1)];
            }
        }
        return null;
    }

    /** The top-level arguments of the call whose parenthesis opens at $from - 1, trimmed. @return list<string> */
    private static function arguments(string $s, int $from): array
    {
        $args = [];
        $cur = '';
        $depth = 0;
        for ($i = $from, $n = strlen($s); $i < $n; $i++) {
            $c = $s[$i];
            if (in_array($c, ['(', '[', '{'], true)) { $depth++; }
            if (in_array($c, [')', ']', '}'], true)) {
                if ($depth === 0) { $args[] = trim($cur); break; }
                $depth--;
            }
            if ($c === ',' && $depth === 0) { $args[] = trim($cur); $cur = ''; continue; }
            $cur .= $c;
        }
        return $args;
    }

    /** The parameters of $class::$method, in order: name => its declared type ('' when none). @return array<string, string> */
    private function parameters(string $class, string $method): array
    {
        $code = $this->code($this->classes[$class]['file']);
        $open = (int) strpos($code, '(', (int) strpos($code, 'function ' . $method, $this->classes[$class]['methods'][$method][0]));
        $out = [];
        foreach (self::arguments($code, $open + 1) as $p) {
            if (preg_match('/^(?:(?:public|private|protected|readonly)\s+)*(\??[\w\\\\|]+)?\s*&?(?:\.\.\.)?\$(\w+)/', $p, $m)) { $out[$m[2]] = ltrim($m[1], '?'); }
        }
        return $out;
    }

    /** @var array<string, string> each file's source with its comments blanked (same offsets) */
    private array $code = [];

    /** $file's source with its comments as spaces, every offset kept: a name in a comment is no use of it. */
    private function code(string $file): string
    {
        if (!isset($this->code[$file])) {
            $out = '';
            foreach (token_get_all($this->files[$file]) as $t) {
                $out .= is_array($t) && in_array($t[0], [T_COMMENT, T_DOC_COMMENT], true) ? (string) preg_replace('/[^\n]/', ' ', $t[1]) : (is_array($t) ? $t[1] : $t);
            }
            $this->code[$file] = $out;
        }
        return $this->code[$file];
    }

    /** The offset of the parenthesis that closes the one opened just before $start. */
    private static function closing(string $s, int $start): int
    {
        $depth = 1;
        for ($i = $start, $n = strlen($s); $i < $n; $i++) {
            if ($s[$i] === '(') { $depth++; }
            elseif ($s[$i] === ')' && --$depth === 0) { return $i; }
        }
        return strlen($s);
    }

    /** The offset of the brace that closes the one opened just before $start. */
    private static function closingBrace(string $s, int $start): int
    {
        $depth = 1;
        for ($i = $start, $n = strlen($s); $i < $n; $i++) {
            if ($s[$i] === '{') { $depth++; }
            elseif ($s[$i] === '}' && --$depth === 0) { return $i; }
        }
        return strlen($s);
    }

    private function methodAt(string $class, int $at): string
    {
        foreach ($this->classes[$class]['methods'] as $name => [$from, $to]) {
            if ($at >= $from && $at < $to) { return $name; }
        }
        return '';
    }

    private function parse(): void
    {
        if ($this->classes !== []) { return; }
        foreach ($this->files as $file => $src) {
            if (preg_match('/^\s*interface\s+(\w+)(?:\s+extends\s+([\w\\\\, ]+))?/m', $src, $i)) {
                foreach (array_filter(array_map(static fn($t) => self::short($t), explode(',', $i[2] ?? ''))) as $parent) { $this->interfaces[$parent][] = $i[1]; }
                continue;
            }
            if (!preg_match('/^\s*(?:final\s+|abstract\s+)*class\s+(\w+)([^{]*)\{/m', $src, $c)) { continue; }
            $implements = preg_match('/implements\s+([\w\\\\, ]+)/', $c[2], $im) ? array_values(array_filter(array_map(static fn($t) => self::short($t), explode(',', $im[1])))) : [];
            preg_match_all('/\n\s*((?:(?:public|private|protected|static|final|abstract)\s+)+)function\s+(\w+)\s*\(/', $src, $m, PREG_OFFSET_CAPTURE);
            $methods = [];
            $n = count($m[0]);
            for ($k = 0; $k < $n; $k++) {
                $vis = str_contains($m[1][$k][0], 'private') ? 'private' : (str_contains($m[1][$k][0], 'protected') ? 'protected' : 'public');
                $methods[$m[2][$k][0]] = [$m[0][$k][1], $k + 1 < $n ? $m[0][$k + 1][1] : strlen($src), $vis];
            }
            $props = [];
            preg_match_all('/(?:private|protected|public)\s+(?:readonly\s+)?(\??[\w\\\\|]+)\s+\$(\w+)/', $src, $p, PREG_SET_ORDER);
            foreach ($p as [, $type, $name]) {
                foreach (explode('|', ltrim($type, '?')) as $t) { $props[$name][] = self::short($t); }
            }
            $this->classes[$c[1]] = ['file' => $file, 'methods' => $methods, 'props' => $props, 'implements' => $implements];
        }
    }

    private static function short(string $type): string
    {
        $type = trim($type);
        $i = strrpos($type, '\\');
        return $i === false ? $type : substr($type, $i + 1);
    }
}
