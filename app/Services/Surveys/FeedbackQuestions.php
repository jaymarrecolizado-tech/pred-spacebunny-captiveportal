<?php

namespace App\Services\Surveys;

/**
 * The "how was it" question and its optional free-text follow-up.
 *
 * Free-text answers were the noisiest thing in the report: most were "ok",
 * "none" or a wall of random characters, and a single long answer could break
 * the printed page. A dropdown makes the common answers countable; the
 * short optional comment box stays available to everyone, whatever they pick.
 *
 * The comment box is deliberately short. Long free text from a captive
 * portal phone is rarely useful, and the server refuses anything longer.
 */
final class FeedbackQuestions
{
    /** The longest personal comment the platform accepts. */
    public const MAX_COMMENT_LENGTH = 240;

    /**
     * @return array<int, array<string, mixed>>
     */
    public static function questions(): array
    {
        return [
            [
                'key' => 'feedback',
                'type' => 'dropdown',
                'label' => 'Overall, how was your experience?',
                'help' => 'One tap is enough. You can also add a short comment below.',
                'required' => false,
                // Preselected, so a person who is happy about it can simply
                // move on; anyone else changes it.
                'default' => 'satisfied',
                // Copied into a column of its own, so the report can chart the
                // answers without reading the answers blob.
                'reports_as' => 'feedback',
                'options' => [
                    ['value' => 'satisfied', 'label' => 'Satisfied, thank you'],
                    ['value' => 'neutral', 'label' => 'It was okay'],
                    ['value' => 'dissatisfied', 'label' => 'Not satisfied'],
                    ['value' => 'all_good', 'label' => 'Everything worked well'],
                    ['value' => 'other', 'label' => 'Something else'],
                ],
            ],
            [
                'key' => 'feedback_other',
                'type' => 'short_text',
                'label' => 'Add a short comment (optional)',
                'help' => 'A sentence is plenty. Please keep it under '.self::MAX_COMMENT_LENGTH.' characters.',
                'max_length' => self::MAX_COMMENT_LENGTH,
                'required' => false,
                // Always shown: anyone may add a short comment, whatever they
                // picked above. It is stored whenever it is not empty.
            ],
        ];
    }

    /**
     * Option labels for the feedback answers: column first, then the value.
     *
     * @return array<string, array<string, string>>
     */
    public static function optionLabels(): array
    {
        $labels = [];

        foreach (self::questions() as $question) {
            $column = $question['reports_as'] ?? null;

            if ($column === null) {
                continue;
            }

            foreach ($question['options'] as $option) {
                $labels[$column][$option['value']] = $option['label'];
            }
        }

        return $labels;
    }

    /**
     * The readable label for one stored answer.
     */
    public static function label(?string $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        return self::optionLabels()['feedback'][$value]
            ?? ucfirst(str_replace('_', ' ', $value));
    }
}
