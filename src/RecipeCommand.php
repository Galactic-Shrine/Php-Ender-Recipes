<?php
declare(strict_types=1);
namespace GalacticShrine\Ender\Recipes;

use Composer\InstalledVersions;
use GalacticShrine\Ender\Application\Bootstrap;
use GalacticShrine\Ender\Console\Command\CommandInterface;
use GalacticShrine\Ender\Console\Input\Input;
use GalacticShrine\Ender\Console\Output\OutputInterface;

final readonly class RecipeCommand implements CommandInterface
{
    public function __construct(private string $Root, private string $Operation) {}
    public function GetName(): string { return 'recipes:' . $this->Operation; }
    public function GetDescription(): string
    {
        if ($this->Operation === 'status') { return 'Show installed recipes and their configuration revision.'; }
        if ($this->Operation === 'reconcile') { return 'Check the recipe ledger; use --execute --expected-revision=N to reconcile with Composer packages.'; }
        return 'Recipes ' . $this->Operation . ': --repository=PATH --name=vendor/recipe [--version=X.Y.Z] [--allow-contrib]; writes require --execute --expected-revision=N.';
    }
    public function Execute(array $Arguments, OutputInterface $Output): int
    {
        $Input = Input::Parse($Arguments);
        if ($Input->Arguments !== [] || array_diff(array_keys($Input->Options), ['repository', 'name', 'version', 'allow-contrib', 'execute', 'expected-revision'])) {
            $Output->Writeln($this->GetDescription(), true); return 2;
        }
        foreach (['allow-contrib', 'execute'] as $Flag) {
            if (array_key_exists($Flag, $Input->Options) && $Input->Option($Flag) !== true) { $Output->Writeln('Boolean flags take no value.', true); return 2; }
        }
        $RepositoryPath = $Input->Option('repository');
        if ($this->Operation === 'list' && is_string($RepositoryPath)) {
            $Output->Writeln(json_encode((new RecipeRepository($RepositoryPath))->List(), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)); return 0;
        }
        $Name = $Input->Option('name');
        if (!in_array($this->Operation, ['list', 'status', 'reconcile'], true) && !is_string($Name)) { $Output->Writeln($this->GetDescription(), true); return 2; }
        $Recipe = null;
        $Installed = self::ComposerPackages();
        if (in_array($this->Operation, ['plan', 'apply', 'update'], true)) {
            if (!is_string($RepositoryPath) || ($Input->Option('version') !== null && !is_string($Input->Option('version')))) {
                $Output->Writeln($this->GetDescription(), true); return 2;
            }
            $Recipe = (new RecipeRepository($RepositoryPath))->Load($Name, $Input->Option('version'), $Installed, $Input->Option('allow-contrib') === true);
        }
        $Write = in_array($this->Operation, ['apply', 'remove', 'update', 'reconcile'], true) && $Input->Option('execute') === true;
        $Expected = filter_var($Input->Option('expected-revision'), FILTER_VALIDATE_INT);
        if ($Write && ($Expected === false || $Expected < 1)) { $Output->Writeln('Provide --expected-revision=N from the preview.', true); return 2; }
        $Bootstrap = Bootstrap::FromDirectory($this->Root);
        $Storage = $Bootstrap->Open();
        try {
            $Manager = new RecipeManager($this->Root, $Storage->Store, $Bootstrap->Key);
            if (in_array($this->Operation, ['list', 'status', 'reconcile'], true)) {
                if ($this->Operation === 'reconcile' && $Write) {
                    if ($Manager->Revision() !== $Expected) {
                        $Output->Writeln('Configuration revision changed; check recipes:status again.', true);
                        return 2;
                    }
                    $Catalogs = [];
                    foreach (['official', 'contrib'] as $Channel) {
                        $Package = 'ender/recipes-' . $Channel;
                        if (InstalledVersions::isInstalled($Package) && ($Path = InstalledVersions::getInstallPath($Package)) !== null) {
                            $Catalogs[$Channel] = new RecipeRepository($Path, true);
                        }
                    }
                    $Reconciler = new RecipeReconciler($this->Root, $Manager);
                    $Reconciler->Reconcile($Installed, array_keys($Installed), $Catalogs, false,
                        static fn(string $Name): bool => $Input->Option('allow-contrib') === true, $Output->Writeln(...));
                    return 0;
                }
                $Records = [];
                foreach ($Manager->Installed() as $Id => $Record) {
                    $Records[$Id] = array_intersect_key($Record, array_flip(['version', 'channel', 'checksum', 'automatic']));
                }
                $Result = $this->Operation === 'list' ? $Records : ['revision' => $Manager->Revision(), 'recipes' => $Records];
                $Output->Writeln(json_encode($Result, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR)); return 0;
            }
            if (!$Write) {
                $Plan = match ($this->Operation) {
                    'remove' => $Manager->PreviewRemoval($Name),
                    'update' => $Manager->PreviewUpdate($Recipe),
                    default => $Manager->Preview($Recipe),
                };
                $Output->Writeln(json_encode($Plan, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)); return 0;
            }
            $Revision = match ($this->Operation) {
                'remove' => $Manager->Remove($Name, $Expected),
                'update' => (new RecipeReconciler($this->Root, $Manager))->UpdateRecipe($Recipe, $Expected),
                default => $Manager->Apply($Recipe, $Expected),
            };
            $Output->Writeln('Recipe ' . $Name . ': ' . $this->Operation . ' completed; configuration revision=' . $Revision . '.');
            return 0;
        } finally { $Storage->Close(); }
    }

    private static function ComposerPackages(): array
    {
        $Installed = [];
        foreach (InstalledVersions::getInstalledPackages() as $Package) {
            $Version = InstalledVersions::getVersion($Package);
            if (is_string($Version)) { $Installed[$Package] = $Version; }
        }
        return $Installed;
    }
}
