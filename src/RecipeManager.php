<?php
declare(strict_types=1);
namespace GalacticShrine\Ender\Recipes;

use GalacticShrine\Ender\Application\ConfigurationDocument;
use GalacticShrine\Ender\Storage\VersionedStoreInterface;

/** Configuration and installation ledger share one CAS commit. File changes have compensating rollback. */
final readonly class RecipeManager
{
    public function __construct(private string $Root, private VersionedStoreInterface $Store, private string $Key) {}

    private function Snapshot(): array
    {
        $Snapshot = $this->Store->Load($this->Key);
        if ($Snapshot['revision'] === 0) { throw new \RuntimeException('Initialize application configuration first.'); }
        ConfigurationDocument::Validate($Snapshot['data']);
        return $Snapshot;
    }
    public function Installed(): array { return $this->Snapshot()['data']['recipes'] ?? []; }
    public function Revision(): int { return $this->Snapshot()['revision']; }

    public function RecoverPending(): void
    {
        $this->Locked(static fn(): int => 0);
    }

    public function Preview(array $Recipe): array
    {
        $Snapshot = $this->Snapshot();
        [$Document, $NewFiles, $Already] = $this->Build($Snapshot['data'], $Recipe);
        return ['recipe' => $Recipe['manifest']['name'], 'version' => $Recipe['manifest']['version'],
            'channel' => $Recipe['channel'], 'checksum' => $Recipe['checksum'], 'expected_revision' => $Snapshot['revision'],
            'already_applied' => $Already, 'configuration_paths' => array_column($Recipe['manifest']['configuration'], 'path'),
            'files_to_create' => array_keys($NewFiles)];
    }

    private function Build(array $Document, array $Recipe, array $Removed = []): array
    {
        RecipeRepository::Check($Recipe['manifest']);
        $Name = $Recipe['manifest']['name'];
        $Installed = $Document['recipes'] ?? [];
        if (isset($Installed[$Name])) {
            if ($Installed[$Name]['checksum'] !== $Recipe['checksum']) { throw new \RuntimeException('Recipe already installed with a different checksum; remove it explicitly before replacing it.'); }
            return [$Document, [], true];
        }
        $Record = ['version' => $Recipe['manifest']['version'], 'channel' => $Recipe['channel'],
            'checksum' => $Recipe['checksum'], 'configuration' => [], 'files' => []];
        if (($Recipe['automatic'] ?? false) === true) { $Record['automatic'] = true; }
        foreach ($Recipe['manifest']['configuration'] as $Patch) {
            $Path = $Patch['path']; $Mode = $Patch['mode'] ?? 'add';
            foreach ($Installed as $Other) {
                foreach ($Other['configuration'] as $Change) {
                    $SharedLength = min(count($Path), count($Change['path']));
                    if (array_slice($Path, 0, $SharedLength) === array_slice($Change['path'], 0, $SharedLength)
                        && !($Path === $Change['path'] && $Mode === ($Change['mode'] ?? 'add') && $Patch['value'] === $Change['value'])) {
                        throw new \RuntimeException('Recipe configuration overlaps another installed recipe.');
                    }
                }
            }
            [$Exists, $Current] = self::Get($Document, $Path);
            if ($Mode === 'append') {
                if ($Exists && (!is_array($Current) || !array_is_list($Current))) { throw new \RuntimeException('Recipe append target must be a list.'); }
                $Owned = !in_array($Patch['value'], $Current ?? [], true);
                if ($Owned) { self::Set($Document, $Path, [...($Current ?? []), $Patch['value']]); }
            } else {
                if ($Exists && $Current !== $Patch['value']) { throw new \RuntimeException('Recipe conflicts with existing configuration at ' . implode('.', $Path)); }
                $Owned = !$Exists;
                if ($Owned) { self::Set($Document, $Path, $Patch['value']); }
            }
            $Record['configuration'][] = ['path' => $Path, 'mode' => $Mode, 'value' => $Patch['value'], 'owned' => $Owned];
        }
        $NewFiles = [];
        foreach ($Recipe['files'] as $Relative => $Contents) {
            $Path = Paths::Target($this->Root, $Relative);
            $Hash = hash('sha256', $Contents);
            $Owned = isset($Removed[$Relative]) || !file_exists($Path);
            if (!$Owned && (!is_file($Path) || hash_file('sha256', $Path) !== $Hash)) { throw new \RuntimeException('Recipe file conflict: ' . $Relative); }
            if ($Owned) { $NewFiles[$Relative] = $Contents; }
            $Record['files'][$Relative] = ['sha256' => $Hash, 'owned' => $Owned];
        }
        $Document['recipes'][$Name] = $Record;
        ConfigurationDocument::Validate($Document);
        return [$Document, $NewFiles, false];
    }

    public function Apply(array $Recipe, int $ExpectedRevision): int
    {
        return $this->Locked(function () use ($Recipe, $ExpectedRevision): int {
            $Snapshot = $this->Snapshot();
            if ($Snapshot['revision'] !== $ExpectedRevision) { throw new \RuntimeException('Configuration revision changed; preview the recipe again.'); }
            [$Document, $NewFiles, $Already] = $this->Build($Snapshot['data'], $Recipe);
            if ($Already) { return $Snapshot['revision']; }
            return $this->Commit($Recipe['manifest']['name'], $ExpectedRevision, $Document, [], $NewFiles);
        });
    }

    private function BuildRemoval(array $Document, string $Name): array
    {
        RecipeRepository::Name($Name);
        $Record = $Document['recipes'][$Name] ?? throw new \RuntimeException('Recipe is not installed.');
        $OtherRecords = $Document['recipes']; unset($OtherRecords[$Name]);
        foreach ($Record['configuration'] as $Change) {
            if (!$Change['owned']) { continue; }
            $Transferred = false;
            foreach ($OtherRecords as &$Other) {
                foreach ($Other['configuration'] as &$OtherChange) {
                    if ($Change['path'] === $OtherChange['path'] && $Change['mode'] === $OtherChange['mode'] && $Change['value'] === $OtherChange['value']) {
                        $OtherChange['owned'] = true; $Transferred = true; break 2;
                    }
                }
                unset($OtherChange);
            }
            unset($Other, $OtherChange);
            if ($Transferred) { continue; }
            [$Exists, $Current] = self::Get($Document, $Change['path']);
            if ($Change['mode'] === 'append') {
                if (!$Exists || !is_array($Current) || !in_array($Change['value'], $Current, true)) { throw new \RuntimeException('Recipe configuration was edited; removal stopped.'); }
                self::Set($Document, $Change['path'], array_values(array_filter($Current, static fn ($Value) => $Value !== $Change['value'])));
            } else {
                if (!$Exists || $Current !== $Change['value']) { throw new \RuntimeException('Recipe configuration was edited; removal stopped.'); }
                self::Delete($Document, $Change['path']);
            }
        }
        $Files = [];
        foreach ($Record['files'] as $Relative => $State) {
            if (!$State['owned']) { continue; }
            $Transferred = false;
            foreach ($OtherRecords as &$Other) {
                if (isset($Other['files'][$Relative]) && $Other['files'][$Relative]['sha256'] === $State['sha256']) {
                    $Other['files'][$Relative]['owned'] = true; $Transferred = true; break;
                }
            }
            unset($Other);
            if ($Transferred) { continue; }
            $Path = Paths::Target($this->Root, $Relative);
            if (!is_file($Path) || hash_file('sha256', $Path) !== $State['sha256']) { throw new \RuntimeException('Recipe file was edited; removal stopped: ' . $Relative); }
            $Files[$Relative] = $State['sha256'];
        }
        $Document['recipes'] = $OtherRecords;
        ConfigurationDocument::Validate($Document);
        return [$Document, $Files];
    }

    public function PreviewRemoval(string $Name): array
    {
        $Snapshot = $this->Snapshot();
        [, $Files] = $this->BuildRemoval($Snapshot['data'], $Name);
        return ['recipe' => $Name, 'expected_revision' => $Snapshot['revision'], 'files_to_remove' => array_keys($Files)];
    }

    public function Remove(string $Name, int $ExpectedRevision): int
    {
        return $this->Locked(function () use ($Name, $ExpectedRevision): int {
            $Snapshot = $this->Snapshot();
            if ($Snapshot['revision'] !== $ExpectedRevision) { throw new \RuntimeException('Configuration revision changed; preview removal again.'); }
            [$Document, $Files] = $this->BuildRemoval($Snapshot['data'], $Name);
            return $this->Commit($Name, $ExpectedRevision, $Document, $Files, []);
        });
    }

    public function PreviewUpdate(array $Recipe): array
    {
        $Snapshot = $this->Snapshot();
        $Name = $Recipe['manifest']['name'];
        [, $Removed, $Created] = $this->BuildUpdate($Snapshot['data'], $Recipe);
        return ['recipe' => $Name, 'version' => $Recipe['manifest']['version'], 'expected_revision' => $Snapshot['revision'],
            'configuration_paths' => array_column($Recipe['manifest']['configuration'], 'path'),
            'files_to_remove' => array_keys($Removed), 'files_to_create' => array_keys($Created)];
    }

    public function Update(array $Recipe, int $ExpectedRevision): int
    {
        return $this->Locked(function () use ($Recipe, $ExpectedRevision): int {
            $Snapshot = $this->Snapshot();
            if ($Snapshot['revision'] !== $ExpectedRevision) { throw new \RuntimeException('Configuration revision changed; preview the update again.'); }
            [$Document, $Removed, $Created] = $this->BuildUpdate($Snapshot['data'], $Recipe);
            if ($Document === $Snapshot['data']) { return $ExpectedRevision; }
            return $this->Commit($Recipe['manifest']['name'], $ExpectedRevision, $Document, $Removed, $Created);
        });
    }

    private function BuildUpdate(array $Document, array $Recipe): array
    {
        $Name = $Recipe['manifest']['name'];
        $Previous = $Document['recipes'][$Name] ?? throw new \RuntimeException('Recipe is not installed.');
        if ($Previous['channel'] !== $Recipe['channel']) { throw new \RuntimeException('Recipe provenance changed.'); }
        if ($Previous['checksum'] === $Recipe['checksum']) { return [$Document, [], []]; }
        if (version_compare($Recipe['manifest']['version'], $Previous['version'], '<=')) {
            throw new \RuntimeException('Recipe contents changed without a higher version.');
        }
        $Recipe['automatic'] = $Previous['automatic'] ?? false;
        [$Document, $Removed] = $this->BuildRemoval($Document, $Name);
        [$Document, $Created] = $this->Build($Document, $Recipe, $Removed);
        return [$Document, $Removed, $Created];
    }

    private function Commit(string $Name, int $Expected, array $Document, array $Removed, array $Created): int
    {
        if ($Removed === [] && $Created === []) { return $this->Store->Save($this->Key, $Expected, $Document); }
        $Stage = 'var/recipes/recovery-' . bin2hex(random_bytes(8));
        $RelativeJournal = $Stage . '/journal.json';
        Paths::Parents($this->Root, $RelativeJournal);
        $Journal = Paths::Target($this->Root, $RelativeJournal, true);
        $Plan = ['recipe' => $Name, 'expected' => $Expected, 'checksum' => $Document['recipes'][$Name]['checksum'] ?? null,
            'removed' => $Removed, 'created' => array_map(static fn(string $Contents): string => hash('sha256', $Contents), $Created)];
        $Data = json_encode($Plan, JSON_THROW_ON_ERROR);
        if (file_put_contents($Journal, $Data, LOCK_EX) !== strlen($Data)) { throw new \RuntimeException('Cannot persist recipe recovery plan.'); }
        $Published = [];
        try {
            foreach ($Removed as $Relative => $Hash) {
                $Path = Paths::Target($this->Root, $Relative);
                $Backup = Paths::Target($this->Root, $Stage . '/old-' . hash('sha256', $Relative), true);
                if (!is_file($Path) || hash_file('sha256', $Path) !== $Hash || !rename($Path, $Backup)) {
                    throw new \RuntimeException('Cannot stage modified recipe file: ' . $Relative);
                }
            }
            foreach ($Created as $Relative => $Contents) {
                $Staged = Paths::Target($this->Root, $Stage . '/new-' . hash('sha256', $Relative), true);
                if (file_put_contents($Staged, $Contents) !== strlen($Contents)) { throw new \RuntimeException('Cannot stage recipe file.'); }
                Paths::Parents($this->Root, $Relative);
                if (!@link($Staged, Paths::Target($this->Root, $Relative))) {
                    throw new \RuntimeException('Cannot exclusively publish recipe file: ' . $Relative);
                }
                $Published[$Relative] = true;
                $Marker = Paths::Target($this->Root, $Stage . '/published-' . hash('sha256', $Relative), true);
                if (file_put_contents($Marker, '1') !== 1) { throw new \RuntimeException('Cannot record published recipe file.'); }
            }
            $Revision = $this->Store->Save($this->Key, $Expected, $Document);
        } catch (\Throwable $Error) {
            $this->Recover($Stage, $Published);
            throw $Error;
        }
        $this->Recover($Stage);
        return $Revision;
    }

    private function Recover(string $Stage, ?array $Published = null): void
    {
        $Journal = Paths::Target($this->Root, $Stage . '/journal.json', true);
        $Plan = json_decode(file_get_contents($Journal), true, 16, JSON_THROW_ON_ERROR);
        if (!is_array($Plan) || !isset($Plan['expected'], $Plan['recipe'], $Plan['created'], $Plan['removed'])
            || !array_key_exists('checksum', $Plan)) {
            throw new \RuntimeException('Manual recipe recovery required in ' . $Stage);
        }
        $Current = $this->Snapshot();
        $Committed = $Current['revision'] > $Plan['expected'] &&
            ($Current['data']['recipes'][$Plan['recipe']]['checksum'] ?? null) === $Plan['checksum'];
        if (!$Committed) {
            foreach ($Plan['created'] as $Relative => $Hash) {
                $Path = Paths::Target($this->Root, $Relative);
                $Id = hash('sha256', $Relative);
                $Backup = Paths::Target($this->Root, $Stage . '/old-' . $Id, true);
                $Staged = Paths::Target($this->Root, $Stage . '/new-' . $Id, true);
                if (!file_exists($Path) || (isset($Plan['removed'][$Relative]) && !is_file($Backup))) { continue; }
                $Marker = Paths::Target($this->Root, $Stage . '/published-' . $Id, true);
                if ($Published !== null && !isset($Published[$Relative])) { continue; }
                if ($Published === null && !is_file($Marker) && !self::SameFile($Staged, $Path)) {
                    if (is_file($Staged)) { throw new \RuntimeException('Manual recipe recovery required in ' . $Stage); }
                    continue;
                }
                if (!is_file($Path) || hash_file('sha256', $Path) !== $Hash || !unlink($Path)) {
                    throw new \RuntimeException('Generated file changed before recovery: ' . $Relative);
                }
            }
        }
        foreach ($Plan['removed'] as $Relative => $Hash) {
            $Backup = Paths::Target($this->Root, $Stage . '/old-' . hash('sha256', $Relative), true);
            if (!is_file($Backup)) { continue; }
            $Path = Paths::Target($this->Root, $Relative);
            if (hash_file('sha256', $Backup) !== $Hash ||
                !($Committed ? unlink($Backup) : (!file_exists($Path) && rename($Backup, $Path)))) {
                throw new \RuntimeException('Cannot recover recipe file: ' . $Relative);
            }
        }
        foreach (array_keys($Plan['created']) as $Relative) {
            foreach (['new-', 'published-'] as $Prefix) {
                $Staged = Paths::Target($this->Root, $Stage . '/' . $Prefix . hash('sha256', $Relative), true);
                if (file_exists($Staged) && !unlink($Staged)) { throw new \RuntimeException('Cannot clean recipe staging files.'); }
            }
        }
        if (!unlink($Journal) || !rmdir(dirname($Journal))) { throw new \RuntimeException('Cannot clean the recipe recovery journal.'); }
    }

    private static function SameFile(string $First, string $Second): bool
    {
        $Source = @stat($First);
        $Target = @stat($Second);
        return $Source !== false && $Target !== false && $Source['ino'] !== 0 &&
            $Source['ino'] === $Target['ino'] && $Source['dev'] === $Target['dev'];
    }

    private function Locked(\Closure $Operation): int
    {
        $Relative = 'var/recipes/operation.lock';
        Paths::Parents($this->Root, $Relative);
        $Handle = fopen(Paths::Target($this->Root, $Relative, true), 'c+');
        if ($Handle === false) { throw new \RuntimeException('Cannot open recipe operation lock.'); }
        try {
            if (!flock($Handle, LOCK_EX)) { throw new \RuntimeException('Cannot lock recipe operation.'); }
            foreach (glob(dirname(Paths::Target($this->Root, $Relative, true)) . '/recovery-*', GLOB_ONLYDIR) ?: [] as $Pending) {
                $this->Recover('var/recipes/' . basename($Pending));
            }
            return $Operation();
        } finally { flock($Handle, LOCK_UN); fclose($Handle); }
    }

    private static function Get(array $Document, array $Path): array
    {
        foreach ($Path as $Part) {
            if (!is_array($Document) || !array_key_exists($Part, $Document)) { return [false, null]; }
            $Document = $Document[$Part];
        }
        return [true, $Document];
    }
    private static function Set(array &$Document, array $Path, mixed $Value): void
    {
        $Last = array_pop($Path); $Node =& $Document;
        foreach ($Path as $Part) {
            if (array_key_exists($Part, $Node) && !is_array($Node[$Part])) { throw new \RuntimeException('Recipe path crosses an existing scalar.'); }
            $Node[$Part] ??= []; $Node =& $Node[$Part];
        }
        $Node[$Last] = $Value;
    }
    private static function Delete(array &$Document, array $Path): void
    {
        $Last = array_pop($Path); $Node =& $Document;
        foreach ($Path as $Part) { $Node =& $Node[$Part]; }
        unset($Node[$Last]);
    }
}
