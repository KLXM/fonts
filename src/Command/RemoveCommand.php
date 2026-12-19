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
#[AsCommand(name: 'fonts:remove', description: 'Removes an installed font, or with --unused all fonts nobody uses')]
final class RemoveCommand extends AbstractCommand
{
    public function __invoke(
        SymfonyStyle $io,
        #[Argument('Id of the font')] string $font = '',
        #[Option('Remove all fonts no user (#[AsFontUsage]) needs')] bool $unused = false,
        #[Option('Remove even if in use')] bool $force = false,
        #[Option('With --unused: only show what would be removed')] bool $dryRun = false,
    ): int {
        if ($unused) {
            $ids = Fonts::clean($dryRun);
            $io->success(!$ids ? 'No unused fonts.' : ($dryRun ? 'Would remove: ' : 'Removed: ') . implode(', ', $ids));

            return Command::SUCCESS;
        }
        if ('' === $font) {
            $io->error('Give the id of a font or --unused.');

            return Command::FAILURE;
        }
        $r = Fonts::remove(Fonts::resolveId($font, true) ?? '', $force);
        $r['ok'] ? $io->success($r['message']) : $io->error($r['message'] . ' (--force)');

        return $r['ok'] ? Command::SUCCESS : Command::FAILURE;
    }
}
