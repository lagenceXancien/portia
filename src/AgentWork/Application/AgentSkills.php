<?php
declare(strict_types=1);

namespace AgentWork\Application;

use AgentWork\Domain\{MissionException, Provider};
use AgentWork\Infrastructure\Anthropic\ManagedAgentsClient;
use AgentWork\Infrastructure\Persistence\MissionStore;
use Shared\Infrastructure\FileSystem\FileRemovalPurpose;
use Shared\Infrastructure\FileSystem\PrivateStorageInterface;
use Shared\Infrastructure\FileSystem\SafeFileRemover;
use User\Domain\Entities\UserEntity;

/**
 * One SKILL.md folder, uploaded once by an administrator and published at every
 * configured engine (decided 27/09: skills are platform-wide, for Claude and OpenAI).
 * The resource keeps one pinned reference per engine; nothing is copied by hand.
 *
 * Claude loads a skill uploaded to its Skills API. OpenAI's Agents API does not use
 * /v1/skills (accepted, then ignored, seen 27/09): the folder is written into each
 * session's sandbox and declared in `environment.capability_directories`.
 */
final class AgentSkills
{
    private const MAX_ZIP = 20 * 1024 * 1024;
    private const MAX_UNZIPPED = 25 * 1024 * 1024;
    private const MAX_FILES = 500;
    /** OpenAI's sandbox takes inline files: 50 per session, 5 MB each, 10 MB in all (inputs included). */
    private const SANDBOX_FILES = 40;
    private const SANDBOX_FILE = 5 * 1024 * 1024;
    private const SANDBOX_TOTAL = 8 * 1024 * 1024;
    public const SANDBOX_ROOT = '/workspace/skills';

    public function __construct(private MissionStore $store, private AgentManagedResources $resources,
        private ManagedAgentsClient $claude, private PrivateStorageInterface $storage) {}

    /**
     * @return array<string,mixed> the saved resource, plus `failures` for the engines that refused it
     */
    public function upload(UserEntity $user, string $zip, string $key, ?string $resourceId = null, ?int $revision = null): array
    {
        $manifest = self::manifest($zip);
        $previous = $resourceId !== null ? $this->resources->read($user, $resourceId) : null;
        if ($previous !== null && ($previous['kind'] !== 'skill' || !isset($previous['definition']['targets']))) { throw new MissionException('skill_upload_requires_uploaded_skill', 422); }
        // Both engines keep the first upload's name for every later version.
        if ($previous !== null && $previous['definition']['name'] !== $manifest['name']) { throw new MissionException('skill_name_changed', 422); }

        $journal = $this->store->create('skill_upload', 'platform', (string) $user->getId(), $user->getId() . ':' . $key,
            ['sha256' => $manifest['sha256'], 'targets' => []], status: 'pending');
        if ($journal['payload']['sha256'] !== $manifest['sha256']) { throw new MissionException('idempotency_payload_mismatch', 409); }
        if (isset($journal['payload']['resource'])) { return $journal['payload']['resource']; }

        $failures = [];
        foreach ([Provider::ANTHROPIC, Provider::OPENAI] as $provider) {
            if (isset($journal['payload']['targets'][$provider])) { continue; }
            if ($provider === Provider::ANTHROPIC && !$this->claude->configured()) { $failures[$provider] = 'provider_not_configured'; continue; }
            $skillId = $previous['definition']['targets'][$provider]['skill_id'] ?? null;
            try {
                // ponytail: a crash between the provider's answer and this save leaves an orphan skill there; harmless, retried as a new one.
                $journal['payload']['targets'][$provider] = $this->publish($provider, $zip, $skillId);
                $journal = $this->store->save($journal);
            } catch (MissionException $e) {
                $failures[$provider] = $e->reason;
            }
        }
        $targets = $journal['payload']['targets'];
        if ($targets === []) { throw new MissionException('skill_upload_failed', 502, json_encode($failures)); }

        $input = ['kind' => 'skill', 'provider' => 'all', 'name' => $previous['name'] ?? $manifest['name'], 'description' => $manifest['description'],
            'workspace_ids' => [], 'status' => $previous === null ? true : (bool) $previous['status'], 'revision' => $revision,
            'definition' => ['name' => $manifest['name'], 'sha256' => $manifest['sha256'], 'targets' => $targets]];
        $resource = $this->resources->save($user, $input, 'skill:' . $key, $resourceId) + ['failures' => $failures];
        $journal['payload']['resource'] = $resource;
        $journal['status'] = 'done';
        $this->store->save($journal);
        return $resource;
    }

