<?php
declare(strict_types=1);
namespace GalacticShrine\Ender\Recipes;

use Composer\Semver\Semver;
use Composer\Semver\VersionParser;

final readonly class RecipeRepository
{
    public string $Root;
    public string $Channel;
    private ?array $Index;
    /** @var array<string, array<string, string>> */
    private array $Series;
    public function __construct(string $Root, bool $RequireIndex = false)
    {
        $this->Root = realpath($Root) ?: throw new \InvalidArgumentException('Recipe repository does not exist.');
        $Catalog = self::Json(Paths::Target($this->Root, 'catalog.json', true));
        if (($Catalog['schema'] ?? null) !== 1 || !in_array($Catalog['channel'] ?? null, ['official', 'contrib'], true)) {
            throw new \InvalidArgumentException('Invalid recipe catalog.');
        }
        $this->Channel = $Catalog['channel'];
        $Index = $Catalog['recipes'] ?? null;
        if (($RequireIndex && $Index === null) || ($Index !== null && !is_array($Index))) {
            throw new \InvalidArgumentException('Catalog recipe index is required.');
        }
        $this->Index = $Index;
        foreach ($this->Index ?? [] as $Id => $Hash) {
            if (!is_string($Id) || !is_string($Hash) || preg_match('~\A[a-z0-9-]+/[a-z0-9-]+/\d+\.\d+\.\d+\z~D', $Id) !== 1
                || preg_match('/\A[0-9a-f]{64}\z/D', $Hash) !== 1) {
                throw new \InvalidArgumentException('Invalid indexed recipe checksum.');
            }
        }
        $Series = $Catalog['series'] ?? [];
        if (array_key_exists('series', $Catalog) && (!is_array($Catalog['series']) || $this->Index === null)) {
            throw new \InvalidArgumentException('Package series require an indexed recipe catalog.');
        }
        foreach ($Series as $Package => $Revisions) {
            self::Name((string) $Package);
            if (!is_array($Revisions) || $Revisions === []) {
                throw new \InvalidArgumentException('Invalid package series index: ' . $Package);
            }
            foreach ($Revisions as $Key => $Revision) {
                if (!is_string($Key) || preg_match('/\A(?:0|[1-9]\d*)\.(?:0|[1-9]\d*)\z/D', $Key) !== 1
                    || !is_string($Revision) || !isset($this->Index[$Package . '/' . $Revision])) {
                    throw new \InvalidArgumentException('Package series references an invalid recipe: ' . $Package . '@' . $Key);
                }
            }
        }
        $this->Series = $Series;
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

    public static function PackageSeries(string $Version): ?string
    {
        try {
            $Normalized = (new VersionParser())->normalize($Version);
        } catch (\UnexpectedValueException) {
            return null;
        }
        return preg_match('/\A(\d+\.\d+)\.\d+\.\d+(?:-|\z)/D', $Normalized, $Parts) === 1 ? $Parts[1] : null;
    }

    /** @return array<string, array<string, string>> */
    public function SeriesIndex(): array
    {
        return $this->Series;
    }

    public function List(): array
    {
        $List = [];
        $Seen = [];
        foreach (glob($this->Root . '/*/*/*/manifest.json') ?: [] as $File) {
            $Relative = str_replace('\\', '/', substr($File, strlen($this->Root) + 1));
            Paths::Target($this->Root, $Relative, true);
            $Manifest = self::Json($File);
            self::Check($Manifest);
            $Id = $Manifest['name'] . '/' . $Manifest['version'];
            if ($Relative !== $Id . '/manifest.json' || isset($Seen[$Id])) {
                throw new \InvalidArgumentException('Recipe identity does not match its catalog path.');
            }
            $Seen[$Id] = true;
            $List[] = ['name' => $Manifest['name'], 'version' => $Manifest['version'], 'channel' => $this->Channel,
                'description' => $Manifest['description'] ?? ''];
        }
        if ($this->Index !== null && (array_diff_key($Seen, $this->Index) || array_diff_key($this->Index, $Seen))) {
            throw new \InvalidArgumentException('Catalog index does not match its recipe manifests.');
        }
        return $List;
    }

    public function Resolve(string $Name, ?string $Version, array $Installed, bool $AllowContrib = false): ?array
    {
        self::Name($Name);
        if ($this->Channel === 'contrib' && !$AllowContrib) { throw new \RuntimeException('Contributed recipes require --allow-contrib.'); }
        if ($Version === null && ($this->Channel === 'official' || isset($this->Series[$Name]))) {
            $Series = isset($Installed[$Name]) ? self::PackageSeries($Installed[$Name]) : null;
            $Version = $Series === null ? null : ($this->Series[$Name][$Series] ?? null);
            if ($Version === null) { return null; }
        }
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
            return $this->ReadVerifiedRecipe($Base, $Manifest);
        }
        return null;
    }

    /** Checks an indexed artifact for audit, without selecting it for an installed package. */
    public function VerifyRevision(string $Name, string $Revision): array
    {
        self::Name($Name);
        $Id = $Name . '/' . $Revision;
        if (!isset($this->Index[$Id])) { throw new \InvalidArgumentException('Recipe revision is not indexed: ' . $Id); }
        $Manifest = self::Json(Paths::Target($this->Root, $Id . '/manifest.json', true));
        self::Check($Manifest);
        if ($Manifest['name'] !== $Name || $Manifest['version'] !== $Revision) {
            throw new \InvalidArgumentException('Recipe identity does not match its catalog path.');
        }
        $Recipe = $this->ReadVerifiedRecipe($Id, $Manifest);
        return ['manifest' => $Manifest, 'checksum' => $Recipe['checksum']];
    }

    private function ReadVerifiedRecipe(string $Id, array $Manifest): array
    {
        $Files = []; $Total = 0;
        foreach ($Manifest['files'] ?? [] as $Target => $Source) {
            Paths::Relative($Target);
            $Path = Paths::Target($this->Root, $Id . '/' . $Source, true);
            if (!is_file($Path) || filesize($Path) > 65536) { throw new \InvalidArgumentException('Recipe source missing or too large.'); }
            $Contents = file_get_contents($Path);
            $Total += strlen($Contents);
            if ($Total > 262144) { throw new \InvalidArgumentException('Recipe file budget exceeded.'); }
            $Files[$Target] = $Contents;
        }
        $Checksum = hash('sha256', json_encode($Manifest, JSON_THROW_ON_ERROR) . json_encode(array_map(static fn ($C) => hash('sha256', $C), $Files), JSON_THROW_ON_ERROR));
        if ($this->Index !== null && !hash_equals($this->Index[$Id], $Checksum)) {
            throw new \RuntimeException('Recipe checksum does not match its catalog index: ' . $Id);
        }
        return ['manifest' => $Manifest, 'files' => $Files, 'checksum' => $Checksum, 'channel' => $this->Channel];
    }

    public function Load(string $Name, ?string $Version, array $Installed, bool $AllowContrib = false): array
    {
        return $this->Resolve($Name, $Version, $Installed, $AllowContrib)
            ?? throw new \RuntimeException('No compatible recipe. Install its required packages or choose a supported version.');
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
            (new VersionParser())->parseConstraints($Constraint);
        }
        foreach ($Manifest['configuration'] as $Patch) { self::CheckPatch($Patch); }
        foreach ($Manifest['files'] ?? [] as $Target => $Source) {
            if (!is_string($Target) || !is_string($Source) || !str_starts_with($Source, 'files/')) { throw new \InvalidArgumentException('Invalid recipe file mapping.'); }
            Paths::Relative($Target); Paths::Relative($Source);
            if (!in_array(strtolower(pathinfo($Target, PATHINFO_EXTENSION)), ['txt', 'md', 'json', 'yaml', 'yml', 'xml', 'xlf', 'xliff', 'css'], true)
                || preg_match('/\.(?:php[0-9]*|phtml|phar|cgi|fcgi|pl|py|asp|aspx|jsp)(?:\.|$)/i', basename($Target))
                || preg_match('~(?:^|/)(?:secrets?|credentials?)(?:[./_-]|$)~i', $Target)) {
                throw new \InvalidArgumentException('Recipes may distribute only data files in non-sensitive locations.');
            }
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
            if (preg_match('/(?:^|[._-])(?:password|secret|credentials?)(?:[._-]|$)/i', $Segment)) {
                throw new \InvalidArgumentException('Recipes do not provision secrets.');
            }
        }
        $Path = $Patch['path'][0] === 'environments' ? array_slice($Patch['path'], 2) : $Patch['path'];
        if (($Path[0] ?? null) === 'services' &&
            (($Path[2] ?? null) === 'factory' || (is_array($Patch['value']) && array_key_exists('factory', $Patch['value'])))) {
            throw new \InvalidArgumentException('Recipe services must declare a class rather than a callable factory.');
        }
    }
}
