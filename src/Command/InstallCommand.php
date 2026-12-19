<?php

namespace Klxm\Fonts\Command;

use Klxm\Fonts\Fonts;
use Redaxo\Core\Console\AbstractCommand;
use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

/** @internal */
#[AsCommand(name: 'fonts:install', description: 'Installs a font of the Google Fonts catalog (self-hosted under assets/fonts/)')]
final class InstallCommand extends AbstractCommand
{
    public function __invoke(
        SymfonyStyle $io,
        #[Argument('Id or family, e.g. "space-grotesk" or "Space Grotesk"')] string $font,
        #[Option('Variable font (one file for all weights)')] bool $variable = false,
        #[Option('Also italic')] bool $italic = false,
        #[Option('Weights, comma-separated (default 400,700)')] string $weights = '',
        #[Option('Subsets, comma-separated (default latin,latin-ext)')] string $subsets = '',
    ): int {
        $id = Fonts::resolveId($font);
        if (null === $id) {
            $io->error('Font not found. Search: console fonts:search <name>');

            return Command::FAILURE;
        }
        $list = static fn (string $v): array => array_values(array_filter(array_map(trim(...), explode(',', $v)), static fn (string $x): bool => '' !== $x));
        $opt = ['variable' => $variable, 'styles' => $italic ? ['normal', 'italic'] : ['normal']];
        if ('' !== $weights) {
            $opt['weights'] = $list($weights);
        }
        if ('' !== $subsets) {
            $opt['subsets'] = $list($subsets);
        }
        $r = Fonts::install($id, $opt, 'console');
        if (!$r['ok']) {
            $io->error($r['message']);

            return Command::FAILURE;
        }
        $io->success($r['message'] . ' ' . Fonts::cssUrl($id));

        return Command::SUCCESS;
    }
}
