<?php
declare(strict_types=1);
namespace GalacticShrine\Ender\Recipes;

/** Reconciles Composer packages against the application ledger and its versionable lock. */
final readonly class RecipeReconciler
{
    public function __construct(private string $Root, private RecipeManager $Manager) {}

    /**
     * @param array<string,string> $Installed Installed Composer package versions.
     * @param list<string> $LockedPackages Includes dev packages omitted by --no-dev.
     * @param array<string,RecipeRepository> $Catalogs Catalogs selected by trusted package identity.
     * @param \Closure(string):bool $AllowContrib
     * @param \Closure(string):void $Report
     */
    public function Reconcile(array $Installed, array $LockedPackages, array $Catalogs, bool $Update, \Closure $AllowContrib, \Closure $Report): void
    {
        $this->Locked(function () use ($Installed, $LockedPackages, $Catalogs, $Update, $AllowContrib, $Report): void {
            $this->Run($Installed, $LockedPackages, $Catalogs, $Update, $AllowContrib, $Report);
        });
    }

    public function UpdateRecipe(array $Recipe, int $Expected): int
    {
        return $this->Locked(function () use ($Recipe, $Expected): int {
            $Name = $Recipe['manifest']['name'];
            $Pins = $this->ReadLock();
            $Revision = $this->Manager->Update($Recipe, $Expected);
            $Record = $this->Manager->Installed()[$Name];
            if (($Record['automatic'] ?? false) === true) {
                $Pins[$Name] = self::Pin($Record);
                $this->SaveLock($Pins);
            }
            return $Revision;
        });
    }

    private function Run(array $Installed, array $LockedPackages, array $Catalogs, bool $Update, \Closure $AllowContrib, \Closure $Report): void
    {
        $this->Manager->RecoverPending();
        $Pins = $this->ReadLock();
        $Records = $this->Manager->Installed();
        $Candidates = [];
        foreach ($Catalogs as $Channel => $Catalog) {
            if ($Catalog->Channel !== $Channel) { throw new \RuntimeException('Unexpected recipe catalog provenance.'); }
            foreach ($Catalog->List() as $Entry) { $Candidates[$Entry['name']][$Channel] = true; }
        }
        foreach ($Records as $Name => $Record) {
            if (($Record['automatic'] ?? false) !== true || isset($Installed[$Name]) || in_array($Name, $LockedPackages, true)) { continue; }
            $Plan = $this->Manager->PreviewRemoval($Name);
            $this->Manager->Remove($Name, $Plan['expected_revision']);
            unset($Pins[$Name]);
            $this->SaveLock($Pins);
            $Report('Removed recipe ' . $Name . '.');
        }
        foreach ($Candidates as $Name => $Channels) {
            if (!isset($Installed[$Name])) { continue; }
            $Previous = $Records[$Name] ?? null;
            if ($Previous !== null && ($Previous['automatic'] ?? false) !== true) { continue; }
            $Pinned = $Pins[$Name] ?? null;
            $Channel = $Previous['channel'] ?? $Pinned['channel'] ?? (isset($Channels['official']) ? 'official' : 'contrib');
            if ($Channel === 'contrib' && !$AllowContrib($Name)) {
                $Report('Skipped contributed recipe ' . $Name . '.');
                continue;
            }
            $Version = $Update ? null : ($Pinned['version'] ?? $Previous['version'] ?? null);
            $Recipe = isset($Channels[$Channel]) ? $Catalogs[$Channel]->Resolve($Name, $Version, $Installed, $Channel === 'contrib') : null;
            if ($Recipe === null) {
                if ($Version !== null || $Previous !== null) {
                    throw new \RuntimeException('No compatible version of recipe ' . $Name . ' for installed package version ' . $Installed[$Name] . '.');
                }
                if ($Channel === 'official') { $Report('No compatible official recipe for ' . $Name . ' ' . $Installed[$Name] . '.'); }
                continue;
            }
            if (!$Update && $Pinned !== null && !hash_equals($Pinned['checksum'], $Recipe['checksum'])) {
                throw new \RuntimeException('Recipe checksum does not match ender.lock for ' . $Name . '.');
            }
            $Recipe['automatic'] = true;
            if ($Previous === null) {
                $Plan = $this->Manager->Preview($Recipe);
                $this->Manager->Apply($Recipe, $Plan['expected_revision']);
                $Report('Applied recipe ' . $Name . ' ' . $Recipe['manifest']['version'] . '.');
            } elseif ($Previous['checksum'] !== $Recipe['checksum']) {
                $Plan = $this->Manager->PreviewUpdate($Recipe);
                $this->Manager->Update($Recipe, $Plan['expected_revision']);
                $Report('Updated recipe ' . $Name . ' to ' . $Recipe['manifest']['version'] . '.');
            }
            $Pins[$Name] = self::Pin($this->Manager->Installed()[$Name]);
            $this->SaveLock($Pins);
        }
        foreach (array_keys($Pins) as $Name) {
            if (!isset($Installed[$Name]) && !in_array($Name, $LockedPackages, true)) { unset($Pins[$Name]); }
            elseif (isset($Installed[$Name]) && !isset($Candidates[$Name])) {
                throw new \RuntimeException('The locked recipe catalog no longer provides ' . $Name . '.');
            }
        }
        $this->SaveLock($Pins);
    }

    private function Locked(\Closure $Operation): mixed
    {
        $Guard = 'var/recipes/composer.lock';
        Paths::Parents($this->Root, $Guard);
        $Handle = fopen(Paths::Target($this->Root, $Guard, true), 'c+');
        if ($Handle === false) { throw new \RuntimeException('Cannot open recipe reconciliation lock.'); }
        try {
            if (!flock($Handle, LOCK_EX)) { throw new \RuntimeException('Cannot lock recipe reconciliation.'); }
            return $Operation();
        } finally {
            flock($Handle, LOCK_UN);
            fclose($Handle);
        }
    }

    private static function Pin(array $Record): array
    {
        return [
            'version' => $Record['version'], 'channel' => $Record['channel'], 'checksum' => $Record['checksum'],
            'configuration' => array_map(static fn(array $Change): array => array_intersect_key($Change, ['path' => true, 'mode' => true, 'owned' => true]), $Record['configuration']),
            'files' => $Record['files'],
        ];
    }

    private function ReadLock(): array
    {
        $Path = Paths::Target($this->Root, 'ender.lock', true);
        if (!file_exists($Path)) { return []; }
        if (!is_file($Path) || filesize($Path) > 1048576) { throw new \RuntimeException('Invalid Ender recipe lock.'); }
        $Lock = json_decode(file_get_contents($Path), true, 32, JSON_THROW_ON_ERROR);
        if (($Lock['schema'] ?? null) !== 1 || !is_array($Lock['recipes'] ?? null)) {
            throw new \RuntimeException('Invalid Ender recipe lock.');
        }
        foreach ($Lock['recipes'] as $Name => $Pin) {
            RecipeRepository::Name($Name);
            if (!is_array($Pin) || !in_array($Pin['channel'] ?? null, ['official', 'contrib'], true)
                || !is_string($Pin['version'] ?? null) || !preg_match('/\A\d+\.\d+\.\d+\z/D', $Pin['version'])
                || !is_string($Pin['checksum'] ?? null) || !preg_match('/\A[0-9a-f]{64}\z/D', $Pin['checksum'])) {
                throw new \RuntimeException('Invalid lock entry for recipe ' . $Name . '.');
            }
        }
        return $Lock['recipes'];
    }

    private function SaveLock(array $Pins): void
    {
        $Path = Paths::Target($this->Root, 'ender.lock', true);
        if ($Pins === [] && !file_exists($Path)) { return; }
        ksort($Pins);
        $Data = json_encode(['schema' => 1, 'recipes' => (object) $Pins], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";
        if (is_file($Path) && file_get_contents($Path) === $Data) { return; }
        $Temporary = Paths::Target($this->Root, 'var/recipes/lock-' . bin2hex(random_bytes(8)), true);
        try {
            if (file_put_contents($Temporary, $Data, LOCK_EX) !== strlen($Data) || !rename($Temporary, $Path)) {
                throw new \RuntimeException('Cannot save Ender recipe lock.');
            }
        } finally {
            if (is_file($Temporary)) { unlink($Temporary); }
        }
    }
}
