<?php
namespace Test\Port;

use App\Lib\Harvester\Port\Default\{CoverageScorer, RuleSourceClassifier};
use PHPUnit\Framework\TestCase;

final class ScoringDefaultsTest extends TestCase
{
    public function test_coverage_scorer_grades_by_filled_fields(): void
    {
        $schema = [['name' => 'name'], ['name' => 'phone'], ['name' => 'email']];
        $r = (new CoverageScorer())->score(['name' => 'Dr X', 'phone' => '+212...', 'email' => ''], $schema);
        $this->assertSame(67, $r['grade']); // 2 of 3 filled
        $this->assertTrue($r['perField']['phone']);
        $this->assertFalse($r['perField']['email']);
    }

    public function test_source_classifier_labels_and_weights(): void
    {
        $c = new RuleSourceClassifier();
        $this->assertSame('social', $c->classify('https://facebook.com/x')['label']);
        $this->assertSame('directory', $c->classify('https://dabadoc.com/x', ['isDirectory' => true])['label']);
        $prac = $c->classify('https://drbenkirane.ma');
        $this->assertSame('practice-site', $prac['label']);
        $this->assertEqualsWithDelta(0.5, $prac['trustWeight'], 0.001);
    }

    public function test_blocklisted_host_wins_over_directory_signal(): void
    {
        $c = new RuleSourceClassifier();
        $r = $c->classify('https://facebook.com/somepage', ['isDirectory' => true]);
        $this->assertSame('social', $r['label']);
        $this->assertEqualsWithDelta(0.1, $r['trustWeight'], 0.001);
    }
}
