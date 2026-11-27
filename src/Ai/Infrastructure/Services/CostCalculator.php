<?php

declare(strict_types=1);

namespace Ai\Infrastructure\Services;

use Ai\Domain\ValueObjects\Model;
use Billing\Domain\ValueObjects\CreditCount;
use Doctrine\DBAL\Connection;
use Easy\Container\Attributes\Inject;
use Psr\Http\Message\UploadedFileInterface;
use Shared\Infrastructure\Services\ModelRegistry;

class CostCalculator
{
    public const INPUT = 1;
    public const OUTPUT = 2;
    public const SIZE_256x256 = 4;
    public const SIZE_512x512 = 8;
    public const SIZE_1024x1024 = 16;
    public const SIZE_1024x1792 = 32;
    public const SIZE_1792x1024 = 64;
    public const QUALITY_SD = 128;
    public const QUALITY_HD = 256;
    public const IMAGE = 512;

    private int $bitmask = 0;

    /**
     * Le catalogue indexé par clé de modèle, avec le service qui le porte.
     *
     * L'écran d'un Studio estime le coût de chacun de ses cent modèles, et
     * chaque estimation reparcourait les six cents entrées du catalogue — deux
     * fois, `estimate()` puis le repli de `calculate()`. Même résultat, une
     * seule lecture. L'index se refait si le registre change dans la même
     * requête (l'administration en écrit une).
     *
     * @var null|array<string,array{model:array<string,mixed>,service:array<string,mixed>}>
     */
    private ?array $index = null;

    private int $indexedRevision = -1;

    /** @var array<string,?float> Unités facturées par seconde, par modèle et palier, pour cette requête. */
    private array $perSecond = [];

    /** @var array<string,list<array{request_params:?string,meta:?string}>> Les dernières vidéos facturées, par modèle, pour cette requête. */
    private array $videos = [];

    public function __construct(
        private ModelRegistry $registry,

        #[Inject('option.credit_rate')]
        private array $rates = [],

        private ?Connection $db = null,
    ) {
        $this->calculateBitMask();
    }

    /**
     * Example usage: 
     * $cost = $costCalculator->calculate(
     *     1, 
     *     new Model('gpt-40-mini'),
     *     CostCalculator::QUALITY_HD | CostCalculator::SIZE_1024x1024
     *  );
     */
    public function calculate(float|int $amount, string|Model $model, ?int $opt = null, ?array $params = null): CreditCount
    {
        $model = $model instanceof Model ? $model : new Model($model);

        // Un palier choisi (4K, HD…) prime sur le tarif direct du modèle.
        $tiered = $this->tieredRate($model, $params);
        if ($tiered !== null) {
            return new CreditCount($amount * $tiered);
        }

        if (isset($this->rates[$model->value])) {
            return new CreditCount($amount * (float) $this->rates[$model->value]);
        }

        if (!is_null($opt) && !($this->bitmask & $opt)) {
            return new CreditCount(0);
        }

        if (($opt & self::INPUT) && isset($this->rates[$model->value . "-input"])) {
            return new CreditCount($amount * (float) $this->rates[$model->value . "-input"]);
        }

        if (($opt & self::OUTPUT) && isset($this->rates[$model->value . "-output"])) {
            return new CreditCount($amount * (float) $this->rates[$model->value . "-output"]);
        }

        if (($opt & self::IMAGE) && isset($this->rates[$model->value . "-image"])) {
            return new CreditCount($amount * (float) $this->rates[$model->value . "-image"]);
        }

        if (($opt & self::QUALITY_SD) && isset($this->rates[$model->value . "-sd"])) {
            return new CreditCount($amount * (float) $this->rates[$model->value . "-sd"]);
        }

        if (($opt & self::QUALITY_HD) && isset($this->rates[$model->value . "-hd"])) {
            return new CreditCount($amount * (float) $this->rates[$model->value . "-hd"]);
        }

        if (in_array(
            $model->value,
            [
                'eleven_multilingual_v2',
                'eleven_turbo_v2_5',
                'eleven_multilingual_v1',
                'eleven_monolingual_v1'
            ]
        )) {
            return new CreditCount($amount * (float)($this->rates['elevenlabs'] ?? 0));
        }

        $found = $this->find($model->value);

        if ($found !== null) {
            $rates = $found['model']['rates'] ?? $found['service']['rates'] ?? [];

            return new CreditCount($amount * $this->rateFor($rates));
        }


        // Add a return statement here to ensure a Count object is returned in all cases
        return new CreditCount(0);
    }

