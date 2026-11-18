<?php
declare(strict_types=1);
namespace GalacticShrine\Ender\Recipes;

use Composer\Semver\Semver;

final readonly class RecipeRepository
{
    public string $Root;
    public string $Channel;
    public function __construct(string $Root)
    {
        $this->Root = realpath($Root) ?: throw new \InvalidArgumentException('Recipe repository does not exist.');
        $Catalog = self::Json(Paths::Target($this->Root, 'catalog.json', true));
        if (($Catalog['schema'] ?? null) !== 1 || !in_array($Catalog['channel'] ?? null, ['official', 'contrib'], true)) {
            throw new \InvalidArgumentException('Invalid recipe catalog.');
        }
        $this->Channel = $Catalog['channel'];
    }
    private static function Json(string $Path): array
    {
        if (!is_file($Path) || filesize($Path) > 131072) { throw new \InvalidArgumentException('Recipe manifest missing or too large.'); }
        $Value = json_decode(file_get_contents($Path), true, 32, JSON_THROW_ON_ERROR);
        if (!is_array($Value)) { throw new \InvalidArgumentException('Recipe requires a JSON object.'); }
        return $Value;
    }
    public static function Name(string $Name): void
    {
        if (preg_match('~\A[a-z0-9][a-z0-9-]*/[a-z0-9][a-z0-9-]*\z~D', $Name) !== 1) { throw new \InvalidArgumentException('Invalid recipe name.'); }
    }
    public function List(): array
    {
        $List = [];
        foreach (glob($this->Root . '/*/*/*/manifest.json') ?: [] as $File) {
            $Relative = str_replace('\\', '/', substr($File, strlen($this->Root) + 1));
            Paths::Target($this->Root, $Relative, true);
            $Manifest = self::Json($File);
            self::Check($Manifest);
            $List[] = ['name' => $Manifest['name'], 'version' => $Manifest['version'], 'channel' => $this->Channel,
                'description' => $Manifest['description'] ?? ''];
        }
        return $List;
    }
    public function Load(string $Name, ?string $Version, array $Installed, bool $AllowContrib = false): array
    {
        self::Name($Name);
        if ($this->Channel === 'contrib' && !$AllowContrib) { throw new \RuntimeException('Contributed recipes require --allow-contrib.'); }
        $Candidates = array_values(array_filter($this->List(), static fn ($R) => $R['name'] === $Name && ($Version === null || $R['version'] === $Version)));
        usort($Candidates, static fn ($A, $B) => version_compare($B['version'], $A['version']));
        foreach ($Candidates as $Candidate) {
            $Base = $Name . '/' . $Candidate['version'];
            $ManifestPath = Paths::Target($this->Root, $Base . '/manifest.json', true);
            $Manifest = self::Json($ManifestPath);
            self::Check($Manifest);
            $Compatible = true;
            foreach ($Manifest['requires'] as $Package => $Constraint) {
                if (!isset($Installed[$Package]) || !Semver::satisfies($Installed[$Package], $Constraint)) { $Compatible = false; break; }
            }
            if (!$Compatible) { continue; }
            $Files = []; $Total = 0;
            foreach ($Manifest['files'] ?? [] as $Target => $Source) {
                Paths::Relative($Target);
                $Path = Paths::Target($this->Root, $Base . '/' . $Source, true);
                if (!is_file($Path) || filesize($Path) > 65536) { throw new \InvalidArgumentException('Recipe source missing or too large.'); }
                $Contents = file_get_contents($Path);
                $Total += strlen($Contents);
                if ($Total > 262144) { throw new \InvalidArgumentException('Recipe file budget exceeded.'); }
                $Files[$Target] = $Contents;
            }
            $Checksum = hash('sha256', json_encode($Manifest, JSON_THROW_ON_ERROR) . json_encode(array_map(static fn ($C) => hash('sha256', $C), $Files), JSON_THROW_ON_ERROR));
            return ['manifest' => $Manifest, 'files' => $Files, 'checksum' => $Checksum, 'channel' => $this->Channel];
        }
        throw new \RuntimeException('No compatible recipe. Install its required packages or choose a supported version.');
    }
    public static function Check(array $Manifest): void
    {
        if (array_diff(array_keys($Manifest), ['schema', 'name', 'version', 'description', 'requires', 'configuration', 'files'])
            || ($Manifest['schema'] ?? null) !== 1 || !is_string($Manifest['name'] ?? null)
            || !is_string($Manifest['version'] ?? null) || preg_match('/\A\d+\.\d+\.\d+\z/D', $Manifest['version']) !== 1
            || !is_array($Manifest['requires'] ?? null) || !is_array($Manifest['configuration'] ?? null)
            || !array_is_list($Manifest['configuration']) || count($Manifest['configuration']) > 64
            || !is_array($Manifest['files'] ?? []) || count($Manifest['files'] ?? []) > 16
            || !is_string($Manifest['description'] ?? '')) { throw new \InvalidArgumentException('Invalid recipe manifest schema.'); }
        self::Name($Manifest['name']);
        foreach ($Manifest['requires'] as $Name => $Constraint) {
            self::Name($Name);
            if (!is_string($Constraint) || strlen($Constraint) > 100) { throw new \InvalidArgumentException('Invalid package constraint.'); }
        }
        foreach ($Manifest['configuration'] as $Patch) { self::CheckPatch($Patch); }
        foreach ($Manifest['files'] ?? [] as $Target => $Source) {
            if (!is_string($Target) || !is_string($Source) || !str_starts_with($Source, 'files/')) { throw new \InvalidArgumentException('Invalid recipe file mapping.'); }
            Paths::Relative($Target); Paths::Relative($Source);
        }
    }
    public static function CheckPatch(mixed $Patch): void
    {
        if (!is_array($Patch) || array_diff(array_keys($Patch), ['path', 'value', 'mode'])
            || !array_key_exists('value', $Patch) || !is_array($Patch['path'] ?? null) || !array_is_list($Patch['path'])
            || count($Patch['path']) < 2 || count($Patch['path']) > 10
            || !in_array($Patch['mode'] ?? 'add', ['add', 'append'], true)
            || !in_array($Patch['path'][0], ['parameters', 'modules', 'services', 'commands', 'routes', 'environments'], true)) {
            throw new \InvalidArgumentException('Invalid recipe configuration patch.');
        }
        foreach ($Patch['path'] as $Segment) {
            if (!is_string($Segment) || $Segment === '' || strlen($Segment) > 256 || preg_match('/[\x00-\x1f]/', $Segment)) { throw new \InvalidArgumentException('Invalid configuration path.'); }
        }
    }
}
