<?php

namespace Klxm\Fonts\Command;

use Klxm\Fonts\CustomFonts;
use Redaxo\Core\Console\AbstractCommand;
use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

/** @internal */
#[AsCommand(name: 'fonts:add', description: 'Adds an own font from files (woff2, woff, ttf, otf, ZIP; optional CSS) after checking them for the web')]
final class AddCommand extends AbstractCommand
{
    /** @param list<string> $files */
    public function __invoke(
        SymfonyStyle $io,
        #[Argument('Font files, a ZIP archive and/or a CSS file')] array $files,
        #[Option('Font name (default: from the files)')] string $family = '',
        #[Option('sans-serif, serif, display, handwriting or monospace (fallback fonts)')] string $category = 'sans-serif',
        #[Option('License text or note (saved as LICENSE.txt)')] string $license = '',
        #[Option('Confirm that the font may be embedded on this website')] bool $rights = false,
    ): int {
        if (!$rights) {
            $io->error('Confirm with --rights that the font may be embedded on this website (web license).');

            return Command::FAILURE;
        }
        $map = [];
        foreach ($files as $path) {
            if (!is_file($path)) {
                $io->error("Not a file: $path");

                return Command::FAILURE;
            }
            $map[basename($path)] = $path;
        }
        $r = CustomFonts::add($map, $family, $category, $license, 'console');
        foreach ($r['warnings'] as $w) {
            $io->warning($w);
        }
        $r['ok'] ? $io->success($r['message']) : $io->error($r['message']);

        return $r['ok'] ? Command::SUCCESS : Command::FAILURE;
    }
}
