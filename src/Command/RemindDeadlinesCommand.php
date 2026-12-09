<?php

namespace App\Command;

use App\Entity\Ticket;
use App\Entity\User;
use App\Repository\TicketRepository;
use App\Service\DeadlineCalendar;
use Symfony\Bridge\Twig\Mime\TemplatedEmail;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Address;

/**
 * Envoie un e-mail récapitulatif aux propriétaires et assignés des tickets
 * dont l'échéance est demain, passée de la veille, ou un multiple de sept jours
 * de retard.
 *
 * Un seul message par destinataire et par jour, quel que soit le nombre de
 * tickets concernés.
 */
#[AsCommand(
    name: 'app:tickets:remind-deadlines',
    description: 'Envoie un rappel récapitulatif (J-1, J+1, puis chaque semaine).',
)]
final class RemindDeadlinesCommand extends Command
{
    public function __construct(
        private readonly TicketRepository $tickets,
        private readonly MailerInterface $mailer,
        private readonly ClockInterface $clock,
        #[Autowire('%env(MAILER_FROM)%')]
        private readonly string $from,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $today = $this->clock->now()->setTime(0, 0);

        $tickets = $this->tickets->findDeadlineReminders($today);

        if ([] === $tickets) {
            $io->success('Aucun rappel à envoyer.');

            return Command::SUCCESS;
        }

        /**
         * @var array<string, list<Ticket>>
         */
        $byRecipient = [];

        foreach ($tickets as $ticket) {
            if (null === $ticket->getDueDate()) {
                continue;
            }

            foreach ($this->recipients($ticket) as $recipient) {
                $byRecipient[(string) $recipient->getEmail()][] = $ticket;
            }
        }

        // Ordre stable : facilite la lecture de la sortie et des tests.
        ksort($byRecipient);

        $rows = [];

        foreach ($byRecipient as $email => $recipientTickets) {
            $this->mailer->send($this->createEmail($email, $recipientTickets, $today));

            $rows[] = [
                $email,
                (string) \count($recipientTickets),
                implode(', ', array_map(
                    fn (Ticket $ticket): string => sprintf(
                        '#%d %s (%s)',
                        (int) $ticket->getId(),
                        (string) $ticket->getName(),
                        $this->deadlineLabel(DeadlineCalendar::daysUntil($today, $ticket->getDueDate())),
                    ),
                    $recipientTickets,
                )),
            ];
        }

        $io->table(['Destinataire', 'Tickets', 'Détail'], $rows);
        $io->success(sprintf(
            '%d e-mail(s) récapitulatif(s) envoyé(s) à %d destinataire(s) pour %d ticket(s).',
            \count($byRecipient),
            \count($byRecipient),
            \count($tickets),
        ));

        return Command::SUCCESS;
    }

    /**
     * Propriétaire et assigné, sans doublon quand il s'agit de la même personne.
     *
     * @return list<User>
     */
    private function recipients(Ticket $ticket): array
    {
        $recipients = [];

        foreach ([$ticket->getOwner(), $ticket->getAssignedTo()] as $user) {
            if (!$user instanceof User || null === $user->getEmail()) {
                continue;
            }

            $recipients[$user->getEmail()] = $user;
        }

        return array_values($recipients);
    }

    /**
     * @param list<Ticket> $tickets
     */
    private function createEmail(string $email, array $tickets, \DateTimeImmutable $today): TemplatedEmail
    {
        $entries = array_map(
            function (Ticket $ticket) use ($today): array {
                $daysUntilDue = DeadlineCalendar::daysUntil($today, $ticket->getDueDate());

                return [
                    'ticket' => $ticket,
                    'daysUntilDue' => $daysUntilDue,
                    'deadlineLabel' => $this->deadlineLabel($daysUntilDue),
                ];
            },
            $tickets,
        );

        return new TemplatedEmail()
            ->from(new Address($this->from, 'Suivi des tickets'))
            ->to(new Address($email))
            ->subject($this->subject($entries))
            ->htmlTemplate('email/deadline_reminder.html.twig')
            ->context([
                'tickets' => $entries,
            ]);
    }

    /**
     * @param list<array{ticket: Ticket, daysUntilDue: int, deadlineLabel: string}> $tickets
     */
    private function subject(array $tickets): string
    {
        if (1 === \count($tickets)) {
            $entry = $tickets[0];

            return sprintf(
                'Rappel ticket #%d : %s (%s)',
                (int) $entry['ticket']->getId(),
                (string) $entry['ticket']->getName(),
                $entry['deadlineLabel'],
            );
        }

        return sprintf('Rappel : %d tickets à échéance', \count($tickets));
    }

    private function deadlineLabel(int $daysUntilDue): string
    {
        return match (true) {
            $daysUntilDue < 0 => sprintf('échéance dépassée de %d jour(s)', -$daysUntilDue),
            // La requête ne retient que J-1 ou un retard : le jour même est exclu.
            default => 'échéance demain',
        };
    }
}
