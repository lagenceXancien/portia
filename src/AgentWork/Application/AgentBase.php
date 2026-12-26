<?php

declare(strict_types=1);

namespace AgentWork\Application;

use Ai\Domain\ValueObjects\Model;
use AgentWork\Domain\MissionException;
use AgentWork\Domain\Provider;
use AgentWork\Infrastructure\Anthropic\Profile;
use AgentWork\Infrastructure\RuntimeProfile;
use Rag\Application\Security\ApprovedKnowledgeModelPolicy;
use User\Domain\Entities\UserEntity;

/**
 * What every Claude Agent made in a workspace should be able to do, whatever its job (B1, 25/12): a terminal and the
 * web, Word, Excel, PowerPoint and PDF, copies of itself for the big works, and a stronger model to ask when its own
 * is an economical one. The administration says what is missing, and puts it there at once.
 */
final class AgentBase
{
    public const SKILLS = ['docx', 'xlsx', 'pptx', 'pdf'];
    /** The strongest of the family that Agents run on every day. */
    public const ADVISOR = 'claude-opus-5-6';

    public function __construct(
        private AgentComposition $composition,
        private AgentManagedResources $resources,
        private AgentSkills $skills,
        private RuntimeProfile $runtime,
        private ?MissionApprovalReviewer $reviewer = null,
    ) {
    }

    /** @return list<string> environment, terminal, skill_docx…, helpers, advisor, unavailable, reviewer */
    public function missing(): array
    {
        $base = $this->base();
        $known = $this->composition->resources();
        $given = array_values(array_intersect_key($known, array_flip($base['resources'])));
        $skills = array_column(array_column(self::ofKind($given, 'skill'), 'value'), 'skill_id');
        $lacking = array_values(array_diff(self::SKILLS, $skills));
        $team = array_column(array_column(self::ofKind($given, 'collaborator'), 'value'), 'type');
        $missing = array_filter([
            'environment' => !isset($known[$base['environment']]),
            'terminal' => self::ofKind($given, 'native_tool') === [],
            'helpers' => array_diff($team, ['advisor']) === [],
            'advisor' => $this->hasEconomicalModel() && !in_array('advisor', $team, true),
            'unavailable' => count($given) < count(array_unique($base['resources'])),
            'reviewer' => $this->reviewer !== null && !$this->reviewer->isReady(),
        ]);

        return [
            ...array_keys($missing),
            ...array_map(static fn (string $id): string => 'skill_' . $id, $lacking),
        ];
    }

    /** Puts there what is missing and that we can add; what an administrator chose besides stays. */
    public function complete(UserEntity $user): void
    {
        $this->skills->importAnthropicSkills($user);
        $this->helper($user, ['type' => 'self'], 'Copie de l’Agent', 'Prend une partie d’un gros travail.');
        $isApproved = (new ApprovedKnowledgeModelPolicy())->allows(new Model(self::ADVISOR));
        if ($this->hasEconomicalModel() && $isApproved) {
            $advisor = ['type' => 'advisor', 'model' => self::ADVISOR];
            $this->helper($user, $advisor, 'Conseiller', 'Un modèle plus fort, consulté avant un choix difficile.');
        }

        $known = $this->composition->resources();
        $claude = array_filter($known, static fn (array $one): bool => $one['provider'] === Provider::ANTHROPIC);
        $base = $this->base();
        $environment = $base['environment'];
        if (!isset($known[$environment])) {
            $environment = self::ofKind($claude, 'environment')[0]['id'] ?? null;
        }
        if ($environment === null) {
            throw new MissionException('agent_environment_required', 422);
        }
        $kept = array_values(array_filter($base['resources'], static fn (string $id): bool => isset($known[$id])));
        $given = array_intersect_key($known, array_flip($kept));
        $added = [];
        if (self::ofKind($given, 'native_tool') === []) {
            $added[] = self::ofKind($claude, 'native_tool')[0]['id'] ?? null;
        }
        $wanted = [['skill', 'skill_id', self::SKILLS], ['collaborator', 'type', ['self', 'advisor']]];
        foreach ($wanted as [$kind, $key, $names]) {
            $there = array_column(array_column(self::ofKind($given, $kind), 'value'), $key);
            foreach (array_diff($names, $there) as $name) {
                $found = array_filter(self::ofKind($claude, $kind), static fn (array $one): bool =>
                    ($one['value'][$key] ?? '') === $name && !empty($one['managed_id']));
                $added[] = array_values($found)[0]['id'] ?? null;
            }
        }
        $all = (array) $this->runtime->get('client_base', []);
        $all[Provider::ANTHROPIC] = [
            'environment' => $environment, 'resources' => [...$kept, ...array_values(array_filter($added))],
        ];
        $this->runtime->configure('client_base', $all, (string) $user->getId());
    }

    /** @return array{environment:string,resources:list<string>} */
    private function base(): array
    {
        $base = ((array) $this->runtime->get('client_base', []))[Provider::ANTHROPIC] ?? [];

        return [
            'environment' => (string) ($base['environment'] ?? ''),
            'resources' => array_values($base['resources'] ?? []),
        ];
    }

    private function hasEconomicalModel(): bool
    {
        foreach ($this->runtime->catalogue() as $model) {
            $isClaude = Provider::profile($this->runtime->model($model)) === Provider::ANTHROPIC;
            if ($isClaude && Profile::strength($model) < Profile::strength(self::ADVISOR)) {
                return true;
            }
        }

        return false;
    }

    /** One of its helpers, once: a second press finds it already there. */
    private function helper(UserEntity $user, array $definition, string $name, string $description): void
    {
        foreach ($this->resources->all($user) as $one) {
            if ($one['kind'] === 'collaborator' && ($one['definition']['type'] ?? '') === $definition['type']) {
                return;
            }
        }
        $this->resources->save($user, [
            'kind' => 'collaborator', 'provider' => Provider::ANTHROPIC, 'name' => $name,
            'description' => $description, 'definition' => $definition,
        ], 'agent-base:' . $definition['type']);
    }

    /** @return list<array<string,mixed>> */
    private static function ofKind(array $resources, string $kind): array
    {
        return array_values(array_filter($resources, static fn (array $one): bool => $one['kind'] === $kind));
    }
}
