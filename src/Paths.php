<?php
declare(strict_types=1);
namespace GalacticShrine\Ender\Recipes;

/** Every traversed existing component is checked; recipe paths never select bootstrap/private files. */
final class Paths
{
    public static function Relative(string $Path): void
    {
        if ($Path === '' || strlen($Path) > 240 || preg_match('~\A[a-zA-Z0-9_./-]+\z~D', $Path) !== 1) {
            throw new \InvalidArgumentException('Invalid recipe file path.');
        }
        foreach (explode('/', $Path) as $Part) {
            if ($Part === '' || $Part[0] === '.' || str_ends_with($Part, '.')
                || preg_match('/\A(?:CON|PRN|AUX|NUL|COM[0-9]|LPT[0-9])(?:\.|$)/i', $Part)) { throw new \InvalidArgumentException('Unsafe recipe path.'); }
        }
    }
    public static function Target(string $Root, string $Path, bool $Internal = false): string
    {
        self::Relative($Path);
        if (!$Internal && !in_array(explode('/', $Path)[0], ['src', 'resources', 'templates', 'translations', 'public', 'tests'], true)) {
            throw new \InvalidArgumentException('Recipes may copy only application sources/resources; configuration belongs in its store.');
        }
        $Root = realpath($Root) ?: throw new \RuntimeException('Recipe root does not exist.');
        $Current = $Root;
        foreach (explode('/', $Path) as $Part) {
            $Current .= '/' . $Part;
            if (is_link($Current)) { throw new \RuntimeException('Recipe paths cannot traverse symbolic links.'); }
            if (file_exists($Current)) {
                $Real = str_replace('\\', '/', realpath($Current));
                $Base = rtrim(str_replace('\\', '/', $Root), '/');
                if (PHP_OS_FAMILY === 'Windows') { $Real = strtolower($Real); $Base = strtolower($Base); }
                if (!str_starts_with($Real . '/', $Base . '/')) {
                    throw new \RuntimeException('Recipe path escapes the project.');
                }
            }
        }
        return $Current;
    }
    public static function Parents(string $Root, string $Relative): void
    {
        $Parts = explode('/', $Relative); array_pop($Parts); $Path = '';
        foreach ($Parts as $Part) {
            $Path = $Path === '' ? $Part : $Path . '/' . $Part;
            $Target = self::Target($Root, $Path, true);
            if (!is_dir($Target) && !mkdir($Target, 0700)) { throw new \RuntimeException('Cannot create recipe directory.'); }
        }
    }
}
