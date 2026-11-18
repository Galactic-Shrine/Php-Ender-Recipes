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

    public function Preview(array $Recipe): array
    {
        $Snapshot = $this->Snapshot();
        [$Document, $NewFiles, $Already] = $this->Build($Snapshot['data'], $Recipe);
        return ['recipe' => $Recipe['manifest']['name'], 'version' => $Recipe['manifest']['version'],
            'channel' => $Recipe['channel'], 'checksum' => $Recipe['checksum'], 'expected_revision' => $Snapshot['revision'],
            'already_applied' => $Already, 'configuration_paths' => array_column($Recipe['manifest']['configuration'], 'path'),
            'files_to_create' => array_keys($NewFiles)];
    }

    private function Build(array $Document, array $Recipe): array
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
            $Owned = !file_exists($Path);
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
            $Created = [];
            try {
                foreach ($NewFiles as $Relative => $Contents) {
                    Paths::Parents($this->Root, $Relative);
                    $Path = Paths::Target($this->Root, $Relative);
                    $Handle = @fopen($Path, 'x');
                    if ($Handle === false) { throw new \RuntimeException('Cannot exclusively create recipe file: ' . $Relative); }
                    $Created[$Relative] = hash('sha256', $Contents);
                    try {
                        if (fwrite($Handle, $Contents) !== strlen($Contents)) { throw new \RuntimeException('Recipe file write failed.'); }
                    } finally { fclose($Handle); }
                }
                return $this->Store->Save($this->Key, $ExpectedRevision, $Document);
            } catch (\Throwable $Error) {
                foreach ($Created as $Relative => $Hash) {
                    $Path = Paths::Target($this->Root, $Relative);
                    if (is_file($Path) && hash_file('sha256', $Path) === $Hash) { unlink($Path); }
                }
                throw $Error;
            }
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
            $Files[$Relative] = $Path;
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
            $Moved = [];
            $Stage = 'var/recipes/recovery-' . bin2hex(random_bytes(8));
            Paths::Parents($this->Root, $Stage . '/journal.json');
            $Journal = Paths::Target($this->Root, $Stage . '/journal.json', true);
            $Plan = ['recipe' => $Name, 'expected_revision' => $ExpectedRevision, 'files' => array_keys($Files)];
            file_put_contents($Journal, json_encode($Plan, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT), LOCK_EX);
            try {
                foreach ($Files as $Relative => $Path) {
                    $Backup = Paths::Target($this->Root, $Stage . '/' . hash('sha256', $Relative), true);
                    if (!rename($Path, $Backup)) { throw new \RuntimeException('Cannot stage recipe removal.'); }
                    $Moved[$Relative] = $Backup;
                }
                $Revision = $this->Store->Save($this->Key, $ExpectedRevision, $Document);
            } catch (\Throwable $Error) {
                foreach ($Moved as $Relative => $Backup) {
                    $Path = Paths::Target($this->Root, $Relative);
                    if (file_exists($Path) || !rename($Backup, $Path)) { throw new \RuntimeException('Removal recovery required in ' . $Stage, previous: $Error); }
                }
                unlink($Journal); rmdir(dirname($Journal));
                throw $Error;
            }
            foreach ($Moved as $Backup) { unlink($Backup); }
            unlink($Journal); rmdir(dirname($Journal));
            return $Revision;
        });
    }

    private function Locked(\Closure $Operation): int
    {
        $Relative = 'var/recipes/operation.lock';
        Paths::Parents($this->Root, $Relative);
        $Handle = fopen(Paths::Target($this->Root, $Relative, true), 'c+');
        if ($Handle === false) { throw new \RuntimeException('Cannot open recipe operation lock.'); }
        try {
            if (!flock($Handle, LOCK_EX)) { throw new \RuntimeException('Cannot lock recipe operation.'); }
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
