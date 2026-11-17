<?php

declare(strict_types=1);

namespace Ai\Infrastructure\Services;

use Ai\Domain\Entities\ConversationEntity;
use Ai\Domain\Entities\MessageEntity;
use Ai\Domain\Services\SourceParamPolicy;
use Ai\Domain\ValueObjects\MessageRole;

/**
 * Les réglages du Studio choisis dans le chat (mode Image ou Vidéo) pour un message :
 * modèle, réglages du modèle, style, Cinéma, prompt négatif.
 *
 * Deux usages : les outils de génération du chat les appliquent tels quels, et un
 * Agent lancé par le message les reçoit comme cahier des charges. Le navigateur ne
 * décide de rien : tout est nettoyé ici, et le modèle revérifié par qui l'emploie.
 */
final class StudioBrief
{
    /** Ce qui ne passe jamais par les réglages : les entrées ont leurs propres chemins. */
    private const RESERVED = ['prompt', 'negative_prompt', 'images', 'frames', 'preset', 'frame_urls', 'frame_library_item_ids',
        'frame_library_item_positions', 'source_video_id', 'source_audio_id', 'source_image_id', 'model'];

    private function __construct(
        public readonly string $kind,
        public readonly string $model,
        public readonly array $params,
        public readonly string $style,
        public readonly string $styleTemplate,
        public readonly array $cinema,
        public readonly string $negativePrompt,
    ) {}

    /** Un brief reçu du navigateur ou relu d'un message ; null s'il n'y a rien d'utilisable. */
    public static function fromArray(mixed $data): ?self
    {
        if (!is_array($data) || !in_array($data['kind'] ?? '', ['image', 'video'], true)) { return null; }
        $model = is_string($data['model'] ?? null) ? trim($data['model']) : '';
        if ($model === '' || strlen($model) > 200) { return null; }

        $params = [];
        foreach (is_array($data['params'] ?? null) ? $data['params'] : [] as $key => $value) {
            if (!is_string($key) || !preg_match('/^[a-z0-9_]{1,40}$/D', $key) || in_array($key, self::RESERVED, true) || str_starts_with($key, 'media_')) { continue; }
            // Un brief règle le modèle ; il ne désigne jamais un fichier stocké par sa clé (R-A1).
            if (SourceParamPolicy::rejects($key, $value)) {
                continue;
            }
            if (is_scalar($value) || (is_array($value) && array_is_list($value) && array_filter($value, fn ($v) => !is_scalar($v)) === [])) { $params[$key] = $value; }
        }

        $cinema = [];
        $groups = array_column(StudioPrompt::groups(), null, 'key');
        foreach (is_array($data['cinema'] ?? null) ? $data['cinema'] : [] as $key => $value) {
            if (!isset($groups[$key]) || !is_scalar($value) || (string) $value === '') { continue; }
            // « Standard » n'écrit rien dans l'invite : inutile de le dire à l'Agent.
            $said = str_starts_with((string) $value, 'custom:');
            foreach ($groups[$key]['options'] as $option) { if ($option['value'] === (string) $value && $option['prompt'] !== '') { $said = true; } }
            if ($said) { $cinema[$key] = mb_substr((string) $value, 0, 60); }
        }
        $colors = array_values(array_filter(is_array($data['cinema']['paletteColors'] ?? null) ? $data['cinema']['paletteColors'] : [],
            fn ($c) => is_string($c) && preg_match('/^#[0-9a-f]{6}$/iD', $c)));
        if ($colors !== []) { $cinema['paletteColors'] = array_slice($colors, 0, 12); }

        $text = fn (string $key, int $max) => is_string($data[$key] ?? null) ? mb_substr(trim($data[$key]), 0, $max) : '';

        return new self($data['kind'], $model, $params, $text('style', 100), $text('style_template', 2000), $cinema, $text('negative_prompt', 2000));
    }

    /** Le brief du dernier message de la personne dans cette conversation, s'il vise ce type de média. */
    public static function ofConversation(ConversationEntity $conversation, string $kind): ?self
    {
        $last = null;
        foreach ($conversation->getMessages() as $message) {
            if ($message->getRole() === MessageRole::USER) { $last = $message; }
        }

        return $last ? self::ofMessage($last, $kind) : null;
    }

    public static function ofMessage(MessageEntity $message, ?string $kind = null): ?self
    {
        $brief = self::fromArray($message->getMeta('studio_brief'));

        return $brief && ($kind === null || $brief->kind === $kind) ? $brief : null;
    }

    public function toArray(): array
    {
        return array_filter(['kind' => $this->kind, 'model' => $this->model, 'params' => $this->params, 'style' => $this->style,
            'style_template' => $this->styleTemplate, 'cinema' => $this->cinema, 'negative_prompt' => $this->negativePrompt],
            fn ($v) => $v !== '' && $v !== []);
    }

    /** Les réglages et le prompt négatif, posés sur la commande de génération (le service fal ne garde que ce que le modèle déclare). */
    public function apply(\Ai\Application\Commands\GenerateImageCommand|\Ai\Application\Commands\GenerateVideoCommand $cmd): void
    {
        foreach ($this->params as $key => $value) { $cmd->param($key, $value); }
        if ($this->negativePrompt !== '') { $cmd->param('negative_prompt', $this->negativePrompt); }
    }

    /** L'invite envoyée, style puis Cinéma, comme le Studio. */
    public function prompt(string $prompt): string
    {
        return StudioPrompt::cinematic(StudioPrompt::styled($prompt, $this->styleTemplate), $this->kind === 'video' ? $this->cinema : []) ?? $prompt;
    }

    /** Le cahier des charges tel qu'un Agent le lit, dans le vocabulaire de ses actions. */
    public function forAgent(): string
    {
        $action = $this->kind === 'video' ? 'generate_video' : 'generate_image';
        $json = fn (array $v) => json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        return "Réglages du Studio choisis par la personne, à appliquer à chaque $action : model « {$this->model} »"
            . ($this->params !== [] ? ', params ' . $json($this->params) : '')
            . ($this->style !== '' ? ', style « ' . $this->style . ' »' : '')
            . ($this->cinema !== [] ? ', cinema ' . $json($this->cinema) : '')
            . ($this->negativePrompt !== '' ? ', negative_prompt « ' . $this->negativePrompt . ' »' : '')
            . '. Ne les change pas sans le dire.';
    }
}
