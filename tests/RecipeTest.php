<?php
declare(strict_types=1);
namespace GalacticShrine\Ender\Recipes\Tests;

use GalacticShrine\Ender\Application\{Bootstrap, ConfigurationStorage, Kernel};
use GalacticShrine\Ender\Console\Output\BufferedOutput;
use GalacticShrine\Ender\DevTool\ProfileRepository;
use GalacticShrine\Ender\DoctrineDbal\ConnectionFactory;
use GalacticShrine\Ender\Recipes\{Paths, RecipeManager, RecipeReconciler, RecipeRepository};
use GalacticShrine\Ender\Storage\VersionedStoreInterface;
use GalacticShrine\Ender\Storage\Exception\StorageConflictException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class RecipeTest extends TestCase
{
    private string $Root;
    private array $Environment;
    private ?ConfigurationStorage $Storage = null;
    protected function setUp(): void
    {
        $this->Root = sys_get_temp_dir() . '/ender-recipes-' . bin2hex(random_bytes(8));
        mkdir($this->Root, 0700);
        $this->Environment = [$_SERVER, $_ENV];
    }
    protected function tearDown(): void
    {
        $this->Storage?->Close();
        [$_SERVER, $_ENV] = $this->Environment;
        gc_collect_cycles();
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->Root, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST) as $File) {
            $File->isDir() && !$File->isLink() ? rmdir($File->getPathname()) : unlink($File->getPathname());
        }
        rmdir($this->Root);
    }
    private function Document(): array { return ['schema' => 1, 'parameters' => [], 'modules' => [], 'services' => [], 'commands' => [], 'routes' => []]; }
    private function Store(string $Backend = 'json'): VersionedStoreInterface
    {
        if ($Backend === 'yaml' && !extension_loaded('yaml')) { $this->markTestSkipped('Optional ext-yaml missing.'); }
        $Path = $this->Root . ($Backend === 'sqlite' ? '/settings.sqlite' : '/settings');
        $Bootstrap = new Bootstrap($this->Root, 'test', $Backend, 'application', $Path, $Backend === 'sqlite' ? ['driver' => 'pdo_sqlite', 'path' => $Path] : []);
        $this->Storage = $Bootstrap->Open(true); $this->Storage->Initialize();
        $this->Storage->Store->Save('application', 0, $this->Document());
        return $this->Storage->Store;
    }
    private function Recipe(): array
    {
        return (new RecipeRepository(dirname(__DIR__, 2) . '/Php-Ender-RecipesContrib'))
            ->Load('community/welcome', null, ['ender/application' => '0.1.0'], true);
    }
    public static function Backends(): array { return [['json'], ['sqlite'], ['yaml']]; }
    #[DataProvider('Backends')]
    public function testPreviewApplyIdempotenceAndRemovalUseChosenStore(string $Backend): void
    {
        $Store = $this->Store($Backend); $Manager = new RecipeManager($this->Root, $Store, 'application'); $Recipe = $this->Recipe();
        $Plan = $Manager->Preview($Recipe);
        self::assertSame(1, $Plan['expected_revision']);
        self::assertSame(['resources/welcome.txt'], $Plan['files_to_create']);
        self::assertFileDoesNotExist($this->Root . '/resources/welcome.txt');
        self::assertDirectoryDoesNotExist($this->Root . '/var');
        self::assertSame(2, $Manager->Apply($Recipe, 1));
        self::assertSame('Bienvenue dans EnderFramework.', $Store->Load('application')['data']['parameters']['welcome']['message']);
        self::assertFileExists($this->Root . '/resources/welcome.txt');
        self::assertSame(2, $Manager->Apply($Recipe, 2));
        self::assertSame(3, $Manager->Remove('community/welcome', 2));
        self::assertFileDoesNotExist($this->Root . '/resources/welcome.txt');
        self::assertSame([], $Store->Load('application')['data']['recipes']);
        self::assertArrayNotHasKey('message', $Store->Load('application')['data']['parameters']['welcome']);
    }
    public function testExistingValuesAndFilesArePreservedOnRemoval(): void
    {
        $Store = $this->Store(); $Recipe = $this->Recipe();
        $Document = $this->Document(); $Document['parameters']['welcome']['message'] = 'Bienvenue dans EnderFramework.';
        $Store->Save('application', 1, $Document);
        mkdir($this->Root . '/resources');
        file_put_contents($this->Root . '/resources/welcome.txt', $Recipe['files']['resources/welcome.txt']);
        $Manager = new RecipeManager($this->Root, $Store, 'application');
        $Manager->Apply($Recipe, 2); $Manager->Remove('community/welcome', 3);
        self::assertFileExists($this->Root . '/resources/welcome.txt');
        self::assertSame('Bienvenue dans EnderFramework.', $Store->Load('application')['data']['parameters']['welcome']['message']);
    }
    public function testConflictingConfigurationAndStaleRevisionDoNotWriteFiles(): void
    {
        $Store = $this->Store(); $Manager = new RecipeManager($this->Root, $Store, 'application');
        $Document = $this->Document(); $Document['parameters']['welcome']['message'] = 'My own setting';
        $Store->Save('application', 1, $Document);
        try { $Manager->Apply($this->Recipe(), 1); self::fail('Stale revision accepted'); } catch (\RuntimeException) {}
        try { $Manager->Preview($this->Recipe()); self::fail('Conflict accepted'); } catch (\RuntimeException) {}
        self::assertFileDoesNotExist($this->Root . '/resources/welcome.txt');
        self::assertSame($Document, $Store->Load('application')['data']);
    }
    public function testModifiedRecipeFileBlocksRemovalWithoutChangingConfiguration(): void
    {
        $Store = $this->Store(); $Manager = new RecipeManager($this->Root, $Store, 'application');
        $Manager->Apply($this->Recipe(), 1); $Before = $Store->Load('application');
        file_put_contents($this->Root . '/resources/welcome.txt', 'User edit');
        try { $Manager->Remove('community/welcome', 2); self::fail('Modified file deleted'); } catch (\RuntimeException) {}
        self::assertSame('User edit', file_get_contents($this->Root . '/resources/welcome.txt'));
        self::assertSame($Before, $Store->Load('application'));
    }
    public function testFailedConfigurationCommitRollsBackNewFilesAndStagedRemoval(): void
    {
        $Base = $this->Store();
        $Failing = new class($Base) implements VersionedStoreInterface {
            public function __construct(private VersionedStoreInterface $Base) {}
            public function Load(string $Key): array { return $this->Base->Load($Key); }
            public function Save(string $Key, int $ExpectedRevision, array $Data): int { throw new StorageConflictException('Concurrent edit'); }
        };
        $Manager = new RecipeManager($this->Root, $Failing, 'application');
        try { $Manager->Apply($this->Recipe(), 1); self::fail('Commit failure ignored'); } catch (StorageConflictException) {}
        self::assertFileDoesNotExist($this->Root . '/resources/welcome.txt');
        self::assertSame(1, $Base->Load('application')['revision']);
        (new RecipeManager($this->Root, $Base, 'application'))->Apply($this->Recipe(), 1);
        try { $Manager->Remove('community/welcome', 2); self::fail('Commit failure ignored'); } catch (StorageConflictException) {}
        self::assertFileExists($this->Root . '/resources/welcome.txt');
        self::assertArrayHasKey('community/welcome', $Base->Load('application')['data']['recipes']);
    }

    public function testInterruptedRemovalRestoresTheRecordedFileBeforeRetry(): void
    {
        $Store = $this->Store();
        $Manager = new RecipeManager($this->Root, $Store, 'application');
        $Recipe = $this->Recipe();
        $Revision = $Manager->Apply($Recipe, 1);
        $File = 'resources/welcome.txt';
        $Path = $this->Root . '/' . $File;
        $Stage = $this->Root . '/var/recipes/recovery-interrupted';
        mkdir($Stage);
        $Journal = ['recipe' => 'community/welcome', 'expected' => $Revision, 'checksum' => null,
            'removed' => [$File => hash_file('sha256', $Path)], 'created' => []];
        file_put_contents($Stage . '/journal.json', json_encode($Journal, JSON_THROW_ON_ERROR));
        rename($Path, $Stage . '/old-' . hash('sha256', $File));
        self::assertFileDoesNotExist($Path);
        $Manager->RecoverPending();
        self::assertSame($Recipe['files'][$File], file_get_contents($Path));
        self::assertSame($Revision, $Manager->Revision());
        self::assertDirectoryDoesNotExist($Stage);
        $Manager->Remove('community/welcome', $Revision);
        self::assertFileDoesNotExist($Path);
    }

    public function testManualUpdateKeepsTheComposerRecipePinConsistent(): void
    {
        $Manager = new RecipeManager($this->Root, $this->Store(), 'application');
        $Recipe = $this->Recipe();
        $Recipe['automatic'] = true;
        $Revision = $Manager->Apply($Recipe, 1);
        $Recipe['manifest']['version'] = '0.2.0';
        $Recipe['checksum'] = hash('sha256', 'Version 0.2');
        $Recipe['files']['resources/welcome.txt'] = 'Updated resource';
        $Reconciler = new RecipeReconciler($this->Root, $Manager);
        self::assertSame($Revision + 1, $Reconciler->UpdateRecipe($Recipe, $Revision));
        $Lock = json_decode(file_get_contents($this->Root . '/ender.lock'), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('0.2.0', $Lock['recipes']['community/welcome']['version']);
        self::assertSame('Updated resource', file_get_contents($this->Root . '/resources/welcome.txt'));
    }

    public function testCatalogRejectsChangedContentAndExecutableFiles(): void
    {
        $Manifest = $this->Recipe()['manifest'];
        $Base = $this->Root . '/community/welcome/0.1.0';
        mkdir($Base . '/files', 0700, true);
        file_put_contents($Base . '/files/welcome.txt', 'Changed');
        file_put_contents($Base . '/manifest.json', json_encode($Manifest, JSON_THROW_ON_ERROR));
        file_put_contents($this->Root . '/catalog.json', json_encode(['schema' => 1, 'channel' => 'contrib',
            'recipes' => ['community/welcome/0.1.0' => $this->Recipe()['checksum']]], JSON_THROW_ON_ERROR));
        try {
            (new RecipeRepository($this->Root, true))->Load('community/welcome', null, ['ender/application' => '0.1.0'], true);
            self::fail('A resource with a different checksum was accepted.');
        } catch (\RuntimeException $Error) { self::assertStringContainsString('checksum', $Error->getMessage()); }
        $Manifest['files']['public/example.php.txt'] = 'files/welcome.txt';
        $this->expectException(\InvalidArgumentException::class);
        RecipeRepository::Check($Manifest);
    }
    public function testContributedRecipesRequireOptInAndCompatibleDependencies(): void
    {
        $Repository = new RecipeRepository(dirname(__DIR__, 2) . '/Php-Ender-RecipesContrib');
        self::assertCount(1, $Repository->List());
        try { $Repository->Load('community/welcome', null, ['ender/application' => '0.1.0']); self::fail('Contrib accepted implicitly'); } catch (\RuntimeException) {}
        try { $Repository->Load('community/welcome', null, [], true); self::fail('Missing dependency accepted'); } catch (\RuntimeException) {}
        self::assertSame('contrib', $this->Recipe()['channel']);
    }
    public static function BadPaths(): array
    {
        return [['../outside'], ['resources/../../outside'], ['D:/outside'], ['/outside'], ['public/../config.php'], ['public/NUL.txt'], ['.env'], ['config/services.php']];
    }
    #[DataProvider('BadPaths')]
    public function testUnsafeFileTargetsAreRejected(string $Path): void
    {
        $this->expectException(\InvalidArgumentException::class);
        Paths::Target($this->Root, $Path);
    }
    public function testSharedOwnershipAndChangedRecipeChecksum(): void
    {
        $Store = $this->Store(); $Manager = new RecipeManager($this->Root, $Store, 'application');
        $First = $this->Recipe(); $Second = $First;
        $Second['manifest']['name'] = 'community/second'; $Second['checksum'] = hash('sha256', 'second');
        $Manager->Apply($First, 1); $Manager->Apply($Second, 2);
        $Manager->Remove('community/welcome', 3);
        self::assertFileExists($this->Root . '/resources/welcome.txt');
        $Changed = $Second; $Changed['checksum'] = 'changed';
        try { $Manager->Apply($Changed, 4); self::fail('Changed recipe accepted'); } catch (\RuntimeException) {}
        $Manager->Remove('community/second', 4);
        self::assertFileDoesNotExist($this->Root . '/resources/welcome.txt');
    }
    public function testRecipeHelpDoesNotRequireAWorkingConfiguration(): void
    {
        $_SERVER['ENDER_CONFIG_BACKEND'] = 'unsupported';
        $Output = new BufferedOutput();
        self::assertSame(0, (new Kernel($this->Root))->Console(['help', 'recipes:apply'], $Output));
        self::assertStringContainsString('--expected-revision', $Output->GetStdout());
    }
    public function testMysqlRecipeLifecycleAndProfileStorage(): void
    {
        $Database = getenv('ENDER_TEST_CONFIG_MYSQL_DATABASE');
        if (!is_string($Database) || preg_match('/\Aender_test_[a-zA-Z0-9_]+\z/D', $Database) !== 1) { $this->markTestSkipped('Dedicated MySQL test schema not supplied.'); }
        $Parameters = ['driver' => 'pdo_mysql', 'host' => getenv('ENDER_TEST_CONFIG_MYSQL_HOST'), 'port' => (int)(getenv('ENDER_TEST_CONFIG_MYSQL_PORT') ?: 3306),
            'dbname' => $Database, 'user' => getenv('ENDER_TEST_CONFIG_MYSQL_USER'), 'password' => getenv('ENDER_TEST_CONFIG_MYSQL_PASSWORD')];
        $Key = 'test.recipes.' . bin2hex(random_bytes(8));
        $Bootstrap = new Bootstrap($this->Root, 'test', 'mysql', $Key, Connection: $Parameters);
        $Storage = $Bootstrap->Open(true);
        try {
            $Storage->Initialize(); $Storage->Store->Save($Key, 0, $this->Document());
            $Manager = new RecipeManager($this->Root, $Storage->Store, $Key);
            self::assertSame(2, $Manager->Apply($this->Recipe(), 1));
            $Profiles = new ProfileRepository($Bootstrap->Open(...), $Key . '.profiles');
            $Profiles->Save(['token' => str_repeat('a', 32), 'created_at' => time(), 'status' => 200]);
            self::assertSame(200, $Profiles->Find(str_repeat('a', 32))['status']);
            self::assertSame(3, $Manager->Remove('community/welcome', 2));
            self::assertFileDoesNotExist($this->Root . '/resources/welcome.txt');
        } finally {
            $Storage->Close();
            $Connection = ConnectionFactory::Create($Parameters);
            try { $Connection->executeStatement('DELETE FROM ender_documents WHERE document_key IN (?, ?)', [$Key, $Key . '.profiles']); }
            finally { $Connection->close(); }
        }
    }

    public function testNullParentIsNotOverwrittenByNestedRecipePatch(): void
    {
        $Store = $this->Store(); $Document = $this->Document();
        $Document['parameters']['welcome'] = null;
        $Store->Save('application', 1, $Document);
        try { (new RecipeManager($this->Root, $Store, 'application'))->Apply($this->Recipe(), 2); self::fail('Null setting overwritten'); }
        catch (\RuntimeException) {}
        self::assertSame($Document, $Store->Load('application')['data']);
        self::assertFileDoesNotExist($this->Root . '/resources/welcome.txt');
    }
    public function testSymlinkFileTargetsAreRejected(): void
    {
        mkdir($this->Root . '/public'); mkdir($this->Root . '/outside');
        if (!@symlink($this->Root . '/outside', $this->Root . '/public/link')) { $this->markTestSkipped('Symbolic link creation unavailable.'); }
        $this->expectException(\RuntimeException::class);
        Paths::Target($this->Root, 'public/link/file.txt');
    }
}