    /**
     * Whether any rate is set for this model (g01, 28/09): without one, calculate()
     * returns 0 and the generation would be free.
     */
    /**
     * What the model's base rate counts, as its catalogue says (« image », « megapixels »,
     * « seconds »…); null when it says nothing.
     */
    public function unitOf(string|Model $model): ?string
    {
        $found = $this->find($model instanceof Model ? $model->value : $model);
        foreach ($found['model']['rates'] ?? $found['service']['rates'] ?? [] as $rate) {
            if (empty($rate['type'])) { return isset($rate['unit']) ? strtolower((string) $rate['unit']) : null; }
        }

        return null;
    }

    public function isPriced(string|Model $model): bool
    {
        $key = $model instanceof Model ? $model->value : $model;
        foreach (['', '-input', '-output', '-image', '-sd', '-hd'] as $suffix) {
            if ((float) ($this->rates[$key . $suffix] ?? 0) > 0) { return true; }
        }
        $found = $this->find($key);
        foreach ($found['model']['rates'] ?? $found['service']['rates'] ?? [] as $rate) {
            if (($rate['type'] ?? null) !== self::REFERENCE && (float) ($this->rates[$rate['key'] ?? ''] ?? 0) > 0) { return true; }
        }
        return false;
    }

    /**
     * Le tarif d'une génération selon ses réglages. Chaque tarif du registre
     * porte un `type` : les valeurs de résolution ou de taille qu'il couvre
     * (« 1024x1792, 1792x1024 », « 4k »). Le premier tarif dont le type
     * contient la valeur choisie s'applique (tieredRate). Sinon le tarif
     * sans type (le tarif de base) ; à défaut le plus élevé, comme avant.
     */
    private function rateFor(array $rates): float
    {
        foreach ($rates as $rate) {
            if (empty($rate['type']) && isset($this->rates[$rate['key']])) {
                return (float) $this->rates[$rate['key']];
            }
        }

        $vals = [0];
        foreach ($rates as $rate) {
            // What references beyond the included ones cost is no price of a second (referenceExtra).
            if (($rate['type'] ?? null) === self::REFERENCE) { continue; }
            $vals[] = (float) ($this->rates[$rate['key']] ?? 0);
        }

        return max($vals);
    }

    /**
     * Le tarif du palier choisi dans les réglages, s'il en existe un. Le type d'un tarif nomme ses
     * paliers : « 4k » ou « 4k,2160p » (l'un ou l'autre), et « quality:high,auto+size:square » pour
     * plusieurs réglages à la fois, chacun nommé, « auto » valant pour l'un comme pour l'autre (01/10 :
     * GPT Image se paie selon sa qualité et sa taille). Le plus précis l'emporte ; sans valeur saisie
     * dans l'admin, celle du catalogue (`default`).
     */
    private function tieredRate(Model $model, ?array $params): ?float
    {
        $found = $this->find($model->value);

        if ($found === null) {
            return null;
        }

        // What is asked, or, left unset, what the provider does by default as the catalogue
        // says (Ideogram renders BALANCED, twice a TURBO image's price).
        $defaults = array_column(array_filter($found['model']['config']['params'] ?? [], fn ($field) => is_scalar($field['default'] ?? null)), 'default', 'key');
        $chosen = [];
        foreach (self::TIERED as $key) {
            $value = is_scalar($params[$key] ?? null) && (string) $params[$key] !== '' ? $params[$key] : ($defaults[$key] ?? null);
            if ($value !== null) { $chosen[$key] = strtolower(trim((string) $value)); }
        }
        if ($chosen === []) {
            return null;
        }

        $best = null;
        $precision = 0;
        foreach ($found['model']['rates'] ?? $found['service']['rates'] ?? [] as $rate) {
            $type = strtolower(trim((string) ($rate['type'] ?? '')));
            $value = $this->rates[$rate['key']] ?? $rate['default'] ?? null;
            if ($type === '' || !is_numeric($value)) { continue; }
            $groups = explode('+', $type);
            foreach ($groups as $group) {
                // « size:square » looks at the size only; « 4k » at any setting.
                [$setting, $values] = str_contains($group, ':') ? array_map('trim', explode(':', $group, 2)) : [null, $group];
                $among = $setting === null ? array_values($chosen) : (isset($chosen[$setting]) ? [$chosen[$setting]] : []);
                if (array_intersect(array_map('trim', explode(',', $values)), $among) === []) { continue 2; }
            }
            if (count($groups) > $precision) { $best = (float) $value; $precision = count($groups); }
        }

        return $best;
    }

