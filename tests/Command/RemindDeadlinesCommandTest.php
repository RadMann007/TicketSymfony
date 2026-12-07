<?php

namespace App\Tests\Command;

use App\Entity\Ticket;
use App\Entity\User;
use App\Enum\TicketStatus;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Bundle\FrameworkBundle\Test\MailerAssertionsTrait;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Mime\Email;

final class RemindDeadlinesCommandTest extends KernelTestCase
{
    use MailerAssertionsTrait;

    /**
     * Date fige pour que les tests ne dépendent ni du jour réel ni du fuseau
     * horaire de la machine.
     */
    private const string NOW = '2026-11-25 10:00:00';

    private EntityManagerInterface $entityManager;

    protected function setUp(): void
    {
        self::bootKernel();

        $this->entityManager = static::getContainer()->get(EntityManagerInterface::class);

        $this->entityManager->createQuery('DELETE FROM App\Entity\Ticket')->execute();
        $this->entityManager->createQuery('DELETE FROM App\Entity\User')->execute();
    }

    public function testSendsOneDigestPerRecipientForTomorrowAndYesterdayTickets(): void
    {
        $owner = $this->createUser('owner@test.com');
        $assignee = $this->createUser('assignee@test.com');

        $overdue = $this->createTicket($owner, 'Ticket en retard', $this->dueDate(-1), assignedTo: $assignee);
        $this->createTicket($owner, 'Ticket pour demain', $this->dueDate(1));

        $this->executeReminderCommand();

        // Un seul e-mail par destinataire, même quand plusieurs tickets le concernent.
        self::assertEmailCount(2);

        $emails = $this->indexByRecipient($this->sentEmails());

        self::assertArrayHasKey('owner@test.com', $emails);
        self::assertArrayHasKey('assignee@test.com', $emails);

        $ownerEmail = $emails['owner@test.com'];
        $assigneeEmail = $emails['assignee@test.com'];

        self::assertSame('Rappel : 2 tickets à échéance', $ownerEmail->getSubject());
        self::assertEmailHtmlBodyContains($ownerEmail, 'Ticket en retard');
        self::assertEmailHtmlBodyContains($ownerEmail, 'Ticket pour demain');

        self::assertSame(
            sprintf('Rappel ticket #%d : Ticket en retard (échéance dépassée de 1 jour(s))', (int) $overdue->getId()),
            $assigneeEmail->getSubject(),
        );
        self::assertEmailHtmlBodyContains($assigneeEmail, 'Ticket en retard');
        self::assertStringNotContainsString('Ticket pour demain', (string) $assigneeEmail->getHtmlBody());

        self::assertSame('no-reply@ticket.local', $ownerEmail->getFrom()[0]->getAddress());
    }

    public function testTomorrowReminderUsesConsistentWordingAndLinksToTicket(): void
    {
        $owner = $this->createUser('owner@test.com');
        $ticket = $this->createTicket($owner, 'Ticket pour demain', $this->dueDate(1));
        $ticketId = (int) $ticket->getId();

        $tester = $this->executeReminderCommand();

        self::assertEmailCount(1);
        $email = $this->firstEmail();

        // Objet, corps et sortie console disent tous « demain ».
        self::assertSame(
            sprintf('Rappel ticket #%d : Ticket pour demain (échéance demain)', $ticketId),
            $email->getSubject(),
        );
        self::assertEmailHtmlBodyContains($email, 'demain');
        self::assertStringContainsString('échéance demain', $tester->getDisplay());

        // Lien direct vers le ticket, généré depuis la commande (DEFAULT_URI).
        self::assertEmailHtmlBodyContains($email, sprintf('http://localhost/ticket/%d/edit', $ticketId));

        // Pas de prénom sur User : formule neutre.
        self::assertEmailHtmlBodyContains($email, 'Bonjour,');
    }

    public function testDoesNotRemindFutureDoneOrDueTodayTickets(): void
    {
        $owner = $this->createUser('owner@test.com');

        $this->createTicket($owner, 'Dans trois jours', $this->dueDate(3));
        $this->createTicket($owner, 'Déjà terminé', $this->dueDate(-1), status: TicketStatus::Done);
        $this->createTicket($owner, 'Échéance aujourd\'hui', $this->dueDate(0));
        $this->createTicket($owner, 'Sans échéance', null);

        $tester = $this->executeReminderCommand();

        self::assertEmailCount(0);
        self::assertStringContainsString('Aucun rappel', $tester->getDisplay());
    }

