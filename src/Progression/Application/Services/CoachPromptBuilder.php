<?php

declare(strict_types=1);

namespace Progression\Application\Services;

use Progression\Domain\Entities\ActivityLearningSourceEntity;
use Progression\Domain\Entities\LearningGoalEntity;
use Progression\Domain\ValueObjects\CoachType;

class CoachPromptBuilder
{
    /**
     * @param array<ActivityLearningSourceEntity> $sources
     * @param array<string,mixed> $feedbackContext
     * @return array<string,mixed>
     */
    public function build(LearningGoalEntity $goal, array $sources, array $feedbackContext = []): array
    {
        return [
            'goal_id' => (string) $goal->getId(),
            'coach_type' => $goal->getCoachType()->value,
            'goal_title' => $goal->getTitle(),
            'job_context' => [
                'job_title' => $goal->getJobTitle(),
                'responsibilities' => $goal->getResponsibilities(),
                'current_level' => $goal->getCurrentLevel(),
                'desired_outcome' => $goal->getDesiredOutcome(),
            ],
            'coaching_profile' => [
                'intensity' => $goal->getIntensity()->value,
                'frequency' => $goal->getFrequency()->value,
                'schedule_days' => $goal->getScheduleDays(),
            ],
            'rules' => $this->rules($goal->getCoachType()),
            'schema' => $this->schema($goal->getCoachType()),
            'feedback_context' => $feedbackContext,
            'sources' => array_map(
                static fn(ActivityLearningSourceEntity $source): array => [
                    'type' => $source->getSourceType()->value,
                    'id' => $source->getSourceId(),
                    'title' => $source->getSourceTitle(),
                    'text' => $source->getSourceText(),
                ],
                $sources
            ),
        ];
    }

    /**
     * @param array<string,mixed> $payload
     */
    public function toPrompt(array $payload): string
    {
        $schema = json_encode(
            $payload['schema'] ?? [],
            JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
        ) ?: '{}';
        $sources = json_encode(
            $payload['sources'] ?? [],
            JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
        ) ?: '[]';
        $context = json_encode(
            $payload['job_context'] ?? [],
            JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
        ) ?: '{}';
        $profile = json_encode(
            $payload['coaching_profile'] ?? [],
            JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
        ) ?: '{}';
        $feedbackContext = json_encode(
            $payload['feedback_context'] ?? [],
            JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
        ) ?: '{}';
        $rules = implode("\n- ", $payload['rules'] ?? []);

        return <<<PROMPT
You are an Avatawork coaching engine.

Generate one short coaching session for exactly one learning goal.

Goal id: {$payload['goal_id']}
Goal title: {$payload['goal_title']}
Coach type: {$payload['coach_type']}

Rules:
- {$rules}
- Return JSON only. Do not wrap it in markdown.
- Match this schema exactly:
{$schema}

User context:
{$context}

Coaching profile:
{$profile}

Feedback from previous sessions for this same goal:
{$feedbackContext}

Authorized work sources:
{$sources}
PROMPT;
    }

    /**
     * @return array<string>
     */
    private function rules(CoachType $coachType): array
    {
        $shared = [
            'Generate coaching for this single goal only.',
            'Use only the provided sources.',
            'Do not mix content from other goals or coaches.',
            'Make the session specific, useful, and directly reusable in the user actual work.',
            'Avoid generic placeholder tasks such as "review vocabulary" without examples, corrections, or a model answer.',
            'For each exercise, include the source situation, the teaching point, a task for the user, and a model answer.',
            'Adapt depth to the intensity field: deep means more explanation and higher-value examples, not longer generic text.',
        ];

        return match ($coachType) {
            CoachType::ENGLISH => array_merge($shared, [
                'Focus on professional English vocabulary, sentences, exercises, and a short simulation.',
            ]),
            CoachType::SKILL => array_merge($shared, [
                'Focus on practical job skill improvement based on the user actual work.',
            ]),
            CoachType::SALES => array_merge($shared, [
                'Focus on client communication, value framing, objections, and follow-up quality.',
            ]),
            CoachType::PROJECT => array_merge($shared, [
                'Focus on prioritization, deadlines, risks, and project execution clarity.',
            ]),
            CoachType::COMMUNICATION => array_merge($shared, [
                'Focus on clarity, tone, structure, and message quality.',
            ]),
            CoachType::PRODUCTIVITY => array_merge($shared, [
                'Focus on attention, planning, recurring work, and execution habits.',
            ]),
            CoachType::LEADERSHIP => array_merge($shared, [
                'Focus on delegation, decision-making, feedback, and team alignment.',
            ]),
            CoachType::CUSTOMER_SUCCESS => array_merge($shared, [
                'Focus on customer adoption, account risk, escalations, and next best actions.',
            ]),
            CoachType::STRATEGY => array_merge($shared, [
                'Focus on hypotheses, trade-offs, business impact, risks, and decision quality.',
            ]),
        };
    }

    /**
     * @return array<string,mixed>
     */
    private function schema(CoachType $coachType): array
    {
        if ($coachType === CoachType::ENGLISH) {
            return [
                'summary' => 'concrete summary in the user interface language',
                'focus' => 'one precise learning focus',
                'vocabulary' => [
                    [
                        'term' => 'professional English term',
                        'meaning_fr' => 'short meaning in French',
                        'work_example' => 'why it matters for the provided source',
                        'professional_sentence' => 'ready-to-use professional English sentence',
                    ],
                ],
                'sentences' => [
                    [
                        'source' => 'original work situation',
                        'professional_english' => 'improved professional English sentence',
                        'why_it_works' => 'short explanation',
                        'practice_prompt' => 'user task',
                    ],
                ],
                'exercises' => [
                    [
                        'title' => 'exercise title',
                        'prompt' => 'clear task',
                        'expected_answer' => 'model answer',
                        'hint' => 'short hint',
                    ],
                ],
                'simulation' => [
                    'role' => 'work role',
                    'scenario' => 'realistic work situation',
                    'task' => 'what the user must say or write',
                    'example_answer' => 'model answer',
                ],
                'action_plan' => ['one or two concrete next actions'],
            ];
        }

        return [
            'summary' => 'concrete summary in the user interface language',
            'focus' => 'one precise professional skill focus',
            'insight' => 'specific observation from the work source',
            'lesson' => 'practical lesson with a reusable method',
            'real_work_example' => 'the work situation used',
            'exercise' => [
                'title' => 'exercise title',
                'prompt' => 'clear task',
                'expected_answer' => 'model answer or target structure',
                'why_it_matters' => 'short explanation',
            ],
            'challenge' => 'small next action to apply before the next session',
            'action_plan' => ['one or two concrete next actions'],
        ];
    }
}
