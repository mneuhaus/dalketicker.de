<?php

declare(strict_types=1);

namespace App\Command;

use App\Service\SourceHealth;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Daily check for sources that stopped delivering ({@see SourceHealth}).
 * Prints the problems and exits non-zero when there are any. With --notify
 * the list is also posted as plain text to ALERT_WEBHOOK_URL (an ntfy topic
 * or any endpoint that takes a text body), but only when it differs from the
 * list sent last, so a standing problem does not ring every morning.
 */
#[AsCommand(
    name: 'dalketicker:health',
    description: 'Meldet Quellen, die nichts mehr liefern oder fehlschlagen',
)]
final class HealthCommand extends Command
{
    public function __construct(
        private readonly SourceHealth $health,
        private readonly HttpClientInterface $http,
        #[Autowire('%env(ALERT_WEBHOOK_URL)%')] private readonly string $webhookUrl,
        #[Autowire('%kernel.project_dir%/var/run/health.sent')] private readonly string $stateFile,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('notify', null, InputOption::VALUE_NONE, 'Änderungen an ALERT_WEBHOOK_URL melden');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $problems = $this->health->problems();

        if ($problems === []) {
            $io->success('Alle Quellen liefern.');
        } else {
            $io->listing($problems);
            $io->warning(sprintf('%d Problem(e).', \count($problems)));
        }

        if ($input->getOption('notify')) {
            $this->notify($problems, $io);
        }

        return $problems === [] ? Command::SUCCESS : Command::FAILURE;
    }

    /** @param list<string> $problems */
    private function notify(array $problems, SymfonyStyle $io): void
    {
        if (trim($this->webhookUrl) === '') {
            $io->note('ALERT_WEBHOOK_URL ist nicht gesetzt, es wird nichts gemeldet.');

            return;
        }

        $signature = sha1(implode("\n", $problems));
        $sent = is_file($this->stateFile) ? trim((string) file_get_contents($this->stateFile)) : sha1('');
        if ($signature === $sent) {
            return;
        }

        $this->http->request('POST', $this->webhookUrl, [
            'headers' => ['Title' => $problems === [] ? 'Dalketicker: alles wieder in Ordnung' : sprintf('Dalketicker: %d Problem(e) bei den Quellen', \count($problems))],
            'body' => $problems === [] ? 'Alle Quellen liefern wieder.' : implode("\n", $problems),
            'timeout' => 15,
        ])->getStatusCode();

        @mkdir(\dirname($this->stateFile), 0775, true);
        file_put_contents($this->stateFile, $signature);
        $io->note('Gemeldet.');
    }
}
