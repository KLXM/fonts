<?php

namespace Klxm\Fonts\Command;

use Klxm\Fonts\Fonts;
use Klxm\Fonts\Usages;
use Redaxo\Core\Console\AbstractCommand;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

/** @internal */
#[AsCommand(name: 'fonts:list', description: 'Lists the installed fonts with size and users')]
final class ListCommand extends AbstractCommand
{
    public function __invoke(SymfonyStyle $io): int
    {
        $fonts = Fonts::installed();
        if (!$fonts) {
            $io->text('No fonts installed.');
        } else {
            $io->table(['Id', 'Family', 'License', 'Size', 'Styles', 'Used by'], array_map(static fn (string $id, array $f): array => [
                $id, $f['family'], $f['license'], Fonts::size((int) $f['bytes']), Fonts::describe($f), implode(', ', Usages::of($id)) ?: '–',
            ], array_keys($fonts), $fonts));
        }
        if ($missing = Fonts::missing()) {
            $io->warning('Needed but not installed: ' . implode(', ', $missing) . ' – console fonts:sync');
        }
        if ($unused = Fonts::unused()) {
            $io->note('Not used: ' . implode(', ', $unused) . ' – console fonts:remove --unused');
        }

        return Command::SUCCESS;
    }
}
