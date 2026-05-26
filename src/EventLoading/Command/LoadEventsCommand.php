<?php

declare(strict_types=1);

namespace App\EventLoading\Command;

use App\EventLoading\Loader\EventLoader;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Command\SignalableCommandInterface;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Runs the event loader as a long-running console command.
 *
 * Handles SIGTERM and SIGINT for clean shutdown. The loader finishes
 * the current source and then exits. The shutdown does not lose data
 * because the storage commit is atomic with the cursor advance.
 *
 * To run in production:
 *   bin/console events:load
 *
 * To stop the loader, send SIGTERM (kill <pid>) or press Ctrl+C.
 */
#[AsCommand(
    name: 'events:load',
    description: 'Loads events from remote sources into the central database.',
)]
final class LoadEventsCommand extends Command implements SignalableCommandInterface
{
    private bool $shutdownRequested = false;

    public function __construct(
        private readonly EventLoader $loader,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $io->title('Event loader started');
        $io->writeln('Send SIGTERM or press Ctrl+C to stop.');

        $this->loader->run(fn (): bool => !$this->shutdownRequested);

        $io->success('Event loader stopped cleanly.');

        return Command::SUCCESS;
    }

    public function getSubscribedSignals(): array
    {
        return [\SIGTERM, \SIGINT];
    }

    public function handleSignal(int $signal, int|false $previousExitCode = 0): int|false
    {
        // Do not exit right away. Set the flag and let the loader return on its own.
        // The loader checks the flag between sources. So shutdown is fast.
        $this->shutdownRequested = true;

        // Returning false tells the console to keep going. The process exits
        // when execute() returns.
        return false;
    }
}
