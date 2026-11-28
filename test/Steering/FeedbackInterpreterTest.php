<?php
namespace App\Test\Steering;

use App\Lib\Harvester\Llm\FakeLlm;
use App\Lib\Harvester\Steering\FeedbackInterpreter;
use App\Lib\Harvester\Steering\SteeringProfile;
use PHPUnit\Framework\TestCase;

class FeedbackInterpreterTest extends TestCase
{
    public function test_builds_profile_from_feedback(): void
    {
        $llm = (new FakeLlm())->pushExtract([
            'guidance' => 'Exclude labs; prefer clinics.',
            'exclude_rules' => [['field' => 'category', 'contains' => 'lab']],
            'positives' => [['name' => 'Cabinet A']],
            'negatives' => [['name' => 'Dental Lab X']],
        ]);
        $interp = new FeedbackInterpreter($llm, 'claude-sonnet-4-6');

        $feedback = [
            ['verdict' => 'exclude', 'reason' => 'this is a lab', 'row' => ['name' => 'Dental Lab X', 'category' => 'lab']],
            ['verdict' => 'boost', 'reason' => 'great solo clinic', 'row' => ['name' => 'Cabinet A']],
        ];
        $profile = $interp->interpret('Find dentists in Austin', $feedback, SteeringProfile::empty());

        $this->assertInstanceOf(SteeringProfile::class, $profile);
        $this->assertStringContainsString('Exclude labs', $profile->guidance);
        $this->assertTrue($profile->shouldExclude(['category' => 'Dental Lab']));
        $this->assertStringContainsString('this is a lab', $llm->promptText(0));
    }

    public function test_no_feedback_returns_prior(): void
    {
        $prior = new SteeringProfile(guidance: 'keep me');
        $profile = (new FeedbackInterpreter(new FakeLlm(), 'm'))->interpret('obj', [], $prior);
        $this->assertSame('keep me', $profile->guidance);
    }

    public function test_note_only_steer_is_interpreted_not_dropped(): void
    {
        // A note-only steer (blanket guidance, no row verdicts) must still run the interpreter
        // and fold the note in — not early-return with the note dropped.
        $llm = (new FakeLlm())->pushExtract([
            'guidance'        => 'Prefer independent practice sites over aggregators.',
            'exclude_rules'   => [],
            'positives'       => [],
            'negatives'       => [],
            'reextract_rules' => [],
        ]);
        $profile = (new FeedbackInterpreter($llm, 'm'))
            ->interpret('Find dentists', [], SteeringProfile::empty(), 'prefer practice sites not aggregators');
        $this->assertStringContainsString('independent practice sites', $profile->guidance);
    }

    public function test_correct_feedback_and_blanket_produce_reextract_rules_and_guidance(): void
    {
        $llm = (new FakeLlm())->pushExtract([
            'guidance' => 'Focus on real clinic names. Skip anything pharmacy-like.',
            'exclude_rules' => [],
            'positives' => [],
            'negatives' => [],
            'reextract_rules' => [
                ['field' => 'name', 'contains' => '.ma', 'note' => 'name resembles a hostname'],
            ],
        ]);
        $interp = new FeedbackInterpreter($llm, 'claude-sonnet-4-6');

        $feedback = [
            [
                'verdict' => 'correct',
                'reason' => 'name looks like a hostname',
                'corrected_value' => 'Dr Mohamed Benali',
                'row' => ['name' => 'dr.casablanca.ma', 'city' => 'Casablanca'],
            ],
        ];
        $blanket = 'Focus only on private clinics. Skip anything that looks like a pharmacy.';

        $profile = $interp->interpret('Find dentists in Casablanca', $feedback, SteeringProfile::empty(), $blanket);

        $this->assertInstanceOf(SteeringProfile::class, $profile);
        $this->assertNotEmpty($profile->reextractRules);
        $this->assertStringContainsString('clinic', $profile->guidance);

        // Confirm blanket text was passed into the user message
        $userMsg = $llm->lastUserMessage();
        $this->assertStringContainsString($blanket, $userMsg);
    }

    public function test_blanket_text_appears_in_user_message(): void
    {
        $llm = (new FakeLlm())->pushExtract([
            'guidance' => 'Some guidance.',
            'exclude_rules' => [],
            'positives' => [],
            'negatives' => [],
            'reextract_rules' => [],
        ]);
        $interp = new FeedbackInterpreter($llm, 'claude-sonnet-4-6');

        $feedback = [
            ['verdict' => 'exclude', 'reason' => 'it is a lab', 'row' => ['name' => 'Lab X'], 'corrected_value' => ''],
        ];
        $blanket = 'BLANKET: always prefer solo practitioners';

        $interp->interpret('Find dentists', $feedback, SteeringProfile::empty(), $blanket);

        $userMsg = $llm->lastUserMessage();
        $this->assertStringContainsString('BLANKET: always prefer solo practitioners', $userMsg);
    }

    public function test_existing_exclude_boost_call_without_blanket_unchanged(): void
    {
        $llm = (new FakeLlm())->pushExtract([
            'guidance' => 'Old guidance.',
            'exclude_rules' => [['field' => 'name', 'equals' => 'bad']],
            'positives' => [],
            'negatives' => [],
        ]);
        $interp = new FeedbackInterpreter($llm, 'claude-sonnet-4-6');

        $feedback = [
            ['verdict' => 'exclude', 'reason' => 'bad row', 'row' => ['name' => 'bad'], 'corrected_value' => ''],
        ];
        // No $blanket argument — back-compat
        $profile = $interp->interpret('Find dentists', $feedback, SteeringProfile::empty());

        $this->assertSame('Old guidance.', $profile->guidance);
        $this->assertTrue($profile->shouldExclude(['name' => 'bad']));
        // No blanket text in user message
        $userMsg = $llm->lastUserMessage();
        $this->assertStringNotContainsString('BLANKET GUIDANCE', $userMsg);
    }
}