    /**
     * Anthropic's own document skills, pinned to their current version. OpenAI lists
     * none through its API (checked 27/09), so there is nothing to add on that side.
     *
     * @return list<array<string,mixed>> the skills added; those already listed are left alone
     */
    public function importAnthropicSkills(UserEntity $user): array
    {
        $known = [];
        foreach ($this->resources->all($user) as $resource) {
            if ($resource['kind'] === 'skill' && ($resource['definition']['type'] ?? '') === 'anthropic') { $known[$resource['definition']['skill_id']] = true; }
        }
        $added = [];
        foreach ($this->claude->pages('/skills', ['source' => 'anthropic']) as $skill) {
            $id = (string) ($skill['id'] ?? '');
            $version = (string) ($skill['latest_version_id'] ?? '');
            if ($id === '' || $version === '' || isset($known[$id])) { continue; }
            [$name, $description] = self::ANTHROPIC_SKILLS[$id] ?? [$skill['display_name'] ?? $id, ''];
            $added[] = $this->resources->save($user, ['kind' => 'skill', 'provider' => Provider::ANTHROPIC, 'name' => $name, 'description' => $description,
                'definition' => ['type' => 'anthropic', 'skill_id' => $id, 'version' => $version]], 'anthropic-skill:' . $id . ':' . $version);
        }
        return $added;
    }

    private const ANTHROPIC_SKILLS = [
        'docx' => ['Word (docx)', 'Créer, lire et modifier des documents Word.'],
        'xlsx' => ['Excel (xlsx)', 'Créer, lire et modifier des classeurs, formules et graphiques compris.'],
        'pptx' => ['PowerPoint (pptx)', 'Créer et modifier des présentations.'],
        'pdf' => ['PDF', 'Lire, remplir, fusionner et produire des PDF.'],
    ];

    /** The pinned reference each engine expects in its agent or environment. */
    private function publish(string $provider, string $zip, ?string $skillId): array
    {
        if ($provider === Provider::ANTHROPIC) {
            $skill = $this->claude->uploadSkill($zip, $skillId);
            // A new skill answers with its latest version; a new version answers with itself.
            $version = $skillId === null ? ($skill['latest_version_id'] ?? null) : ($skill['id'] ?? null);
            if (!is_string($version) || $version === '') { throw new MissionException('skill_version_missing', 502); }
            return ['type' => 'custom', 'skill_id' => (string) ($skillId ?? $skill['id']), 'version' => $version];
        }
        // OpenAI: kept here, written into each session's sandbox (sandboxEnvironment).
        $files = self::files($zip);
        if (count($files) > self::SANDBOX_FILES || max(array_map('strlen', $files)) > self::SANDBOX_FILE || array_sum(array_map('strlen', $files)) > self::SANDBOX_TOTAL) {
            throw new MissionException('skill_too_large_for_openai_sandbox', 422);
        }
        $sha = hash('sha256', $zip);
        $this->storage->write(self::archive($sha), $zip);
        return ['type' => 'sandbox', 'name' => self::manifest($zip)['name'], 'archive' => $sha, 'version' => substr($sha, 0, 12)];
    }

    /**
     * Turns the environment's sandbox skills into inline files under SANDBOX_ROOT,
     * the way the Agents API discovers them. Other entries are left as they are.
     *
     * @return array<string,mixed> the environment to send
     */
    public function sandboxEnvironment(array $environment): array
    {
        $kept = [];
        foreach ($environment['skills'] ?? [] as $skill) {
            if (($skill['type'] ?? '') !== 'sandbox') { $kept[] = $skill; continue; }
            if (!is_string($skill['archive'] ?? null) || !preg_match('/^[a-f0-9]{64}$/D', $skill['archive'])) { throw new MissionException('invalid_skill_reference', 422); }
            foreach (self::files($this->storage->read(self::archive($skill['archive']))) as $path => $bytes) {
                // The archive's own top folder is replaced by the skill's name.
                $environment['files'][] = ['type' => 'inline', 'path' => self::SANDBOX_ROOT . '/' . $skill['name'] . '/' . substr($path, strpos($path, '/') + 1), 'data' => base64_encode($bytes)];
            }
            $environment['capability_directories'] = [self::SANDBOX_ROOT];
        }
        if ($kept === []) { unset($environment['skills']); } else { $environment['skills'] = $kept; }
        return $environment;
    }

