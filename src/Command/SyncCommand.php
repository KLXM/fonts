<?php

namespace Klxm\Fonts\Command;

use Klxm\Fonts\Fonts;
use Redaxo\Core\Console\AbstractCommand;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

use function sprintf;

/** @internal */
#[AsCommand(name: 'fonts:sync', description: 'Installs or extends the fonts the website needs (#[AsFontUsage]); also runs on migrate')]
final class SyncCommand extends AbstractCommand
{
    private const array WORDS = ['present' => 'present', 'install' => 'would be installed', 'update' => 'would be extended',
        'installed' => 'installed', 'updated' => 'extended', 'failed' => 'FAILED'];

    public function __invoke(
        SymfonyStyle $io,
        #[Option('Only show what would happen')] bool $dryRun = false,
    ): int {
        $res = Fonts::sync($dryRun, 'console');
        if (!$res) {
            $io->success('No fonts needed.');

            return Command::SUCCESS;
        }
        $fail = 0;
        foreach ($res as $id => $r) {
            $io->text(sprintf('  %-28s %s%s', $id, self::WORDS[$r['action']] ?? $r['action'], $r['ok'] || '' === $r['message'] ? '' : ' – ' . $r['message']));
            $fail += $r['ok'] ? 0 : 1;
        }
        if ($fail) {
            $io->error($fail . ' font(s) not installed – the fallback fonts apply until then.');

            return Command::FAILURE;
        }
        $io->success($dryRun ? 'Dry run – nothing changed.' : 'Fonts up to date.');

        return Command::SUCCESS;
    }
}
