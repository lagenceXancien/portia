<?php

declare(strict_types=1);

namespace Preset\Application\Services;

use Preset\Domain\Entities\PresetEntity;
use Preset\Domain\Exceptions\InputRequirementException;

/**
 * Turns "run this template" into the model + params a generation command
 * expects.
 *
 * The asymmetry between locked and unlocked is the whole point:
 *
 * - **Locked** -- the server is the only place the prompt and the pinned
 *   params exist. Whatever the client sent for those keys is discarded, not
 *   merged, because a client that can influence them can defeat the lock.
 * - **Unlocked** -- the preset was only a starting point; the client already
 *   holds the prompt and has been free to edit it, so its values stand.
 */
class PresetRequestComposer
{
    /**
     * @param array<string,mixed> $params the client's submitted params
     * @param string $model the model the client chose, if it named one
     * @return array{
     *     model: string,
     *     params: array<string,mixed>,
     *     recorded: array<string,mixed>
     * }
     *     `params` is what the provider is sent. `recorded` is what gets
     *     persisted to request_params and shown back in the Details panel --
     *     the same thing for an unlocked preset, and deliberately not for a
     *     locked one.
     * @throws InputRequirementException when input images do not satisfy the preset
     */
    public function compose(
        PresetEntity $preset,
        array $params,
        string $model = ''
    ): array {
        $this->assertInputs($preset, $params);

        if (!$preset->isLocked()) {
            // An unlocked preset only suggests a model. If the user picked one
            // -- and the composer lets them -- that choice is theirs to make.
            return [
                'model' => $model !== ''
                    ? $model
                    : (string) $preset->getModel()->value,
                'params' => $params,
                'recorded' => $params,
            ];
        }

        $settings = $preset->getSettings();

        // Pinned params overwrite rather than merge: the client may still set
        // any key the admin left unpinned, and nothing else.
        $composed = array_merge($params, $settings->getParams());
        $composed['prompt'] = $this->composePrompt($preset, $params);

        return [
            'model' => (string) $preset->getModel()->value,
            'params' => $composed,
            'recorded' => $this->recorded($preset, $params),
        ];
    }

    /**
     * What a locked preset's generation is allowed to remember about itself.
     *
     * The composed prompt is never written down. request_params is read back
     * by the Details panel, by "remix", and by anyone the generation is later
     * shared with -- so persisting the admin's prompt there would hand it to
     * the very user the lock withholds it from, without anybody having to
     * share anything.
     *
     * What survives is the user's own note and whatever params the admin left
     * free. The preset id is on the entity, so a re-run recomposes the rest.
     *
     * @return array<string,mixed>
     */
    private function recorded(PresetEntity $preset, array $params): array
    {
        $recorded = $params;

        foreach (array_keys($preset->getSettings()->getParams()) as $key) {
            unset($recorded[$key]);
        }

        $extra = trim((string) ($params['prompt'] ?? ''));

        if ($extra === '' || !$preset->getSettings()->allowsExtraPrompt()) {
            unset($recorded['prompt']);
        } else {
            $recorded['prompt'] = $extra;
        }

        return $recorded;
    }

    /**
     * The admin's prompt, plus the user's own note when the preset allows one.
     *
     * Appended rather than interleaved -- there are no placeholders in an
     * image/video template, so there is nowhere to interleave.
     */
    private function composePrompt(PresetEntity $preset, array $params): string
    {
        $prompt = (string) $preset->getTemplate()->value;

        if (!$preset->getSettings()->allowsExtraPrompt()) {
            return $prompt;
        }

        $extra = trim((string) ($params['prompt'] ?? ''));

        if ($extra === '') {
            return $prompt;
        }

        return $prompt . "\n\n" . $extra;
    }

    /**
     * @throws InputRequirementException
     */
    private function assertInputs(PresetEntity $preset, array $params): void
    {
        $requirements = $preset->getSettings()->getInputs();

        // Imagine posts `images`, Video posts `frames`; both land in the same
        // param bag, so counting either covers both tools.
        $count = count($params['images'] ?? $params['frames'] ?? []);

        if (!$requirements->isSatisfiedBy($count)) {
            throw new InputRequirementException($requirements, $count);
        }
    }
}
