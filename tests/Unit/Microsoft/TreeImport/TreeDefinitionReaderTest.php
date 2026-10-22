<?php

declare(strict_types=1);

namespace Tests\Unit\Microsoft\TreeImport;

use InvalidArgumentException;
use Microsoft\Application\TreeImport\TreeDefinitionReader;
use PHPUnit\Framework\TestCase;
use WorkFolder\Domain\ValueObjects\WorkFolderType;

/**
 * Import d'arborescence : lecture du fichier JSON validé, clients au premier
 * niveau, projets en dessous, chemins SharePoint uniques.
 */
final class TreeDefinitionReaderTest extends TestCase
{
    private const FIXTURE = __DIR__ . '/../../../Fixtures/import/work-folder-tree.json';

    /** @var list<string> */
    private array $written = [];

    protected function tearDown(): void
    {
        foreach ($this->written as $path) {
            @unlink($path);
        }
    }

    public function testLArbreEstLuAvecSesTypesDeduitsEtSesCheminsNormalises(): void
    {
        $tree = (new TreeDefinitionReader())->read(self::FIXTURE);

        self::assertSame('https://tenant.sharepoint.com/sites/team', $tree->site);
        self::assertSame('drive-id', $tree->drive);
        self::assertSame(6, $tree->count());
        self::assertCount(2, $tree->folders);

        $orange = $tree->folders[0];
        self::assertSame("Orange Côte d'Ivoire", $orange->name);
        self::assertSame(WorkFolderType::CLIENT, $orange->type);
        self::assertSame('/Clients/Orange', $orange->sharePointPath);
        self::assertSame(WorkFolderType::PROJECT, $orange->children[0]->type, 'the type of a project is inferred');
        self::assertSame(WorkFolderType::PROJECT, $orange->children[0]->children[0]->type);
        self::assertSame(WorkFolderType::CLIENT, $tree->folders[1]->type, 'the type of a client is inferred');
    }

    public function testUnClientSousUnAutreDossierEstRefuse(): void
    {
        $path = $this->tree([
            ['name' => 'Acme', 'sharepoint_path' => '/Acme', 'children' => [
                ['name' => 'Filiale', 'type' => 'client', 'sharepoint_path' => '/Acme/Filiale'],
            ]],
        ]);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('"Filiale" must be of type "project"');
        (new TreeDefinitionReader())->read($path);
    }

    public function testDeuxDossiersSurLeMemeCheminSharePointSontRefuses(): void
    {
        $path = $this->tree([
            ['name' => 'Acme', 'sharepoint_path' => '/Acme'],
            ['name' => 'Acme bis', 'sharepoint_path' => 'acme/'],
        ]);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('map the same SharePoint path /Acme');
        (new TreeDefinitionReader())->read($path);
    }

    public function testDeuxDossiersDeMemeNomSousLeMemeParentSontRefuses(): void
    {
        $path = $this->tree([
            ['name' => 'Acme', 'sharepoint_path' => '/Acme', 'children' => [
                ['name' => 'Tournage', 'sharepoint_path' => '/Acme/A'],
                ['name' => 'tournage', 'sharepoint_path' => '/Acme/B'],
            ]],
        ]);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Two folders named "tournage" under "Acme"');
        (new TreeDefinitionReader())->read($path);
    }

    public function testUnDossierSansNomOuAvecLaRacineCommeCheminEstRefuse(): void
    {
        $reader = new TreeDefinitionReader();
        try {
            $reader->read($this->tree([['name' => ' ', 'sharepoint_path' => '/Acme']]));
            self::fail('a folder without a name was accepted');
        } catch (InvalidArgumentException $exception) {
            self::assertStringContainsString('needs a name', $exception->getMessage());
        }
        try {
            $reader->read($this->tree([['name' => 'Acme', 'sharepoint_path' => '/']]));
            self::fail('the library root was accepted as a folder path');
        } catch (InvalidArgumentException $exception) {
            self::assertStringContainsString('below the library root', $exception->getMessage());
        }
    }

    public function testUnFichierQuiNEstPasUnArbreEstRefuse(): void
    {
        $this->expectException(InvalidArgumentException::class);
        (new TreeDefinitionReader())->read($this->write('{"folders": []}'));
    }

    /** @param list<array<string, mixed>> $folders */
    private function tree(array $folders): string
    {
        return $this->write((string) json_encode(['site' => 's', 'drive' => 'd', 'folders' => $folders]));
    }

    private function write(string $json): string
    {
        $path = sys_get_temp_dir() . '/avatawork-tree-' . bin2hex(random_bytes(4)) . '.json';
        file_put_contents($path, $json);
        $this->written[] = $path;

        return $path;
    }
}