    /**
     * Le modèle portant cette clé, et son service. Premier trouvé gagne,
     * comme le parcours qu'il remplace.
     *
     * @return null|array{model:array<string,mixed>,service:array<string,mixed>}
     */
    private function find(string $key): ?array
    {
        $revision = $this->registry->revision();

        if ($this->index === null || $this->indexedRevision !== $revision) {
            $this->index = [];

            // A registry without models (an empty install, a test's stand-in) prices nothing. Read, not
            // `??`: the registry answers offsetGet but not offsetExists.
            $directory = $this->registry['directory'];
            foreach (is_array($directory) ? $directory : [] as $service) {
                $serviceRates = $service['rates'] ?? [];

                foreach ($service['models'] ?? [] as $model) {
                    // Le service n'est gardé que pour ses tarifs de repli : le
                    // conserver entier rétiendrait sa liste de modèles à chaque
                    // entrée de l'index.
                    $this->index[$model['key']] ??= [
                        'model' => $model,
                        'service' => ['rates' => $serviceRates],
                    ];
                }
            }

            $this->indexedRevision = $revision;
        }

        return $this->index[$key] ?? null;
    }

    private function chosenQuality(?array $params): ?string
    {
        foreach (['resolution', 'size', 'image_size', 'quality'] as $key) {
            $value = $params[$key] ?? null;

            if (is_scalar($value) && (string) $value !== '') {
                return strtolower(trim((string) $value));
            }
        }

        return null;
    }

    /**
     * Output tokens held for a chat answer before its real size is known.
     * The hold used to be one token (0.005 credit) against answers that
     * cost 9 to 600, so it never refused or protected anything.
     */
    public const ESTIMATED_LLM_OUTPUT_TOKENS = 2048;

    /**
     * What the text already streamed to the reader is worth, for a run that
     * died before the provider sent its usage. Four characters per token is
     * the usual English/French average; it under-counts CJK and over-counts
     * code, which is acceptable for a floor.
     */
    public function estimateStreamedOutput(string|Model $model, int $characters): CreditCount
    {
        if ($characters <= 0) {
            return new CreditCount(0);
        }

        return $this->calculate((int) ceil($characters / 4), $model, self::OUTPUT);
    }

