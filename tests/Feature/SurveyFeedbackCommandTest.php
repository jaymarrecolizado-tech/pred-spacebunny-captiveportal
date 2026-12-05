<?php

namespace Tests\Feature;

use App\Enums\SurveyVersionStatus;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SurveyFeedbackCommandTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_command_publishes_the_dropdown_as_a_new_live_version(): void
    {
        [$site, $survey, $live] = $this->activeSiteWithSurvey();

        $this->artisan('survey:add-feedback')->assertSuccessful();

        $survey->refresh();
        $this->assertNotSame($live->id, $survey->published_version_id);

        $questions = $survey->publishedVersion->questions();
        $keys = array_column($questions, 'key');

        $this->assertContains('feedback', $keys);
        $this->assertContains('feedback_other', $keys);

        // The open text box is gone, replaced by the dropdown.
        $this->assertNotContains('comment', $keys);

        // The comment box is always available, not gated on "Something else".
        $followUp = collect($questions)->firstWhere('key', 'feedback_other');
        $this->assertArrayNotHasKey('show_when', $followUp);

        // The version people already answered against is untouched.
        $this->assertSame(SurveyVersionStatus::Published, $live->refresh()->status);

        // Running it twice must not pile up versions.
        $this->artisan('survey:add-feedback')->assertSuccessful();
        $this->assertSame(2, $survey->versions()->count());
    }

    public function test_the_command_ungates_an_existing_follow_up_box(): void
    {
        $questions = array_merge($this->defaultQuestions(), [
            [
                'key' => 'feedback',
                'type' => 'dropdown',
                'label' => 'Overall, how was your experience?',
                'reports_as' => 'feedback',
                'options' => [
                    ['value' => 'satisfied', 'label' => 'Satisfied, thank you'],
                    ['value' => 'other', 'label' => 'Something else'],
                ],
            ],
            [
                'key' => 'feedback_other',
                'type' => 'short_text',
                'label' => 'Tell us more (optional)',
                'max_length' => 240,
                'show_when' => ['question' => 'feedback', 'value' => 'other'],
            ],
        ]);

        [, $survey] = $this->activeSiteWithSurvey([], $questions);

        $this->artisan('survey:add-feedback')->assertSuccessful();

        $followUp = collect($survey->refresh()->publishedVersion->questions())->firstWhere('key', 'feedback_other');

        $this->assertArrayNotHasKey('show_when', $followUp);
        $this->assertSame('Add a short comment (optional)', $followUp['label']);

        $feedback = collect($survey->publishedVersion->questions())->firstWhere('key', 'feedback');
        $this->assertContains('Something else', array_column($feedback['options'], 'label'));
        $this->assertSame('satisfied', $feedback['default'] ?? null);
        $this->assertSame(2, $survey->versions()->count());

        // And it is idempotent from there on.
        $this->artisan('survey:add-feedback')->assertSuccessful();
        $this->assertSame(2, $survey->versions()->count());
    }
}