    public function testDoesNotRemindEveryOverdueDay(): void
    {
        $owner = $this->createUser('owner@test.com');

        // J+2 à J+6 : entre le rappel du lendemain et le rappel hebdomadaire.
        foreach ([2, 3, 4, 5, 6] as $daysLate) {
            $this->createTicket($owner, sprintf('Retard de %d jours', $daysLate), $this->dueDate(-$daysLate));
        }

        $tester = $this->executeReminderCommand();

        self::assertEmailCount(0);
        self::assertStringContainsString('Aucun rappel', $tester->getDisplay());
    }

    public function testRemindsAgainEverySevenDaysLate(): void
    {
        $owner = $this->createUser('owner@test.com');

        $this->createTicket($owner, 'Retard hebdomadaire', $this->dueDate(-7));
        $this->createTicket($owner, 'Retard de huit jours', $this->dueDate(-8));

        $this->executeReminderCommand();

        self::assertEmailCount(1);
        $email = $this->firstEmail();
        self::assertEmailHtmlBodyContains($email, 'Retard hebdomadaire');
        self::assertEmailHtmlBodyContains($email, '7 jour(s)');
        self::assertStringNotContainsString('Retard de huit jours', (string) $email->getHtmlBody());
    }

    public function testSendsOnlyOneEmailWhenAssigneeIsOwner(): void
    {
        $owner = $this->createUser('owner@test.com');

        $this->createTicket($owner, 'Ticket en retard', $this->dueDate(-1), assignedTo: $owner);

        $this->executeReminderCommand();

        self::assertEmailCount(1);
    }

    public function testRemindsInProgressTicketsToo(): void
    {
        $owner = $this->createUser('owner@test.com');

        $this->createTicket($owner, 'En cours à relancer', $this->dueDate(-1), TicketStatus::InProgress);

        $this->executeReminderCommand();

        self::assertEmailCount(1);
        $email = $this->firstEmail();
        self::assertEmailHtmlBodyContains($email, 'En cours à relancer');
    }

    /**
     * Échéance exprimée en jours par rapport à la date figée du test.
     */
    private function dueDate(int $offsetDays): \DateTimeImmutable
    {
        return new \DateTimeImmutable(self::NOW)->modify(sprintf('%+d day', $offsetDays))->setTime(0, 0);
    }

    private function createUser(string $email): User
    {
        $user = new User();
        $user->setEmail($email);
        $user->setPassword('password');

        $this->entityManager->persist($user);
        $this->entityManager->flush();

        return $user;
    }

    private function createTicket(
        User $owner,
        string $name,
        ?\DateTimeImmutable $dueDate,
        TicketStatus $status = TicketStatus::Open,
        ?User $assignedTo = null,
    ): Ticket {
        $ticket = new Ticket();
        $ticket->setName($name);
        $ticket->setCreatedAt(new \DateTimeImmutable(self::NOW));
        $ticket->setStatus($status);
        $ticket->setDueDate($dueDate);
        $ticket->setOwner($owner);
        $ticket->setAssignedTo($assignedTo);

        $this->entityManager->persist($ticket);
        $this->entityManager->flush();

        return $ticket;
    }

    /**
     * @return list<Email>
     */
    private function sentEmails(): array
    {
        return array_values(array_filter(
            self::getMailerMessages(),
            static fn ($message): bool => $message instanceof Email,
        ));
    }

    private function firstEmail(): Email
    {
        $emails = $this->sentEmails();
        self::assertNotEmpty($emails);

        return $emails[0];
    }

    /**
     * @param list<Email> $emails
     *
     * @return array<string, Email>
     */
    private function indexByRecipient(array $emails): array
    {
        $indexed = [];

        foreach ($emails as $email) {
            $indexed[$email->getTo()[0]->getAddress()] = $email;
        }

        return $indexed;
    }

    private function executeReminderCommand(): CommandTester
    {
        // La commande lit l'heure via ClockInterface : on fige le service pour
        // rendre le test indépendant de la date d'exécution.
        static::getContainer()->set('clock', new MockClock(self::NOW));

        $application = new Application(self::$kernel);
        $tester = new CommandTester($application->find('app:tickets:remind-deadlines'));
        $tester->execute([]);
        $tester->assertCommandIsSuccessful();

        return $tester;
    }
}