    public function estimate(string|Model $model, ?int $opt = null, ?array $params = null): CreditCount
    {
        $model = $model instanceof Model ? $model : new Model($model);

        $amount = 1;
        $found = $this->find($model->value);

        if ($found !== null) {
            $entry = $found['model'];

            if (isset($entry['multiplier'])) {
                $amount = $entry['multiplier'];
            } elseif (($entry['type'] ?? null) === 'llm') {
                $amount = self::ESTIMATED_LLM_OUTPUT_TOKENS;
                $opt ??= self::OUTPUT;
            }
        }

        if (($found['model']['type'] ?? null) === 'image') {
            foreach ($found['model']['config']['params'] ?? [] as $field) {
                if (in_array($field['key'], ['num_images', 'num_results', 'num_samples'], true)) {
                    $count = (int) ($params[$field['key']] ?? $field['default'] ?? 1);
                    $amount *= max((int) ($field['min'] ?? 1), min((int) ($field['max'] ?? 10), $count));
                    break;
                }
            }
        }

        // Une vidéo coûte selon sa durée. Le multiplicateur du registre est un
        // forfait sans durée, et son unité n'est pas toujours la seconde (22/09 :
        // Seedance 2.0 facturé 38,8 unités pour 4 s en 480p, réservé 15). Les
        // factures de fal disent combien d'unités vaut une seconde de ce modèle.
        // 25/11, Seedance 2.5 « Modifier » (fal's model page, 11/11): editing forces the duration to the
        // source's, bills the source beside the output, and counts the whole at 0.6. The media input the
        // source video fills says so (`pricing`), so a 8 s retouch is no longer held at the longest 30 s.
        $sourcePricing = self::sourceInputPricing($found['model'] ?? [], $params ?? []);
        $sourceSeconds = self::seconds($params['input_seconds'] ?? null);
        // fal ignores a duration asked beside the video to edit: the source's length wins when it is known.
        $follows = $sourcePricing !== null && ($sourcePricing['output_follows_input'] ?? false);
        $seconds = ($found['model']['type'] ?? null) === 'video'
            ? ($follows ? $sourceSeconds : null)
                ?? self::seconds($params['duration'] ?? null)
                ?? self::longest($found['model'])
            : null;
        // Wan 3.0: fal bills the reference videos' length on top of the output's, at the same rate.
        if ($seconds !== null && ($found['model']['config']['reference_pricing']['video'] ?? null) === 'output_seconds') {
            $seconds += self::referenceVideoSeconds($found['model'], $params ?? [], $seconds);
        }
        if ($seconds !== null) {
            // What fal counts, as fal publishes it -- the seconds asked, or the video's tokens -- before
            // the invoices, which only know the resolutions already billed here (02/10: a 720p Seedance Fast
            // was priced from a 480p one), and with no floor: a 5 s Kling showed the price of 10 s.
            $units = self::falUnits($found, $seconds, $params);
            $perSecond = $units === null ? $this->billedPerSecond($model->value, $this->chosenQuality($params)) : null;
            if ($units !== null) {
                $amount = $units;
            } elseif ($perSecond !== null) {
                $amount = $perSecond * $seconds;
            } elseif (($units = self::unitsFor($found, $seconds)) !== null) {
                // Sans facture encore : jamais moins que le forfait, ni que ce que l'unité de fal compte.
                $amount = max((float) $amount, $units);
            }

            // Every timed price above is linear in seconds; a flat fee (no unit known) stays as it is.
            if ($sourcePricing !== null && ($units !== null || $perSecond !== null)) {
                $amount = self::withSource((float) $amount, $seconds, $sourceSeconds, $sourcePricing);
            }
        } elseif (($found['model']['type'] ?? null) === 'video') {
            // Sans durée à demander (lipsync, bruitages, agrandissement…), le prix suit le média
            // fourni, et fal compte dans ses propres unités (23/09 : Kling lipsync, 1 unité
            // réservée, 10 facturées pour un clip de 5 s). Avec la durée du média fourni
            // (MediaDuration), les factures donnent le prix d'une seconde ; sans elle, d'une génération.
            // Dans l'ordre : le prix d'une seconde appris des factures, l'unité publiée par fal
            // (seconde, minute), le prix d'une génération facturée ici, et, pour un modèle jamais
            // facturé, le prix moyen d'un appel chez fal (app:sync:fal-pricing).
            $input = self::seconds($params['input_seconds'] ?? null);
            $perSecond = $input === null ? null : $this->billedPerInputSecond($model->value);
            // 21/10, Kling 4.0 Edit: fal bills the source plus the output,
            // so a source second counts more than one unit.
            $amount = max((float) $amount, ($perSecond === null ? null : $perSecond * $input)
                ?? ($input === null ? null : (isset($found['model']['fal_units_per_second'])
                    ? self::falUnits($found, $input, $params)
                    : self::unitsFor($found, $input)))
                ?? $this->billedPerGeneration($model->value)
                ?? (float) ($found['model']['fal_pricing']['call_units'] ?? 0));
        }

        $cost = $this->calculate($amount, $model, $opt, $params);
        $extra = (float) $this->referenceExtra($model, $params)->value;

        return $extra > 0 ? new CreditCount((float) $cost->value + $extra) : $cost;
    }

    /** The type of the rate that prices references beyond those a model includes (config.reference_pricing). */
    public const REFERENCE = 'reference';

    /**
     * What a reference endpoint bills beyond what it includes, from what is sent (09/11, fal):
     * Hailuo H3, each picture past the fifth; H3 Max, each 1,000 reference tokens past 4,096,
     * prorated, where a picture counts by its shape (1,024 when square, or for a link, whose size
     * is unknown), a sound 80 per second (15 s, fal's longest, when unreadable) and a start or end
     * frame the output canvas. A reference video counts fal's one figure, a 16:9 clip at 24 fps, per
     * second of the clip (unreadable, or a link: the output's length), never past the output's length.
     * The figures are the card's `reference_pricing`, the price its `reference` rate.
     */
    public function referenceExtra(string|Model $model, ?array $params): CreditCount
    {
        $found = $this->find($model instanceof Model ? $model->value : $model);
        $pricing = $found['model']['config']['reference_pricing'] ?? null;
        if (!is_array($pricing) || $params === null) {
            return new CreditCount(0);
        }

        $units = 0.0;
        $sent = false;
        foreach ($found['model']['config']['media_inputs'] ?? [] as $input) {
            $kind = explode('/', (string) (($input['mime'] ?? [])[0] ?? ''))[0];
            foreach (self::sentMedia($params, (string) ($input['key'] ?? ''), (int) ($input['limit'] ?? 1)) as $item) {
                $sent = true;
                $units += match ($kind) {
                    'image' => self::imageUnits($pricing, $item),
                    'audio' => (float) ($pricing['audio_per_second'] ?? 0)
                        * (($item instanceof UploadedFileInterface ? MediaDuration::ofInputs(['media_audio' => $item]) : null) ?? 15.0),
                    'video' => self::videoTokensPerSecond($pricing, $params) * self::clipSeconds($found['model'], $params, $item),
                    default => 0.0,
                };
            }
        }
        if (!$sent) {
            return new CreditCount(0);
        }

        if (($pricing['frame'] ?? null) === 'canvas') {
            $frames = !empty($params['frame_urls']) ? $params['frame_urls'] : ($params['frames'] ?? []);
            $count = min(count(is_array($frames) ? $frames : [$frames]), (int) ($found['model']['config']['frames']['limit'] ?? 0));
            $units += $count * self::canvasTokens($found['model'], $params);
        }

        $over = max(0.0, $units - (float) ($pricing['free'] ?? 0));

        return new CreditCount($over / max(1.0, (float) ($pricing['per'] ?? 1)) * $this->referenceRate($model));
    }