    private static function archive(string $sha): string { return 'agent-skills/' . $sha . '.zip'; }

    /** @return array<string,string> path inside the archive => bytes, folders and macOS metadata left out */
    private static function files(string $zip): array
    {
        $remover = new SafeFileRemover();
        $file = $remover->temporaryFile('skill');
        file_put_contents($file, $zip);
        $archive = new \ZipArchive();
        try {
            if ($archive->open($file, \ZipArchive::RDONLY) !== true) { throw new MissionException('invalid_skill_archive', 422); }
            $files = [];
            for ($i = 0; $i < $archive->numFiles; $i++) {
                $name = str_replace('\\', '/', (string) $archive->getNameIndex($i));
                if (str_ends_with($name, '/') || str_starts_with($name, '__MACOSX/')) { continue; }
                $files[$name] = (string) $archive->getFromIndex($i);
            }
            return $files;
        } finally {
            $archive->close();
            $remover->removeFile($file, FileRemovalPurpose::TEMPORARY);
        }
    }

    /**
     * Reads the archive as both engines will: one top-level folder holding SKILL.md,
     * whose front matter gives the skill's name and description.
     *
     * @return array{name:string, description:string, sha256:string}
     */
    public static function manifest(string $zip): array
    {
        if (strlen($zip) > self::MAX_ZIP || !str_starts_with($zip, 'PK')) { throw new MissionException('invalid_skill_archive', 422); }
        $remover = new SafeFileRemover();
        $file = $remover->temporaryFile('skill');
        file_put_contents($file, $zip);
        $archive = new \ZipArchive();
        try {
            if ($archive->open($file, \ZipArchive::RDONLY) !== true) { throw new MissionException('invalid_skill_archive', 422); }
            // An empty archive lacks its SKILL.md folder: it is not « too many files ».
            if ($archive->numFiles < 1) { throw new MissionException('skill_archive_needs_one_folder_with_skill_md', 422); }
            if ($archive->numFiles > self::MAX_FILES) { throw new MissionException('skill_archive_file_limit', 422); }
            $roots = []; $size = 0; $skill = null;
            for ($i = 0; $i < $archive->numFiles; $i++) {
                $stat = $archive->statIndex($i);
                $name = str_replace('\\', '/', (string) $stat['name']);
                if ($name === '' || str_starts_with($name, '/') || preg_match('#(^|/)\.\.(/|$)#', $name) || str_starts_with($name, '__MACOSX/')) {
                    if (str_starts_with($name, '__MACOSX/')) { continue; }
                    throw new MissionException('invalid_skill_archive', 422);
                }
                $parts = explode('/', $name);
                $roots[$parts[0]] = true;
                $size += (int) $stat['size'];
                if (count($parts) === 2 && strcasecmp($parts[1], 'SKILL.md') === 0) { $skill = $i; }
            }
            if (count($roots) !== 1 || $skill === null) { throw new MissionException('skill_archive_needs_one_folder_with_skill_md', 422); }
            if ($size > self::MAX_UNZIPPED) { throw new MissionException('skill_archive_too_large', 422); }
            $text = (string) $archive->getFromIndex($skill);
        } finally {
            $archive->close();
            $remover->removeFile($file, FileRemovalPurpose::TEMPORARY);
        }
        if (!preg_match('/\A\xEF?\xBB?\xBF?---\R(.*?)\R---/s', $text, $front)) { throw new MissionException('skill_front_matter_missing', 422); }
        $field = static fn (string $key): string => preg_match('/^' . $key . ':[ \t]*(.+)$/m', $front[1], $m) ? trim(trim($m[1]), '"\'') : '';
        $name = $field('name');
        $description = $field('description');
        if (!preg_match('/^[a-z0-9][a-z0-9-]{0,63}$/D', $name)) { throw new MissionException('skill_name_invalid', 422); }
        if ($description === '' || mb_strlen($description) > 1000) { throw new MissionException('skill_description_invalid', 422); }
        return ['name' => $name, 'description' => $description, 'sha256' => hash('sha256', $zip)];
    }
}
