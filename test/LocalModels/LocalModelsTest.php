<?php

declare(strict_types=1);

namespace App\Test\LocalModels;

use App\Lib\LocalModels\{LocalModels, NoModels};
use App\Test\Support\FakeModels;
use PHPUnit\Framework\TestCase;

final class LocalModelsTest extends TestCase
{
    protected function tearDown(): void
    {
        LocalModels::use(null);
        putenv(LocalModels::URL_ENV);
    }

    public function test_the_suite_never_reaches_a_sidecar_running_on_the_machine(): void
    {
        // A sidecar on 127.0.0.1 is local, so the network guard would let a test reach it: the suite uses none.
        putenv(LocalModels::URL_ENV . '=http://127.0.0.1:8097');
        $c = LocalModels::client();
        $this->assertInstanceOf(NoModels::class, $c);
        $this->assertNull($c->embed(['x']));
        $this->assertSame('the test suite uses no models sidecar', $c->lastFailure());
    }

    public function test_a_test_sets_its_own_client(): void
    {
        $fake = new FakeModels();
        LocalModels::use($fake);
        $this->assertSame($fake, LocalModels::client());
        $this->assertCount(2, LocalModels::client()->embed(['a', 'b']));
    }

    public function test_with_no_sidecar_the_uses_switched_on_do_nothing_and_say_nothing(): void
    {
        // model_dedupe and model_entity_check are on as committed (production runs them with its sidecar): an install with
        // none runs as with them off, never a notice in every pass.
        putenv(\App\Lib\Harvester\Parked::ENV . '=model_dedupe,model_entity_check');
        try {
            LocalModels::use(null);
            $this->assertFalse(LocalModels::configured(), 'no client: none set here, and the suite uses no sidecar');
            $this->assertFalse(\App\Lib\Harvester\Entity\ModelDuplicates::on());
            $this->assertFalse(\App\Lib\Engine\Evidence\EntityCheck::on());

            LocalModels::use(new FakeModels());
            $this->assertTrue(LocalModels::configured());
            $this->assertTrue(\App\Lib\Harvester\Entity\ModelDuplicates::on());
            $this->assertTrue(\App\Lib\Engine\Evidence\EntityCheck::on());
        } finally {
            putenv(\App\Lib\Harvester\Parked::ENV);
        }
    }

    public function test_a_use_says_once_that_the_models_did_not_answer(): void
    {
        $fake = (new FakeModels())->down('connection refused');
        LocalModels::use($fake);
        $this->assertNull($fake->embed(['a']));
        $this->assertSame('The local models did not answer (connection refused): Duplicates were found by rules alone, as without them',
            LocalModels::notice($fake, 'Duplicates', 'were found by rules alone'));
        $this->assertSame('', LocalModels::notice($fake, 'Duplicates', 'were found by rules alone'), 'once a process');
        $this->assertNotSame('', LocalModels::notice($fake, 'Pages', 'were ranked by rules alone'), 'each use says it once');
    }

    public function test_no_sidecar_set_answers_null_and_says_so(): void
    {
        $c = new NoModels();
        $this->assertNull($c->rerank('q', ['d']));
        $this->assertNull($c->gliner(['t'], ['company']));
        $this->assertSame('no models sidecar is set', $c->lastFailure());
    }
}