    /** The credits of one billed reference unit: the admin's rate, else the catalogue's default. */
    public function referenceRate(string|Model $model): float
    {
        $found = $this->find($model instanceof Model ? $model->value : $model);
        foreach ($found['model']['rates'] ?? [] as $rate) {
            if (($rate['type'] ?? null) === self::REFERENCE) {
                return (float) ($this->rates[$rate['key']] ?? $rate['default'] ?? 0);
            }
        }

        return 0.0;
    }

    /**
     * The length of the reference videos sent, each read from the file; one
     * whose length cannot be read counts as long as the output, never less.
     */
    private static function referenceVideoSeconds(array $model, array $params, float $output): float
    {
        $seconds = 0.0;
        foreach ($model['config']['media_inputs'] ?? [] as $input) {
            if (explode('/', (string) (($input['mime'] ?? [])[0] ?? ''))[0] !== 'video') {
                continue;
            }
            foreach (self::sentMedia($params, (string) ($input['key'] ?? ''), (int) ($input['limit'] ?? 1)) as $item) {
                $seconds += MediaDuration::ofInputs(['media_video' => $item]) ?? $output;
            }
        }

        return $seconds;
    }

    /**
     * The files sent for one zone, as many as VideoService sends. Only the
     * uploads (`media_<key>`): since #404 a URL a client puts on the zone's own
     * key never reaches fal, so it is not billed either.
     */
    private static function sentMedia(array $params, string $key, int $limit): array
    {
        if ($key === '') {
            return [];
        }
        $sent = [];
        $value = $params['media_' . $key] ?? [];
        foreach (is_array($value) ? $value : [$value] as $item) {
            if ($item instanceof UploadedFileInterface) {
                $sent[] = $item;
            }
        }

        return array_slice($sent, 0, max(1, $limit));
    }

    /** A picture's units: fal's figure for the first shape it does not exceed (long side / short side). */
    private static function imageUnits(array $pricing, mixed $item): float
    {
        $size = false;
        if ($item instanceof UploadedFileInterface) {
            $stream = $item->getStream();
            $size = @getimagesizefromstring((string) $stream);
            if ($stream->isSeekable()) {
                $stream->rewind();
            }
        }
        $shapes = (array) ($pricing['image_by_ratio'] ?? []);
        if (!is_array($size) || $size[0] <= 0 || $size[1] <= 0 || $shapes === []) {
            return (float) ($pricing['image'] ?? 1);
        }

        $ratio = max($size[0], $size[1]) / min($size[0], $size[1]);
        ksort($shapes, SORT_NUMERIC);
        foreach ($shapes as $limit => $tokens) {
            if ($ratio <= (float) $limit + 0.01) {
                return (float) $tokens;
            }
        }

        return (float) end($shapes);
    }

    /** A reference video's tokens per second at the resolution chosen, else the most of those listed. */
    private static function videoTokensPerSecond(array $pricing, array $params): float
    {
        $figures = array_change_key_case((array) ($pricing['video_per_second'] ?? []), CASE_UPPER);
        $chosen = strtoupper(trim((string) ($params['resolution'] ?? '')));

        return (float) ($figures[$chosen] ?? ($figures === [] ? 0 : max($figures)));
    }

    /** A clip's seconds fal counts: its length, read when uploaded, else the output's; capped by the output's. */
    private static function clipSeconds(array $model, array $params, mixed $item): float
    {
        $output = self::seconds($params['duration'] ?? null) ?? self::longest($model) ?? 15.0;
        $clip = $item instanceof UploadedFileInterface ? MediaDuration::ofInputs(['media_video' => $item]) : null;

        return min($clip ?? $output, $output);
    }

