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
#[AsCommand(name: 'fonts:search', description: 'Searches the Google Fonts catalog (without a term: popular families)')]
final class SearchCommand extends AbstractCommand
{
    public function __invoke(
        SymfonyStyle $io,
        #[Argument('Name or part of it')] string $term = '',
        #[Option('Category: sans-serif, serif, display, handwriting, monospace')] string $category = '',
    ): int {
        $hits = Fonts::search($term, $category, 40);
        if (!$hits) {
            $io->warning('Nothing found (or the catalog could not be loaded).');

            return Command::FAILURE;
        }
        $io->table(['Id', 'Family', 'Category', 'License', 'Weights', 'Variable', 'Installed'], array_map(static fn (array $f): array => [
            $f['id'], $f['family'], $f['category'], $f['license'], implode(',', $f['weights']), $f['variable'] ? 'yes' : '', null !== Fonts::get($f['id']) ? 'yes' : '',
        ], $hits));

        return Command::SUCCESS;
    }
}
