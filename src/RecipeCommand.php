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
        if ($this->Operation !== 'list' && !is_string($Name)) { $Output->Writeln($this->GetDescription(), true); return 2; }
        $Recipe = null;
        if (in_array($this->Operation, ['plan', 'apply'], true)) {
            if (!is_string($RepositoryPath) || ($Input->Option('version') !== null && !is_string($Input->Option('version')))) {
                $Output->Writeln($this->GetDescription(), true); return 2;
            }
            $Installed = [];
            foreach (InstalledVersions::getInstalledPackages() as $Package) {
                $Version = InstalledVersions::getVersion($Package);
                if (is_string($Version)) { $Installed[$Package] = $Version; }
            }
            $Recipe = (new RecipeRepository($RepositoryPath))->Load($Name, $Input->Option('version'), $Installed, $Input->Option('allow-contrib') === true);
        }
        $Write = in_array($this->Operation, ['apply', 'remove'], true) && $Input->Option('execute') === true;
        $Expected = filter_var($Input->Option('expected-revision'), FILTER_VALIDATE_INT);
        if ($Write && ($Expected === false || $Expected < 1)) { $Output->Writeln('Provide --expected-revision=N from the preview.', true); return 2; }
        $Bootstrap = Bootstrap::FromDirectory($this->Root);
        $Storage = $Bootstrap->Open();
        try {
            $Manager = new RecipeManager($this->Root, $Storage->Store, $Bootstrap->Key);
            if ($this->Operation === 'list') {
                $Records = [];
                foreach ($Manager->Installed() as $Id => $Record) { $Records[$Id] = array_intersect_key($Record, array_flip(['version', 'channel', 'checksum'])); }
                $Output->Writeln(json_encode($Records, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR)); return 0;
            }
            if (!$Write) {
                $Plan = $this->Operation === 'remove' ? $Manager->PreviewRemoval($Name) : $Manager->Preview($Recipe);
                $Output->Writeln(json_encode($Plan, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)); return 0;
            }
            $Revision = $this->Operation === 'remove' ? $Manager->Remove($Name, $Expected) : $Manager->Apply($Recipe, $Expected);
            $Output->Writeln('Recipe ' . $Name . ': ' . $this->Operation . ' completed; configuration revision=' . $Revision . '.');
            return 0;
        } finally { $Storage->Close(); }
    }
}