    /** (output width / 32) x (output height / 32): the resolution chosen, else the highest offered; 16:9 unless chosen. */
    private static function canvasTokens(array $model, array $params): float
    {
        $heights = [];
        foreach ($model['config']['params'] ?? [] as $field) {
            if (($field['key'] ?? null) === 'resolution') {
                foreach ($field['options'] ?? [] as $option) {
                    $heights[] = (int) preg_replace('/\D/', '', (string) ($option['value'] ?? ''));
                }
            }
        }
        $short = (int) preg_replace('/\D/', '', (string) ($params['resolution'] ?? '')) ?: ($heights === [] ? 720 : max($heights));
        $ratio = preg_match('/^(\d+):(\d+)$/', (string) ($params['aspect_ratio'] ?? ''), $m) && (int) $m[1] > 0 && (int) $m[2] > 0
            ? max((int) $m[1], (int) $m[2]) / min((int) $m[1], (int) $m[2]) : 16 / 9;

        return ($short / 32) * ($short * $ratio / 32);
    }

    /**
     * The pricing rule of the media input the source video fills (`pricing` on the card's input), for a
     * request that brings one: Seedance 2.5 « Modifier » follows the source's length and bills it at 0.6.
     * Null without a source video, or when its input prices nothing special.
     *
     * @return array{output_follows_input?:bool,bills_input?:bool,factor?:float}|null
     */
    private static function sourceInputPricing(array $model, array $params): ?array
    {
        $given = array_filter(
            ['source_video_id', 'source_video_url', 'source_video_object_key'],
            fn ($key) => trim((string) ($params[$key] ?? '')) !== ''
        ) !== [];
        $target = trim((string) ($params['source_video_target'] ?? 'media:video')) ?: 'media:video';

        foreach ($model['config']['media_inputs'] ?? [] as $input) {
            $key = (string) ($input['key'] ?? $input['field'] ?? '');
            $fills = ($given && in_array($target, [$key, 'media:' . $key], true)) || !empty($params['media_' . $key]);
            if ($key !== '' && $fills && is_array($input['pricing'] ?? null)) {
                return $input['pricing'];
            }
        }

        return null;
    }

    /**
     * The source's seconds join the output's (fal bills both), then the factor fal applies to a video given.
     * A source of unknown length (unreadable, or not on the CDN) is held as long as the output: the worst case,
     * never below what the longest duration alone reserved.
     *
     * @param array{bills_input?:bool,factor?:float} $pricing
     */
    private static function withSource(float $amount, float $seconds, ?float $sourceSeconds, array $pricing): float
    {
        if ($pricing['bills_input'] ?? false) {
            $amount *= ($seconds + ($sourceSeconds ?? $seconds)) / $seconds;
        }

        return $amount * (float) ($pricing['factor'] ?? 1);
    }

    /**
     * La plus longue durée que le modèle propose : le vrai pire cas d'une durée
     * « Auto » ou pas encore choisie. Sans elle, l'estimation retombait sur le prix
     * moyen d'un appel chez fal (01/10 : 108 441 crédits pour Seedance 2.0, dont
     * 15 s coûtent 5 006). Null pour un modèle sans durée à demander.
     */
    private static function longest(array $model): ?float
    {
        foreach ($model['config']['params'] ?? [] as $field) {
            if (($field['key'] ?? null) === 'duration') {
                $values = array_filter(array_map(fn ($option) => self::seconds($option['value'] ?? null), $field['options'] ?? []));
                $max = self::seconds($field['max'] ?? null);

                return $values === [] ? $max : max($values);
            }
        }

        return null;
    }

    /** The settings that may name a rate's tier (StudioModels prices them in the Studio). */
    public const TIERED = ['resolution', 'size', 'image_size', 'quality', 'rendering_speed'];

    /** « 4 », 4 ou « 8s » : la durée en secondes ; « auto » ou rien : inconnue. */
    private static function seconds(mixed $value): ?float
    {
        return is_scalar($value) && preg_match('/^\s*(\d+(?:\.\d+)?)\s*s?\s*$/i', (string) $value, $m) && (float) $m[1] > 0
            ? (float) $m[1] : null;
    }

    /**
     * Combien d'unités facturées vaut une durée, selon l'unité publiée par fal (sinon celle
     * du registre) : « seconds », « 5 seconds », « minutes ». Null pour une unité sans
     * rapport simple avec la durée (vidéo, jetons, « units », secondes de calcul).
     */
    /**
     * The units fal bills for a video of $seconds, from the unit fal publishes (app:sync:fal-pricing):
     * its seconds or minutes, or its tokens -- Seedance counts height × width × seconds × 24 / 1024,
     * per thousand or per million (fal's page, 02/10; 4 s at 480p: 38,88 thousand, billed 38,8). The
     * resolution is the one asked, else the model's default, else 720p (fal's default). Null otherwise.
     */
    private static function falUnits(array $found, float $seconds, ?array $params): ?float
    {
        // Where fal's « second » is a second at its lowest resolution (12/10, Wan 3.0: 4 units for 2 s at
        // 720p), the catalogue says how many units a second counts at each resolution; unknown: the most.
        $scale = $found['model']['fal_units_per_second'] ?? null;
        if (is_array($scale) && $scale !== []) {
            $defaults = array_column($found['model']['config']['params'] ?? [], 'default', 'key');
            $resolution = strtolower(trim((string) ($params['resolution'] ?? $defaults['resolution'] ?? '')));

            return $seconds * (float) ($scale[$resolution] ?? max($scale));
        }

        $unit =strtolower(trim((string) ($found['model']['fal_pricing']['unit'] ?? '')));
        if (preg_match('/^(\d+(?:\.\d+)?)?\s*(k|m)?\s*tokens?$/', $unit, $m)) {
            $per = ($m[1] !== '' ? (float) $m[1] : 1.0) * match ($m[2] ?? '') { 'k' => 1000, 'm' => 1_000_000, default => 1 };
            $defaults = array_column($found['model']['config']['params'] ?? [], 'default', 'key');
            $height = (int) preg_replace('/\D/', '', strtolower((string) ($params['resolution'] ?? $defaults['resolution'] ?? '720p')));
            $height = match (true) { $height === 4 => 2160, $height === 2 => 1440, $height > 0 => $height, default => 720 };
            // The 16:9 frame fal renders, its width a multiple of 32 (480p: 864 × 480).
            $width = (int) ceil($height * 16 / 9 / 32) * 32;

            return $per > 0 ? $height * $width * $seconds * 24 / 1024 / $per : null;
        }

        return match (true) {
            in_array($unit, ['second', 'seconds'], true) => $seconds,
            (bool) preg_match('/^(\d+(?:\.\d+)?)\s*seconds?$/', $unit, $n) && (float) $n[1] > 0 => ceil($seconds / (float) $n[1]),
            in_array($unit, ['minute', 'minutes'], true) => $seconds / 60,
            default => null,
        };
    }

    private static function unitsFor(array $found, float $seconds): ?float
    {
        $unit = $found['model']['fal_pricing']['unit'] ?? null;
        foreach ($unit === null ? $found['model']['rates'] ?? $found['service']['rates'] ?? [] : [] as $rate) {
            if (empty($rate['type'])) { $unit = $rate['unit'] ?? null; break; }
        }
        $unit = strtolower(trim((string) $unit));

        return match (true) {
            in_array($unit, ['second', 'seconds'], true) => $seconds,
            (bool) preg_match('/^(\d+(?:\.\d+)?)\s*seconds?$/', $unit, $m) && (float) $m[1] > 0 => ceil($seconds / (float) $m[1]),
            in_array($unit, ['minute', 'minutes'], true) => $seconds / 60,
            default => null,
        };
    }

    /**
     * Le plus haut « unités facturées par seconde » des dernières vidéos réussies
     * de ce modèle, au même palier si possible. Le plus haut, pour réserver assez.
     *
     * ponytail: parcourt les vidéos par l'index `discr` ; un index
     * (discr, model, created_at) quand elles se comptent en centaines de milliers.
     * Un palier jamais facturé reprend le plus haut des autres, qui peut être plus bas.
     */
    private function billedPerSecond(string $model, ?string $quality): ?float
    {
        $key = $model . "\n" . $quality;
        if (array_key_exists($key, $this->perSecond)) { return $this->perSecond[$key]; }

        $any = null;
        $same = null;
        foreach ($this->billedVideos($model) as $row) {
            $params = json_decode((string) $row['request_params'], true);
            $meta = json_decode((string) $row['meta'], true);
            $units = (float) ($meta['falai_billable_units'] ?? 0);
            $seconds = self::seconds(is_array($params) ? ($params['duration'] ?? null) : null);
            if ($units <= 0 || $seconds === null) { continue; }
            $any = max($any ?? 0.0, $units / $seconds);
            if ($quality !== null && $this->chosenQuality($params) === $quality) { $same = max($same ?? 0.0, $units / $seconds); }
        }

        return $this->perSecond[$key] = $same ?? $any;
    }

    /** Le plus haut nombre d'unités facturées pour une génération, parmi les dernières vidéos réussies du modèle. */
    private function billedPerGeneration(string $model): ?float
    {
        $units = array_map(fn ($row) => (float) (json_decode((string) $row['meta'], true)['falai_billable_units'] ?? 0), $this->billedVideos($model));
        $max = $units === [] ? 0.0 : max($units);

        return $max > 0 ? $max : null;
    }

    /** Le plus haut « unités facturées par seconde de vidéo fournie » des dernières vidéos réussies du modèle. */
    private function billedPerInputSecond(string $model): ?float
    {
        $max = null;
        foreach ($this->billedVideos($model) as $row) {
            $meta = json_decode((string) $row['meta'], true);
            $units = (float) ($meta['falai_billable_units'] ?? 0);
            $seconds = self::seconds($meta['input_seconds'] ?? null);
            if ($units > 0 && $seconds !== null) { $max = max($max ?? 0.0, $units / $seconds); }
        }

        return $max;
    }

    /**
     * Les 50 dernières vidéos réussies du modèle, avec leurs réglages et leur facture fal.
     *
     * @return list<array{request_params:?string,meta:?string}>
     */
    private function billedVideos(string $model): array
    {
        if (array_key_exists($model, $this->videos)) { return $this->videos[$model]; }
        if ($this->db === null) { return $this->videos[$model] = []; }

        try {
            return $this->videos[$model] = $this->db->fetchAllAssociative(
                "SELECT request_params, meta FROM library_item WHERE discr = 'video' AND model = ? AND state IN (3, 6) ORDER BY created_at DESC LIMIT 50",
                [$model]
            );
        } catch (\Throwable) {
            // Sans historique lisible, l'estimation garde son repli : elle ne doit jamais empêcher de générer.
            return $this->videos[$model] = [];
        }
    }

    public function estimateChat(string|Model $model, int $inputCharacters, int $toolRounds = 0): CreditCount
    {
        $rounds = max(0, min(8, $toolRounds));
        // Include instructions/catalogue and the repeated context of tool rounds.
        // This is a reservation estimate, never the amount finally billed.
        $inputTokens = min(128000, 6000 + (int) ceil(max(0, $inputCharacters) / 3));
        $totalInput = $inputTokens * ($rounds + 1) + 15000 * $rounds * ($rounds + 1) / 2;
        $input = $this->calculate((int) $totalInput, $model, self::INPUT);
        $output = $this->calculate(self::ESTIMATED_LLM_OUTPUT_TOKENS * ($rounds + 1), $model, self::OUTPUT);
        return new CreditCount((float) ($input->value ?? 0) + (float) ($output->value ?? 0));
    }

    /**
     * Tranche de crédits réservée pour une demande agentique, calculée par le
     * système à partir des tarifs publiés de la capacité (crédits par jeton,
     * par appel de recherche, par minute de conteneur). Même heuristique que
     * estimateChat : personne ne saisit ce montant, personne ne le voit. Une
     * réservation, jamais le montant facturé.
     *
     * @param array<string,mixed> $credits tarifs du profil publié
     */
    public static function estimateAgentMission(array $credits, int $inputCharacters, bool $container, int $toolRounds = 8): float
    {
        $rounds = max(0, min(8, $toolRounds));
        $inputTokens = min(128000, 6000 + (int) ceil(max(0, $inputCharacters) / 3));
        $totalInput = $inputTokens * ($rounds + 1) + 15000 * $rounds * ($rounds + 1) / 2;
        // Le contexte relu d'un tour à l'autre est en cache : seul ce qui est
        // nouveau (la demande, puis ce que chaque tour ajoute) s'écrit au prix
        // plein ; le reste se relit au prix du cache (24/09 : 1599 estimés
        // pour 44 à 154 réels sans ce calcul).
        $fresh = $inputTokens + 15000 * $rounds;
        $inputCost = isset($credits['cached_input'])
            ? $fresh * (float) ($credits['cache_write_5m'] ?? $credits['input'] ?? 0) + ($totalInput - $fresh) * (float) $credits['cached_input']
            : $totalInput * (float) ($credits['input'] ?? 0);
        $amount = $inputCost
            + self::ESTIMATED_LLM_OUTPUT_TOKENS * ($rounds + 1) * (float) ($credits['output'] ?? 0)
            + $rounds * (float) ($credits['web_search'] ?? 0)
            // ponytail: 5 minutes = le minimum facturé par session de conteneur.
            + ($container ? 5 * (float) ($credits['sandbox'] ?? 0) : 0);
        return round(max($amount, 0.0001), 6);
    }

    private function calculateBitMask(): void
    {
        $this->bitmask =
            self::INPUT
            | self::OUTPUT
            | self::SIZE_256x256
            | self::SIZE_512x512
            | self::SIZE_1024x1024
            | self::SIZE_1024x1792
            | self::SIZE_1792x1024
            | self::QUALITY_SD
            | self::QUALITY_SD
            | self::QUALITY_HD
            | self::IMAGE;
    }
}
