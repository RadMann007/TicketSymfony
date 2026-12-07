<?php

namespace App\Tests\Controller;

use App\Entity\Attachment;
use App\Entity\Comment;
use App\Entity\Tag;
use App\Entity\Ticket;
use App\Entity\TicketEvent;
use App\Entity\User;
use App\Enum\TagColor;
use App\Enum\TicketPriority;
use App\Enum\TicketStatus;
use App\Repository\AttachmentRepository;
use App\Repository\TicketEventRepository;
use App\Repository\TicketRepository;
use App\Service\AttachmentStorage;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Form;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

final class TicketControllerTest extends WebTestCase
{
    private $client;
    private EntityManagerInterface $entityManager;
    private UserPasswordHasherInterface $passwordHasher;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->entityManager = static::getContainer()->get(EntityManagerInterface::class);
        $this->passwordHasher = static::getContainer()->get(UserPasswordHasherInterface::class);

        $this->entityManager->createQuery('DELETE FROM App\Entity\Ticket')->execute();
        $this->entityManager->createQuery('DELETE FROM App\Entity\Tag')->execute();
        $this->entityManager->createQuery('DELETE FROM App\Entity\User')->execute();
    }

    private function tickTag(Form $form, Tag $tag, bool $checked = true): void
    {
        foreach ($form['ticket[tags]'] as $field) {
            if (in_array((string) $tag->getId(), $field->availableOptionValues(), true)) {
                $checked ? $field->tick() : $field->untick();

                return;
            }
        }

        self::fail(sprintf('Étiquette #%d absente du formulaire.', $tag->getId()));
    }

    private function createTag(string $name = 'Bug', TagColor $color = TagColor::Red): Tag
    {
        $tag = new Tag();
        $tag->setName($name);
        $tag->setColor($color);

        $this->entityManager->persist($tag);
        $this->entityManager->flush();

        return $tag;
    }

    private function createUser(string $email = 'user@test.com', string $password = 'password', array $roles = []): User
    {
        $user = new User();
        $user->setEmail($email);
        $user->setRoles($roles);
        $user->setPassword($this->passwordHasher->hashPassword($user, $password));

        $this->entityManager->persist($user);
        $this->entityManager->flush();

        return $user;
    }

    private function createTicket(
        User $owner,
        string $name = 'Ticket test',
        ?string $comment = null,
        TicketStatus $status = TicketStatus::Open,
        ?TicketPriority $priority = null,
        ?DateTimeImmutable $dueDate = null,
    ): Ticket {
        $ticket = new Ticket();
        $ticket->setName($name);
        $ticket->setStatus($status);
        $ticket->setCreatedAt(new DateTimeImmutable());
        $ticket->setOwner($owner);
        $ticket->setComment($comment);

        if (null !== $priority) {
            $ticket->setPriority($priority);
        }

        $ticket->setDueDate($dueDate);

        $this->entityManager->persist($ticket);
        $this->entityManager->flush();

        return $ticket;
    }

    public function testIndexRedirectsToLoginWhenUnauthenticated(): void
    {
        $this->client->request('GET', '/');

        self::assertResponseRedirects('/login');
    }

    public function testIndexIsSuccessfulForAuthenticatedUser(): void
    {
        $user = $this->createUser();
        $this->client->loginUser($user);

        $this->client->request('GET', '/');

        self::assertResponseIsSuccessful();
    }

    public function testIndexShowsOnlyCurrentUserTickets(): void
    {
        $user = $this->createUser('user@test.com');
        $other = $this->createUser('other@test.com');

        $this->createTicket($user, 'My ticket');
        $this->createTicket($other, 'Other ticket');

        $this->client->loginUser($user);
        $this->client->request('GET', '/');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'My ticket');
        self::assertSelectorTextNotContains('body', 'Other ticket');
    }

    public function testIndexSearchFiltersTickets(): void
    {
        $user = $this->createUser();
        $this->createTicket($user, 'Printer broken');
        $this->createTicket($user, 'Network issue');

        $this->client->loginUser($user);
        $this->client->request('GET', '/', ['q' => 'Printer']);

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'Printer broken');
        self::assertSelectorTextNotContains('body', 'Network issue');
    }

    public function testIndexFiltersByPriority(): void
    {
        $user = $this->createUser();
        $this->createTicket($user, 'Ticket urgent', null, TicketStatus::Open, TicketPriority::High);
        $this->createTicket($user, 'Ticket secondaire', null, TicketStatus::Open, TicketPriority::Low);

        $this->client->loginUser($user);
        $this->client->request('GET', '/', ['priority' => 'high']);

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'Ticket urgent');
        self::assertSelectorTextNotContains('body', 'Ticket secondaire');
    }

    public function testIndexFiltersOverdueTickets(): void
    {
        $user = $this->createUser();
        $this->createTicket($user, 'Ticket en retard', null, TicketStatus::Open, null, new DateTimeImmutable('-3 days'));
        $this->createTicket($user, 'Ticket à venir', null, TicketStatus::Open, null, new DateTimeImmutable('+3 days'));
        $this->createTicket($user, 'Retard déjà réglé', null, TicketStatus::Done, null, new DateTimeImmutable('-3 days'));

        $this->client->loginUser($user);
        $this->client->request('GET', '/', ['overdue' => '1']);

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'Ticket en retard');
        self::assertSelectorTextNotContains('body', 'Ticket à venir');
        self::assertSelectorTextNotContains('body', 'Retard déjà réglé');
    }

    public function testIndexSortsByPriority(): void
    {
        $user = $this->createUser();
        $this->createTicket($user, 'Priorité basse', null, TicketStatus::Open, TicketPriority::Low);
        $this->createTicket($user, 'Priorité haute', null, TicketStatus::Open, TicketPriority::High);

        $this->client->loginUser($user);
        $this->client->request('GET', '/', ['tri' => 'priority']);

        self::assertResponseIsSuccessful();

        $ordered = static::getContainer()->get(TicketRepository::class)
            ->findVisibleTo($user, null, null, false, TicketRepository::SORT_PRIORITY);
        self::assertSame(
            ['Priorité haute', 'Priorité basse'],
            array_map(static fn (Ticket $ticket): ?string => $ticket->getName(), $ordered)
        );

        $html = (string) $this->client->getResponse()->getContent();
        self::assertLessThan(
            mb_strpos($html, 'Priorité basse'),
            mb_strpos($html, 'Priorité haute'),
            'Le ticket de priorité haute doit apparaître avant celui de priorité basse.'
        );
    }

    public function testNewGetDisplaysForm(): void
    {
        $user = $this->createUser();
        $this->client->loginUser($user);

        $this->client->request('GET', '/ticket/new');

        self::assertResponseIsSuccessful();
    }

    public function testCreateTicketPersistsAndRedirects(): void
    {
        $user = $this->createUser();
        $this->client->loginUser($user);

        $crawler = $this->client->request('GET', '/ticket/new');
        $form = $crawler->selectButton('Ajouter le ticket')->form();
        $form['ticket[name]'] = 'New ticket from test';
        $form['ticket[comment]'] = 'A comment';
        $form['ticket[status]']->select('in_progress');
        $form['ticket[priority]']->select('high');
        $form['ticket[dueDate]'] = '2026-12-31';

        $this->client->submit($form);

        self::assertResponseRedirects('/');

        $this->client->followRedirect();
        self::assertSelectorTextContains('body', 'Le ticket a bien été créé !');

        $ticketRepository = static::getContainer()->get(TicketRepository::class);
        $tickets = $ticketRepository->findByOwner($user);
        self::assertCount(1, $tickets);
        self::assertSame('New ticket from test', $tickets[0]->getName());
        self::assertSame(TicketStatus::InProgress, $tickets[0]->getStatus());
        self::assertSame(TicketPriority::High, $tickets[0]->getPriority());
        self::assertSame('2026-12-31', $tickets[0]->getDueDate()?->format('Y-m-d'));
    }

    public function testEditGetDisplaysTicket(): void
    {
        $user = $this->createUser();
        $ticket = $this->createTicket($user, 'Editable ticket');

        $this->client->loginUser($user);
        $this->client->request('GET', '/ticket/' . $ticket->getId() . '/edit');

        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Editable ticket', (string) $this->client->getResponse()->getContent());
    }

    public function testEditPostUpdatesTicket(): void
    {
        $user = $this->createUser();
        $ticket = $this->createTicket($user, 'Old name');

        $this->client->loginUser($user);

        $crawler = $this->client->request('GET', '/ticket/' . $ticket->getId() . '/edit');
        $form = $crawler->selectButton('Enregistrer les modifications')->form();
        $form['ticket[name]'] = 'Updated name';
        $form['ticket[comment]'] = 'Updated comment';
        $form['ticket[priority]']->select('high');
        $form['ticket[dueDate]'] = '2026-12-24';

        $this->client->submit($form);

        self::assertResponseRedirects('/ticket/' . $ticket->getId() . '/edit');

        $ticketRepository = static::getContainer()->get(TicketRepository::class);
        $updatedTicket = $ticketRepository->find($ticket->getId());
        self::assertSame('Updated name', $updatedTicket->getName());
        self::assertSame('Updated comment', $updatedTicket->getComment());
        self::assertSame(TicketPriority::High, $updatedTicket->getPriority());
        self::assertSame('2026-12-24', $updatedTicket->getDueDate()?->format('Y-m-d'));
    }

    public function testHistoryRecordsHumanReadableValues(): void
    {
        $admin = $this->createUser('admin@test.com', 'password', ['ROLE_ADMIN']);
        $owner = $this->createUser('owner@test.com');
        $ticket = $this->createTicket($owner, 'Ticket avec historique');
        $ticketId = $ticket->getId();

        $this->client->loginUser($admin);

        $crawler = $this->client->request('GET', '/ticket/' . $ticketId . '/edit');
        $form = $crawler->selectButton('Enregistrer les modifications')->form();
        $form['ticket[priority]']->select('high');
        $form['ticket[dueDate]'] = '2027-01-15';
        $form['ticket[assignedTo]']->select((string) $owner->getId());
        $this->client->submit($form);

        self::assertResponseRedirects('/ticket/' . $ticketId . '/edit');

        $this->client->loginUser($owner);
        $crawler = $this->client->request('GET', '/');
        $token = $crawler
            ->filter('form[action*="/ticket/' . $ticketId . '/status"] input[name="_token"]')
            ->attr('value');
        $this->client->request('POST', '/ticket/' . $ticketId . '/status', [
            '_token' => $token,
            'status' => 'done',
        ]);

        $events = static::getContainer()->get(TicketEventRepository::class)->findBy(['ticket' => $ticketId]);
        $byType = [];
        foreach ($events as $event) {
            $byType[$event->getType()] = $event;
        }

        self::assertSame('Normale', $byType[TicketEvent::TYPE_PRIORITY_CHANGED]->getOldValue());
        self::assertSame('Haute', $byType[TicketEvent::TYPE_PRIORITY_CHANGED]->getNewValue());

        self::assertSame('Aucune', $byType[TicketEvent::TYPE_DUE_DATE_CHANGED]->getOldValue());
        self::assertSame('15/01/2027', $byType[TicketEvent::TYPE_DUE_DATE_CHANGED]->getNewValue());

        self::assertSame('Non assigné', $byType[TicketEvent::TYPE_ASSIGNED]->getOldValue());
        self::assertSame('owner@test.com', $byType[TicketEvent::TYPE_ASSIGNED]->getNewValue());

        self::assertSame('Ouvert', $byType[TicketEvent::TYPE_STATUS_CHANGED]->getOldValue());
        self::assertSame('Terminé', $byType[TicketEvent::TYPE_STATUS_CHANGED]->getNewValue());    }

    public function testDeleteWithValidCsrfDeletesTicket(): void
    {
        $user = $this->createUser();
        $ticket = $this->createTicket($user, 'To delete');

        $this->client->loginUser($user);

        $crawler = $this->client->request('GET', '/');
        $token = $crawler->filter('form[action*="/ticket/' . $ticket->getId() . '/delete"] input[name="_token"]')->attr('value');

        $this->client->request('POST', '/ticket/' . $ticket->getId() . '/delete', [
            '_token' => $token,
        ]);

        self::assertResponseRedirects('/');

        $ticketRepository = static::getContainer()->get(TicketRepository::class);
        self::assertNull($ticketRepository->find($ticket->getId()));
    }

    public function testDeleteWithInvalidCsrfDoesNotDelete(): void
    {
        $user = $this->createUser();
        $ticket = $this->createTicket($user, 'Keep me');

        $this->client->loginUser($user);

        $this->client->request('POST', '/ticket/' . $ticket->getId() . '/delete', [
            '_token' => 'invalid-token',
        ]);

        self::assertResponseRedirects('/');

        $ticketRepository = static::getContainer()->get(TicketRepository::class);
        self::assertNotNull($ticketRepository->find($ticket->getId()));
    }

    public function testEditByNonOwnerIsForbidden(): void
    {
        $owner = $this->createUser('owner@test.com');
        $other = $this->createUser('other@test.com');
        $ticket = $this->createTicket($owner, 'Ticket privé');

        $this->client->loginUser($other);

        $this->client->request('GET', '/ticket/' . $ticket->getId() . '/edit');
        self::assertResponseStatusCodeSame(403);

        $this->client->request('POST', '/ticket/' . $ticket->getId() . '/edit', [
            'ticket' => [
                'name' => 'Ticket piraté',
                'comment' => 'Modification non autorisée.',
            ],
        ]);
        self::assertResponseStatusCodeSame(403);

        $this->entityManager->clear();
        $updated = $this->entityManager->getRepository(Ticket::class)->find($ticket->getId());
        self::assertSame('Ticket privé', $updated->getName());
    }

    public function testDeleteByNonOwnerIsForbidden(): void
    {
        $owner = $this->createUser('owner@test.com');
        $other = $this->createUser('other@test.com');
        $ticket = $this->createTicket($owner, 'Owner ticket');

        $this->client->loginUser($other);

        $this->client->request('POST', '/ticket/' . $ticket->getId() . '/delete', [
            '_token' => 'dummy',
        ]);

        self::assertResponseStatusCodeSame(403);
    }

    public function testStatusCycleMovesToNextState(): void
    {
        $user = $this->createUser();
        $ticket = $this->createTicket($user, 'Cycle me');

        $this->client->loginUser($user);

        $crawler = $this->client->request('GET', '/');
        $token = $crawler->filter('form[action*="/ticket/' . $ticket->getId() . '/status"] input[name="_token"]')->attr('value');

        $this->client->request('POST', '/ticket/' . $ticket->getId() . '/status', [
            '_token' => $token,
        ]);

        self::assertResponseRedirects('/');

        $ticketRepository = static::getContainer()->get(TicketRepository::class);
        $updatedTicket = $ticketRepository->find($ticket->getId());
        self::assertSame(TicketStatus::InProgress, $updatedTicket->getStatus());

        // Un second clic termine le ticket.
        $this->client->request('POST', '/ticket/' . $ticket->getId() . '/status', [
            '_token' => $token,
        ]);

        $this->entityManager->clear();
        $updatedTicket = $this->entityManager->getRepository(Ticket::class)->find($ticket->getId());
        self::assertSame(TicketStatus::Done, $updatedTicket->getStatus());
        self::assertNotNull($updatedTicket->getCompletedAt());
    }

    public function testStatusCanBeSetExplicitly(): void
    {
        $user = $this->createUser();
        $ticket = $this->createTicket($user, 'Choisir mon statut');

        $this->client->loginUser($user);

        $crawler = $this->client->request('GET', '/');
        $token = $crawler->filter('form[action*="/ticket/' . $ticket->getId() . '/status"] input[name="_token"]')->attr('value');

        $this->client->request('POST', '/ticket/' . $ticket->getId() . '/status', [
            '_token' => $token,
            'status' => 'done',
        ]);

        self::assertResponseRedirects('/');

        $this->entityManager->clear();
        $updated = $this->entityManager->getRepository(Ticket::class)->find($ticket->getId());
        self::assertSame(TicketStatus::Done, $updated->getStatus());
    }

    public function testStatusChangeReturnsJsonForAjaxRequests(): void
    {
        $user = $this->createUser();
        $ticket = $this->createTicket($user, 'Carte Kanban');

        $this->client->loginUser($user);

        $crawler = $this->client->request('GET', '/');
        $token = $crawler->filter('form[action*="/ticket/' . $ticket->getId() . '/status"] input[name="_token"]')->attr('value');

        $this->client->request(
            'POST',
            '/ticket/' . $ticket->getId() . '/status',
            ['_token' => $token, 'status' => 'in_progress'],
            server: ['HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest', 'HTTP_ACCEPT' => 'application/json'],
        );

        self::assertResponseIsSuccessful();
        $payload = json_decode((string) $this->client->getResponse()->getContent(), true);
        self::assertSame('in_progress', $payload['status']);
        self::assertSame('En cours', $payload['label']);

        $this->entityManager->clear();
        self::assertSame(
            TicketStatus::InProgress,
            $this->entityManager->getRepository(Ticket::class)->find($ticket->getId())->getStatus(),
        );
    }

    public function testStatusChangeWithInvalidCsrfKeepsStatus(): void
    {
        $user = $this->createUser();
        $ticket = $this->createTicket($user, 'Protégé');

        $this->client->loginUser($user);

        $this->client->request('POST', '/ticket/' . $ticket->getId() . '/status', [
            '_token' => 'invalid-token',
            'status' => 'done',
        ]);

        self::assertResponseRedirects('/');

        $this->entityManager->clear();
        $updated = $this->entityManager->getRepository(Ticket::class)->find($ticket->getId());
        self::assertSame(TicketStatus::Open, $updated->getStatus());
    }

    public function testStatusChangeWithInvalidCsrfReturnsBadRequestForAjax(): void
    {
        $user = $this->createUser();
        $ticket = $this->createTicket($user, 'Protégé AJAX');

        $this->client->loginUser($user);

        $this->client->request(
            'POST',
            '/ticket/' . $ticket->getId() . '/status',
            ['_token' => 'invalid-token', 'status' => 'done'],
            server: ['HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest', 'HTTP_ACCEPT' => 'application/json'],
        );

        self::assertResponseStatusCodeSame(400);
    }

    public function testStatusChangePreservesSearchQuery(): void
    {
        $user = $this->createUser();
        $ticket = $this->createTicket($user, 'Toggle me');

        $this->client->loginUser($user);

        $crawler = $this->client->request('GET', '/');
        $token = $crawler->filter('form[action*="/ticket/' . $ticket->getId() . '/status"] input[name="_token"]')->attr('value');

        $this->client->request('POST', '/ticket/' . $ticket->getId() . '/status', [
            '_token' => $token,
            '_q' => 'search-term',
        ]);

        self::assertResponseRedirects('/?q=search-term');
    }

    public function testStatusChangeByNonOwnerIsForbidden(): void
    {
        $owner = $this->createUser('owner@test.com');
        $other = $this->createUser('other@test.com');
        $ticket = $this->createTicket($owner, 'Owner ticket');

        $this->client->loginUser($other);

        $this->client->request('POST', '/ticket/' . $ticket->getId() . '/status', [
            '_token' => 'dummy',
        ]);

        self::assertResponseStatusCodeSame(403);
    }

    public function testAdminCanAssignTicket(): void
    {
        $admin = $this->createUser('admin@test.com', 'password', ['ROLE_ADMIN']);
        $owner = $this->createUser('owner@test.com');
        $assignee = $this->createUser('assignee@test.com');
        $assigneeId = $assignee->getId();
        $ticket = $this->createTicket($owner, 'Ticket à assigner');

        $this->client->loginUser($admin);

        $crawler = $this->client->request('GET', '/ticket/' . $ticket->getId() . '/edit');
        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('select[name="ticket[assignedTo]"]'));

        $form = $crawler->selectButton('Enregistrer les modifications')->form();
        $form['ticket[assignedTo]']->select((string) $assigneeId);
        $this->client->submit($form);

        self::assertResponseRedirects('/ticket/' . $ticket->getId() . '/edit');

        $this->entityManager->clear();
        $updated = $this->entityManager->getRepository(Ticket::class)->find($ticket->getId());
        self::assertNotNull($updated->getAssignedTo());
        self::assertSame($assigneeId, $updated->getAssignedTo()->getId());
    }

    public function testOwnerDoesNotSeeAssignmentField(): void
    {
        $owner = $this->createUser('owner@test.com');
        $ticket = $this->createTicket($owner, 'Ticket non assignable');

        $this->client->loginUser($owner);

        $crawler = $this->client->request('GET', '/ticket/' . $ticket->getId() . '/edit');

        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('select[name="ticket[assignedTo]"]'));
    }

    public function testAssigneeSeesTicketAndCanToggleIt(): void
    {
        $owner = $this->createUser('owner@test.com');
        $assignee = $this->createUser('assignee@test.com');
        $ticket = $this->createTicket($owner, 'Ticket assigné', null, TicketStatus::Open);
        $ticket->setAssignedTo($assignee);
        $this->entityManager->flush();

        $this->client->loginUser($assignee);

        $crawler = $this->client->request('GET', '/');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'Ticket assigné');

        $token = $crawler->filter('form[action*="/ticket/' . $ticket->getId() . '/status"] input[name="_token"]')->attr('value');

        $this->client->request('POST', '/ticket/' . $ticket->getId() . '/status', [
            '_token' => $token,
        ]);

        self::assertResponseRedirects('/');

        $this->entityManager->clear();
        $updated = $this->entityManager->getRepository(Ticket::class)->find($ticket->getId());
        self::assertSame(TicketStatus::InProgress, $updated->getStatus());
    }

    public function testAssigneeCannotDeleteTicket(): void
    {
        $owner = $this->createUser('owner@test.com');
        $assignee = $this->createUser('assignee@test.com');
        $ticket = $this->createTicket($owner, 'Ticket assigné');
        $ticket->setAssignedTo($assignee);
        $this->entityManager->flush();

        $this->client->loginUser($assignee);

        $this->client->request('POST', '/ticket/' . $ticket->getId() . '/delete', [
            '_token' => 'dummy',
        ]);

        self::assertResponseStatusCodeSame(403);
    }

    public function testOwnerCanAddComment(): void
    {
        $owner = $this->createUser();
        $ticket = $this->createTicket($owner, 'Ticket commenté');

        $this->client->loginUser($owner);

        $crawler = $this->client->request('GET', '/ticket/' . $ticket->getId() . '/edit');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'Aucun commentaire pour le moment.');

        $form = $crawler->selectButton('Publier')->form();
        $form['comment[content]'] = 'Un premier commentaire.';
        $this->client->submit($form);

        self::assertResponseRedirects('/ticket/' . $ticket->getId() . '/edit');

        $this->client->followRedirect();
        self::assertSelectorTextContains('body', 'Un premier commentaire.');
        self::assertSelectorTextContains('body', 'Commentaire ajouté.');
    }

    public function testNonOwnerCannotAddComment(): void
    {
        $owner = $this->createUser('owner@test.com');
        $other = $this->createUser('other@test.com');
        $ticket = $this->createTicket($owner, 'Ticket privé');

        $this->client->loginUser($other);

        $this->client->request('POST', '/ticket/' . $ticket->getId() . '/comment', [
            'comment' => ['content' => 'Je ne devrais pas pouvoir.'],
        ]);

        self::assertResponseStatusCodeSame(403);
    }

    public function testEmptyCommentIsRejected(): void
    {
        $owner = $this->createUser();
        $ticket = $this->createTicket($owner, 'Ticket sans commentaire');

        $this->client->loginUser($owner);

        $crawler = $this->client->request('GET', '/ticket/' . $ticket->getId() . '/edit');
        $token = $crawler->filter('form[name="comment"] input[name="comment[_token]"]')->attr('value');

        $this->client->request('POST', '/ticket/' . $ticket->getId() . '/comment', [
            'comment' => [
                'content' => '',
                '_token' => $token,
            ],
        ]);

        self::assertResponseRedirects('/ticket/' . $ticket->getId() . '/edit');

        $this->client->followRedirect();
        self::assertSelectorTextContains('body', 'Le commentaire ne peut pas être vide.');

        self::assertSame(0, $this->entityManager->getRepository(Comment::class)->count([]));
    }

    public function testExportNeutralizesSpreadsheetFormulas(): void
    {
        $owner = $this->createUser();
        $malicious = $this->createTicket($owner, "=cmd|' /C calc'!A0", '@SUM(1+1)');
        $normal = $this->createTicket($owner, 'Ticket normal', 'Commentaire normal');
        $dated = $this->createTicket(
            $owner,
            'Ticket planifié',
            null,
            TicketStatus::Open,
            TicketPriority::High,
            new DateTimeImmutable('2026-12-31'),
        );

        $this->client->loginUser($owner);
        $this->client->request('GET', '/ticket/export');

        self::assertResponseIsSuccessful();
        self::assertStringStartsWith('text/csv', (string) $this->client->getResponse()->headers->get('Content-Type'));

        $csv = (string) $this->client->getResponse()->getContent();

        $lines = preg_split('/\r\n|\n/', trim($csv));
        // Les colonnes sont repérées par leur en-tête : l'ordre du CSV peut
        // évoluer sans casser le test.
        $headers = str_getcsv((string) array_shift($lines), ';', '"', '');
        // La première colonne porte le BOM UTF-8 ajouté pour Excel.
        $headers[0] = ltrim($headers[0], "\xEF\xBB\xBF");
        $rows = [];
        foreach ($lines as $line) {
            $values = str_getcsv($line, ';', '"', '');
            $row = array_combine($headers, $values);
            $rows[(int) $row['ID']] = $row;
        }

        $maliciousRow = $rows[$malicious->getId()];
        self::assertSame("'=cmd|' /C calc'!A0", $maliciousRow['Nom']);
        self::assertSame("'@SUM(1+1)", $maliciousRow['Commentaire']);

        $normalRow = $rows[$normal->getId()];
        self::assertSame('Ticket normal', $normalRow['Nom']);
        self::assertSame('Commentaire normal', $normalRow['Commentaire']);
        self::assertSame('Normale', $normalRow['Priorité']);
        self::assertSame('', $normalRow['Échéance']);

        $datedRow = $rows[$dated->getId()];
        self::assertSame('Haute', $datedRow['Priorité']);
        self::assertSame('31/12/2026', $datedRow['Échéance']);
    }

    public function testExportRespectsMultipleTagFilter(): void
    {
        $owner = $this->createUser();
        $bug = $this->createTag('Bug');
        $improvement = $this->createTag('Amélioration', TagColor::Green);

        $both = $this->createTicket($owner, 'Ticket avec les deux');
        $both->addTag($bug);
        $both->addTag($improvement);

        $onlyBug = $this->createTicket($owner, 'Ticket avec une seule');
        $onlyBug->addTag($bug);
        $this->entityManager->flush();

        $this->client->loginUser($owner);
        $this->client->request('GET', '/ticket/export', [
            'tag' => $bug->getId() . ',' . $improvement->getId(),
        ]);

        $csv = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString('Ticket avec les deux', $csv);
        self::assertStringNotContainsString('Ticket avec une seule', $csv);
    }

    public function testExportWithUnknownTagReturnsNoRow(): void
    {
        $owner = $this->createUser();
        $bug = $this->createTag('Bug');
        $ticket = $this->createTicket($owner, 'Ticket étiqueté');
        $ticket->addTag($bug);
        $this->entityManager->flush();

        $this->client->loginUser($owner);

        // Étiquette entièrement inconnue, puis mélange valide/inconnu : dans
        // les deux cas l'export ne doit pas retomber sur « tous les tickets ».
        foreach (['999999', $bug->getId() . ',999999'] as $tagParam) {
            $this->client->request('GET', '/ticket/export', ['tag' => $tagParam]);
            $csv = (string) $this->client->getResponse()->getContent();
            self::assertStringNotContainsString('Ticket étiqueté', $csv);
        }
    }

    public function testExportLoadsTagsWithoutOneQueryPerTicket(): void
    {
        $owner = $this->createUser();
        $bug = $this->createTag('Bug');

        for ($i = 1; $i <= 15; ++$i) {
            $ticket = $this->createTicket($owner, 'Ticket ' . $i);
            $ticket->addTag($bug);
        }
        $this->entityManager->flush();

        $this->client->loginUser($owner);

        // Un premier appel démarre le noyau et laisse le collecteur se vider :
        // le profil du second ne contient que la requête mesurée, pas le setup.
        $this->client->request('GET', '/ticket/export');

        $this->client->enableProfiler();
        $this->client->request('GET', '/ticket/export');

        self::assertResponseIsSuccessful();

        $queryCount = $this->client->getProfile()->getCollector('db')->getQueryCount();
        self::assertLessThanOrEqual(10, $queryCount, sprintf(
            'L\'export a exécuté %d requêtes pour 15 tickets étiquetés : les étiquettes sont chargées en N+1.',
            $queryCount,
        ));
    }

    public function testKanbanLoadsTagsWithoutOneQueryPerTicket(): void
    {
        $owner = $this->createUser();
        $bug = $this->createTag('Bug');

        for ($i = 1; $i <= 15; ++$i) {
            $ticket = $this->createTicket($owner, 'Carte ' . $i);
            $ticket->addTag($bug);
        }
        $this->entityManager->flush();

        $this->client->loginUser($owner);

        // Idem : le premier appel initialise le noyau, le second est profilé.
        $this->client->request('GET', '/tickets/kanban');

        $this->client->enableProfiler();
        $this->client->request('GET', '/tickets/kanban');

        self::assertResponseIsSuccessful();

        $queryCount = $this->client->getProfile()->getCollector('db')->getQueryCount();
        self::assertLessThanOrEqual(10, $queryCount, sprintf(
            'Le Kanban a exécuté %d requêtes pour 15 tickets étiquetés : les étiquettes sont chargées en N+1.',
            $queryCount,
        ));
    }

    public function testUploadAndDeleteAttachment(): void
    {
        $user = $this->createUser();
        $ticket = $this->createTicket($user, 'Ticket avec pièce jointe');

        $this->client->loginUser($user);

        $tmp = sys_get_temp_dir() . '/note.txt';
        file_put_contents($tmp, 'hello world');

        $crawler = $this->client->request('GET', '/ticket/' . $ticket->getId() . '/edit');
        $form = $crawler->selectButton('Envoyer')->form();
        $form['attachment_upload[file]']->upload($tmp);
        $this->client->submit($form);

        self::assertResponseRedirects('/ticket/' . $ticket->getId() . '/edit');

        $attachmentRepository = static::getContainer()->get(AttachmentRepository::class);
        $attachments = $attachmentRepository->findBy(['ticket' => $ticket]);
        self::assertCount(1, $attachments);
        self::assertSame('note.txt', $attachments[0]->getOriginalName());

        $storage = static::getContainer()->get(AttachmentStorage::class);
        $storedPath = $storage->path($attachments[0]->getStoredName());
        self::assertFileExists($storedPath);

        $this->client->request('GET', '/ticket/attachment/' . $attachments[0]->getId() . '/download');
        self::assertResponseIsSuccessful();

        $crawler = $this->client->request('GET', '/ticket/' . $ticket->getId() . '/edit');
        $token = $crawler
            ->filter('form[action*="/ticket/attachment/' . $attachments[0]->getId() . '/delete"] input[name="_token"]')
            ->attr('value');

        $this->client->request('POST', '/ticket/attachment/' . $attachments[0]->getId() . '/delete', [
            '_token' => $token,
        ]);

        self::assertResponseRedirects('/ticket/' . $ticket->getId() . '/edit');
        self::assertCount(0, $attachmentRepository->findBy(['ticket' => $ticket]));
        self::assertFileDoesNotExist($storedPath);
    }

    public function testDeletingTicketRemovesAttachmentFiles(): void
    {
        $user = $this->createUser();
        $ticket = $this->createTicket($user, 'Ticket à supprimer avec fichier');
        $ticketId = $ticket->getId();

        $this->client->loginUser($user);

        $tmp = sys_get_temp_dir() . '/facture.txt';
        file_put_contents($tmp, 'facture');

        $crawler = $this->client->request('GET', '/ticket/' . $ticketId . '/edit');
        $form = $crawler->selectButton('Envoyer')->form();
        $form['attachment_upload[file]']->upload($tmp);
        $this->client->submit($form);

        self::assertResponseRedirects('/ticket/' . $ticketId . '/edit');

        $attachmentRepository = static::getContainer()->get(AttachmentRepository::class);
        $attachment = $attachmentRepository->findOneBy(['ticket' => $ticket]);
        self::assertNotNull($attachment);

        $storage = static::getContainer()->get(AttachmentStorage::class);
        $storedPath = $storage->path($attachment->getStoredName());
        self::assertFileExists($storedPath);

        $crawler = $this->client->request('GET', '/');
        $token = $crawler
            ->filter('form[action*="/ticket/' . $ticketId . '/delete"] input[name="_token"]')
            ->attr('value');

        $this->client->request('POST', '/ticket/' . $ticketId . '/delete', [
            '_token' => $token,
        ]);

        self::assertResponseRedirects('/');
        self::assertNull(static::getContainer()->get(TicketRepository::class)->find($ticketId));
        self::assertFileDoesNotExist($storedPath);
    }

    public function testAttachmentDownloadAndDeleteForbiddenForOtherUser(): void
    {
        $owner = $this->createUser('owner@test.com');
        $other = $this->createUser('other@test.com');
        $ticket = $this->createTicket($owner, 'Ticket avec pièce jointe');

        $tmp = sys_get_temp_dir() . '/note.txt';
        file_put_contents($tmp, 'hello world');

        $this->client->loginUser($owner);
        $crawler = $this->client->request('GET', '/ticket/' . $ticket->getId() . '/edit');
        $form = $crawler->selectButton('Envoyer')->form();
        $form['attachment_upload[file]']->upload($tmp);
        $this->client->submit($form);
        self::assertResponseRedirects('/ticket/' . $ticket->getId() . '/edit');

        $attachment = static::getContainer()->get(AttachmentRepository::class)->findOneBy(['ticket' => $ticket]);
        self::assertNotNull($attachment);

        $this->client->loginUser($other);

        $this->client->request('GET', '/ticket/attachment/' . $attachment->getId() . '/download');
        self::assertResponseStatusCodeSame(403);

        $this->client->request('POST', '/ticket/attachment/' . $attachment->getId() . '/delete');
        self::assertResponseStatusCodeSame(403);
    }

    public function testUploadRejectsDisallowedFileType(): void
    {
        $user = $this->createUser();
        $ticket = $this->createTicket($user, 'Ticket avec upload refusé');

        $tmp = sys_get_temp_dir() . '/page.html';
        file_put_contents($tmp, '<script>alert(1)</script>');

        $this->client->loginUser($user);
        $crawler = $this->client->request('GET', '/ticket/' . $ticket->getId() . '/edit');
        $form = $crawler->selectButton('Envoyer')->form();
        $form['attachment_upload[file]']->upload($tmp);
        $this->client->submit($form);

        self::assertResponseRedirects('/ticket/' . $ticket->getId() . '/edit');

        $attachments = static::getContainer()->get(AttachmentRepository::class)->findBy(['ticket' => $ticket]);
        self::assertCount(0, $attachments);
    }

    public function testHistoryRecordsCommentEvent(): void
    {
        $user = $this->createUser();
        $ticket = $this->createTicket($user, 'Ticket historique commentaire');

        $this->client->loginUser($user);
        $crawler = $this->client->request('GET', '/ticket/' . $ticket->getId() . '/edit');
        $form = $crawler->selectButton('Publier')->form();
        $form['comment[content]'] = 'Premier commentaire.';
        $this->client->submit($form);

        self::assertResponseRedirects('/ticket/' . $ticket->getId() . '/edit');

        $events = static::getContainer()->get(TicketEventRepository::class)->findBy(['ticket' => $ticket->getId()]);
        $types = array_map(static fn (TicketEvent $e): string => $e->getType(), $events);
        self::assertContains(TicketEvent::TYPE_COMMENT_ADDED, $types);

        $commentEvent = null;
        foreach ($events as $event) {
            if (TicketEvent::TYPE_COMMENT_ADDED === $event->getType()) {
                $commentEvent = $event;
            }
        }
        self::assertNotNull($commentEvent);
        self::assertSame('Premier commentaire.', $commentEvent->getNewValue());
    }

    public function testIndexFiltersByStatus(): void
    {
        $user = $this->createUser();
        $this->createTicket($user, 'Ticket ouvert', null, TicketStatus::Open);
        $this->createTicket($user, 'Ticket en cours', null, TicketStatus::InProgress);
        $this->createTicket($user, 'Ticket terminé', null, TicketStatus::Done);

        $this->client->loginUser($user);
        $this->client->request('GET', '/', ['status' => 'in_progress']);

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'Ticket en cours');
        self::assertSelectorTextNotContains('body', 'Ticket ouvert');
        self::assertSelectorTextNotContains('body', 'Ticket terminé');
    }

    public function testIndexFiltersUnassignedTickets(): void
    {
        $user = $this->createUser();
        $assignee = $this->createUser('assignee@test.com');
        $this->createTicket($user, 'Ticket non assigné');
        $assigned = $this->createTicket($user, 'Ticket assigné');
        $assigned->setAssignedTo($assignee);
        $this->entityManager->flush();

        $this->client->loginUser($user);
        $this->client->request('GET', '/', ['assignee' => 'none']);

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'Ticket non assigné');
        self::assertSelectorTextNotContains('body', 'Ticket assigné');
    }

    public function testIndexFiltersByCreatedDateRange(): void
    {
        $user = $this->createUser();
        $early = $this->createTicket($user, 'Ticket ancien');
        $early->setCreatedAt(new DateTimeImmutable('2026-01-10 12:00:00'));
        $late = $this->createTicket($user, 'Ticket récent');
        $late->setCreatedAt(new DateTimeImmutable('2026-06-15 12:00:00'));
        $this->entityManager->flush();

        $this->client->loginUser($user);
        $this->client->request('GET', '/', ['from' => '2026-06-01', 'to' => '2026-06-30']);

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'Ticket récent');
        self::assertSelectorTextNotContains('body', 'Ticket ancien');
    }

    public function testIndexFiltersByTag(): void
    {
        $user = $this->createUser();
        $bug = $this->createTag('Bug');
        $tagged = $this->createTicket($user, 'Ticket étiqueté');
        $tagged->addTag($bug);
        $this->createTicket($user, 'Ticket sans étiquette');
        $this->entityManager->flush();

        $this->client->loginUser($user);
        $this->client->request('GET', '/', ['tag' => (string) $bug->getId()]);

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'Ticket étiqueté');
        self::assertSelectorTextNotContains('body', 'Ticket sans étiquette');
    }

    public function testUnknownTagFilterReturnsNoTicket(): void
    {
        $user = $this->createUser();
        $this->createTicket($user, 'Ticket visible sans étiquette');

        $this->client->loginUser($user);
        $this->client->request('GET', '/', ['tag' => '999999']);

        self::assertResponseIsSuccessful();
        // Une étiquette inconnue ne doit pas élargir la liste à tout : elle
        // renvoie zéro ticket, avec une pastille qui explique pourquoi.
        self::assertSelectorTextContains('body', 'Aucun ticket ne correspond aux filtres');
        self::assertSelectorTextNotContains('body', 'Ticket visible sans étiquette');
        self::assertSelectorTextContains('[data-filter-chips]', 'Étiquette inconnue');
    }

    public function testPartiallyUnknownTagFilterReturnsNoTicket(): void
    {
        $user = $this->createUser();
        $bug = $this->createTag('Bug');
        $tagged = $this->createTicket($user, 'Ticket étiqueté');
        $tagged->addTag($bug);
        $this->entityManager->flush();

        $this->client->loginUser($user);
        $this->client->request('GET', '/', ['tag' => $bug->getId() . ',999999']);

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'Aucun ticket ne correspond aux filtres');
        self::assertSelectorTextNotContains('body', 'Ticket étiqueté');

        // Retirer la pastille « Étiquette inconnue » conserve l'étiquette
        // connue du filtre, au lieu de tout effacer.
        $hrefs = $this->client->getCrawler()
            ->filter('[data-filter-chips] a[href]')
            ->each(static fn ($link): ?string => $link->attr('href'));
        self::assertContains('/?tag=' . $bug->getId(), $hrefs);
    }

    public function testActiveStatusFilterExcludesDoneTickets(): void
    {
        $user = $this->createUser();
        $this->createTicket($user, 'Ticket ouvert');
        $this->createTicket($user, 'Ticket en cours', null, TicketStatus::InProgress);
        $this->createTicket($user, 'Ticket terminé', null, TicketStatus::Done);

        $this->client->loginUser($user);
        $this->client->request('GET', '/', ['status' => 'active']);

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'Ticket ouvert');
        self::assertSelectorTextContains('body', 'Ticket en cours');
        self::assertSelectorTextNotContains('body', 'Ticket terminé');
        self::assertSelectorTextContains('[data-filter-chips]', 'Non terminés');
    }

    public function testTagFilterIsDisplayedAndRemovable(): void
    {
        $user = $this->createUser();
        $bug = $this->createTag('Bug');

        $this->client->loginUser($user);
        $this->client->request('GET', '/', ['tag' => (string) $bug->getId()]);

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('[data-filter-chips]', 'Étiquette : Bug');

        // La case de l'étiquette reste cochée, et la pastille la retire seule.
        self::assertCount(1, $this->client->getCrawler()->filter(
            'input[name="tag[]"][value="' . $bug->getId() . '"][checked]',
        ));
        self::assertContains('/', $this->client->getCrawler()
            ->filter('[data-filter-chips] a[href]')
            ->each(static fn ($link): ?string => $link->attr('href')));
    }

    public function testIndexRequiresEverySelectedTag(): void
    {
        $user = $this->createUser();
        $bug = $this->createTag('Bug');
        $improvement = $this->createTag('Amélioration', TagColor::Green);

        $both = $this->createTicket($user, 'Ticket avec les deux étiquettes');
        $both->addTag($bug);
        $both->addTag($improvement);

        $onlyBug = $this->createTicket($user, 'Ticket avec une seule étiquette');
        $onlyBug->addTag($bug);

        $this->createTicket($user, 'Ticket sans étiquette');
        $this->entityManager->flush();

        $this->client->loginUser($user);
        $this->client->request('GET', '/', [
            'tag' => $bug->getId() . ',' . $improvement->getId(),
        ]);

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'Ticket avec les deux étiquettes');
        self::assertSelectorTextNotContains('body', 'Ticket avec une seule étiquette');
        self::assertSelectorTextNotContains('body', 'Ticket sans étiquette');
    }

    public function testTagFilterAcceptsArrayAndChecksEveryTag(): void
    {
        $user = $this->createUser();
        $bug = $this->createTag('Bug');
        $improvement = $this->createTag('Amélioration', TagColor::Green);

        $this->client->loginUser($user);
        $this->client->request('GET', '/', [
            'tag' => [(string) $bug->getId(), (string) $improvement->getId()],
        ]);

        self::assertResponseIsSuccessful();
        self::assertCount(1, $this->client->getCrawler()->filter(
            'input[name="tag[]"][value="' . $bug->getId() . '"][checked]',
        ));
        self::assertCount(1, $this->client->getCrawler()->filter(
            'input[name="tag[]"][value="' . $improvement->getId() . '"][checked]',
        ));
        self::assertSelectorTextContains('[data-filter-chips]', 'Étiquette : Bug');
        self::assertSelectorTextContains('[data-filter-chips]', 'Étiquette : Amélioration');
    }

    public function testRemovingOneTagChipKeepsTheOther(): void
    {
        $user = $this->createUser();
        $bug = $this->createTag('Bug');
        $improvement = $this->createTag('Amélioration', TagColor::Green);

        $this->client->loginUser($user);
        $crawler = $this->client->request('GET', '/', [
            'tag' => $bug->getId() . ',' . $improvement->getId(),
        ]);

        $hrefs = $crawler->filter('[data-filter-chips] a[href]')
            ->each(static fn ($link): ?string => $link->attr('href'));

        self::assertContains('/?tag=' . $improvement->getId(), $hrefs);
        self::assertContains('/?tag=' . $bug->getId(), $hrefs);
    }

    public function testTagFilterSurvivesStatusChange(): void
    {
        $user = $this->createUser();
        $bug = $this->createTag('Bug');
        $ticket = $this->createTicket($user, 'Ticket étiqueté');
        $ticket->addTag($bug);
        $this->entityManager->flush();

        $this->client->loginUser($user);
        $crawler = $this->client->request('GET', '/', ['tag' => (string) $bug->getId()]);
        $token = $crawler->filter('form[action*="/ticket/' . $ticket->getId() . '/status"] input[name="_token"]')->attr('value');

        $this->client->request('POST', '/ticket/' . $ticket->getId() . '/status', [
            '_token' => $token,
            '_tag' => (string) $bug->getId(),
        ]);

        self::assertResponseRedirects('/?tag=' . $bug->getId());
    }

    public function testCreateTicketStoresSelectedTags(): void
    {
        $user = $this->createUser();
        $bug = $this->createTag('Bug');
        $this->createTag('Amélioration', TagColor::Green);

        $this->client->loginUser($user);
        $crawler = $this->client->request('GET', '/ticket/new');
        $form = $crawler->selectButton('Ajouter le ticket')->form();
        $form['ticket[name]'] = 'Ticket avec étiquette';
        $this->tickTag($form, $bug);

        $this->client->submit($form);

        self::assertResponseRedirects('/');

        $tickets = static::getContainer()->get(TicketRepository::class)->findByOwner($user);
        $tags = $tickets[0]->getTags();
        self::assertCount(1, $tags);
        self::assertSame('Bug', $tags->first()->getName());
    }

    public function testEditTicketCanAddAndRemoveTags(): void
    {
        $user = $this->createUser();
        $bug = $this->createTag('Bug');
        $improvement = $this->createTag('Amélioration', TagColor::Green);
        $ticket = $this->createTicket($user, 'Ticket étiqueté');
        $ticket->addTag($bug);
        $this->entityManager->flush();

        $this->client->loginUser($user);
        $crawler = $this->client->request('GET', '/ticket/' . $ticket->getId() . '/edit');
        $form = $crawler->selectButton('Enregistrer les modifications')->form();
        $this->tickTag($form, $bug, false);
        $this->tickTag($form, $improvement);

        $this->client->submit($form);

        self::assertResponseRedirects('/ticket/' . $ticket->getId() . '/edit');

        $this->entityManager->clear();
        $updated = static::getContainer()->get(TicketRepository::class)->find($ticket->getId());
        self::assertSame(
            ['Amélioration'],
            $updated->getTags()->map(static fn (Tag $tag): ?string => $tag->getName())->toArray(),
        );
    }

    public function testIndexDisplaysTicketTags(): void
    {
        $user = $this->createUser();
        $ticket = $this->createTicket($user, 'Ticket étiqueté');
        $ticket->addTag($this->createTag('Bug'));
        $this->entityManager->flush();

        $this->client->loginUser($user);
        $this->client->request('GET', '/');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'Bug');
    }

    /**
     * La variante `destructive` du thème se lit comme du gris : une étiquette
     * rouge doit porter ses propres classes, sinon le rouge ne ressort pas.
     */
    public function testRedTagIsRenderedInRed(): void
    {
        $user = $this->createUser();
        $ticket = $this->createTicket($user, 'Ticket étiqueté');
        $ticket->addTag($this->createTag('Bug', TagColor::Red));
        $this->entityManager->flush();

        $this->client->loginUser($user);
        $this->client->request('GET', '/');

        self::assertResponseIsSuccessful();

        $classes = $this->client->getCrawler()
            ->filter('[data-slot="badge"]')
            ->reduce(static fn ($node): bool => 'Bug' === trim($node->text()))
            ->attr('class');

        self::assertStringContainsString('bg-red-100', (string) $classes);
        self::assertStringContainsString('text-red-700', (string) $classes);
    }

    public function testAdminCanFilterByOwner(): void
    {
        $admin = $this->createUser('admin@test.com', 'password', ['ROLE_ADMIN']);
        $ownerA = $this->createUser('ownerA@test.com');
        $ownerB = $this->createUser('ownerB@test.com');

        $this->createTicket($ownerA, 'Ticket de A');
        $this->createTicket($ownerB, 'Ticket de B');

        $this->client->loginUser($admin);
        $this->client->request('GET', '/', ['owner' => $ownerA->getId()]);

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'Ticket de A');
        self::assertSelectorTextNotContains('body', 'Ticket de B');
    }

    public function testAdminCanFilterByAssignee(): void
    {
        $admin = $this->createUser('admin@test.com', 'password', ['ROLE_ADMIN']);
        $owner = $this->createUser('owner@test.com');
        $assignee = $this->createUser('assignee@test.com');

        $ticket = $this->createTicket($owner, 'Ticket assigné à Y');
        $ticket->setAssignedTo($assignee);
        $this->createTicket($owner, 'Ticket sans assigné');
        $this->entityManager->flush();

        $this->client->loginUser($admin);
        $this->client->request('GET', '/', ['assignee' => $assignee->getId()]);

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'Ticket assigné à Y');
        self::assertSelectorTextNotContains('body', 'Ticket sans assigné');
    }

    /**
     * Le formulaire de filtre doit réafficher toutes les valeurs reçues : c'est
     * ce qui donne l'impression que « le filtre disparaît » quand ce n'est pas
     * le cas.
     */
    public function testFilterFormKeepsEverySubmittedValue(): void
    {
        $admin = $this->createUser('admin@test.com', 'password', ['ROLE_ADMIN']);
        $assignee = $this->createUser('alice@test.com');

        $this->client->loginUser($admin);
        $this->client->request('GET', '/', [
            'q' => 'menu',
            'priority' => 'high',
            'overdue' => '1',
            'tri' => 'due',
            'status' => 'open',
            'assignee' => (string) $assignee->getId(),
            'owner' => (string) $admin->getId(),
            'from' => '2026-11-01',
            'to' => '2026-12-01',
        ]);

        self::assertResponseIsSuccessful();

        $crawler = $this->client->getCrawler();

        self::assertSame('menu', $crawler->filter('input[name="q"]')->attr('value'));
        self::assertSame('high', $crawler->filter('select[name="priority"] option[selected]')->attr('value'));
        self::assertSame('due', $crawler->filter('select[name="tri"] option[selected]')->attr('value'));
        self::assertSame('open', $crawler->filter('select[name="status"] option[selected]')->attr('value'));
        self::assertSame((string) $assignee->getId(), $crawler->filter('select[name="assignee"] option[selected]')->attr('value'));
        self::assertSame((string) $admin->getId(), $crawler->filter('select[name="owner"] option[selected]')->attr('value'));
        self::assertSame('2026-11-01', $crawler->filter('input[name="from"]')->attr('value'));
        self::assertSame('2026-12-01', $crawler->filter('input[name="to"]')->attr('value'));
        self::assertCheckboxChecked('overdue');

        // Le panneau « Filtres avancés » reste déplié quand un de ses filtres est actif.
        self::assertNotNull($crawler->filter('form[method="get"] details[open]')->attr('open'));
    }

    /**
     * Turbo réécrivait la visite du formulaire GET et l'URL pouvait revenir à
     * « / », ce qui vidait les filtres. La filtration doit rester une vraie
     * navigation : l'URL est la source de vérité, rechargeable et partageable.
     */
    public function testFilterFormIsNotInterceptedByTurbo(): void
    {
        $user = $this->createUser();
        $this->client->loginUser($user);
        $this->client->request('GET', '/');

        self::assertResponseIsSuccessful();
        self::assertCount(1, $this->client->getCrawler()->filter('form[method="get"][data-turbo="false"]'));
    }

    public function testActiveFiltersAreListedAndRemovableOneByOne(): void
    {
        $user = $this->createUser();
        $this->createTicket($user, 'Menu kanban');

        $this->client->loginUser($user);
        $this->client->request('GET', '/', ['q' => 'menu', 'priority' => 'high']);

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('[data-filter-chips]', '« menu »');
        self::assertSelectorTextContains('[data-filter-chips]', 'Priorité : Haute');

        $hrefs = $this->client->getCrawler()
            ->filter('[data-filter-chips] a[href]')
            ->each(static fn ($link): ?string => $link->attr('href'));

        // Chaque pastille ne retire que son propre paramètre.
        self::assertContains('/?priority=high', $hrefs);
        self::assertContains('/?q=menu', $hrefs);
    }

    public function testActiveFiltersDescribeStatusAssigneeOwnerAndPeriod(): void
    {
        $admin = $this->createUser('admin@test.com', 'password', ['ROLE_ADMIN']);
        $owner = $this->createUser('owner@test.com');

        $this->client->loginUser($admin);
        $this->client->request('GET', '/', [
            'status' => 'in_progress',
            'assignee' => 'none',
            'owner' => (string) $owner->getId(),
            'from' => '2026-11-01',
            'to' => '2026-12-01',
        ]);

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('[data-filter-chips]', 'Statut : En cours');
        self::assertSelectorTextContains('[data-filter-chips]', 'Non assignés');
        self::assertSelectorTextContains('[data-filter-chips]', 'Propriétaire : owner@test.com');
        self::assertSelectorTextContains('[data-filter-chips]', 'Créés du 01/11/2026 au 01/12/2026');
    }

    public function testKanbanRequiresAuthentication(): void
    {
        $this->client->request('GET', '/tickets/kanban');

        self::assertResponseRedirects('/login');
    }

    public function testKanbanDisplaysOneColumnPerStatus(): void
    {
        $user = $this->createUser();
        $this->createTicket($user, 'Carte ouverte', null, TicketStatus::Open);
        $this->createTicket($user, 'Carte en cours', null, TicketStatus::InProgress);
        $this->createTicket($user, 'Carte terminée', null, TicketStatus::Done);

        $this->client->loginUser($user);
        $crawler = $this->client->request('GET', '/tickets/kanban');

        self::assertResponseIsSuccessful();
        self::assertCount(3, $crawler->filter('[data-kanban-target="column"]'));

        self::assertSelectorTextContains('section[data-status="open"]', 'Carte ouverte');
        self::assertSelectorTextContains('section[data-status="in_progress"]', 'Carte en cours');
        self::assertSelectorTextContains('section[data-status="done"]', 'Carte terminée');

        self::assertSelectorTextNotContains('section[data-status="open"]', 'Carte en cours');
        self::assertSelectorTextNotContains('section[data-status="in_progress"]', 'Carte terminée');
    }

    public function testKanbanIgnoresTheStatusFilter(): void
    {
        $user = $this->createUser();
        $this->createTicket($user, 'Carte en cours', null, TicketStatus::InProgress);

        $this->client->loginUser($user);
        $this->client->request('GET', '/tickets/kanban', ['status' => 'done']);

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('section[data-status="in_progress"]', 'Carte en cours');
    }

    public function testKanbanHidesOtherUsersTickets(): void
    {
        $user = $this->createUser('user@test.com');
        $other = $this->createUser('other@test.com');

        $this->createTicket($user, 'Mon ticket Kanban');
        $this->createTicket($other, 'Ticket des autres');

        $this->client->loginUser($user);
        $this->client->request('GET', '/tickets/kanban');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'Mon ticket Kanban');
        self::assertSelectorTextNotContains('body', 'Ticket des autres');
    }

    public function testKanbanFiltersByPriority(): void
    {
        $user = $this->createUser();
        $this->createTicket($user, 'Carte urgente', null, TicketStatus::Open, TicketPriority::High);
        $this->createTicket($user, 'Carte secondaire', null, TicketStatus::Open, TicketPriority::Low);

        $this->client->loginUser($user);
        $this->client->request('GET', '/tickets/kanban', ['priority' => 'high']);

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'Carte urgente');
        self::assertSelectorTextNotContains('body', 'Carte secondaire');
    }

    public function testKanbanFiltersByTagsAndKeepsThemChecked(): void
    {
        $user = $this->createUser();
        $bug = $this->createTag('Bug');
        $improvement = $this->createTag('Amélioration', TagColor::Green);

        $both = $this->createTicket($user, 'Carte deux étiquettes');
        $both->addTag($bug);
        $both->addTag($improvement);

        $one = $this->createTicket($user, 'Carte une étiquette');
        $one->addTag($bug);
        $this->entityManager->flush();

        $this->client->loginUser($user);
        $this->client->request('GET', '/tickets/kanban', [
            'tag' => $bug->getId() . ',' . $improvement->getId(),
        ]);

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'Carte deux étiquettes');
        self::assertSelectorTextNotContains('body', 'Carte une étiquette');
        self::assertCount(1, $this->client->getCrawler()->filter(
            'input[name="tag[]"][value="' . $bug->getId() . '"][checked]',
        ));
        self::assertCount(1, $this->client->getCrawler()->filter(
            'input[name="tag[]"][value="' . $improvement->getId() . '"][checked]',
        ));
    }

    public function testAdminSeesEveryTicketOnKanban(): void
    {
        $admin = $this->createUser('admin@test.com', 'password', ['ROLE_ADMIN']);
        $other = $this->createUser('other@test.com');

        $this->createTicket($other, 'Ticket de Bob', null, TicketStatus::InProgress);

        $this->client->loginUser($admin);
        $this->client->request('GET', '/tickets/kanban');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('section[data-status="in_progress"]', 'Ticket de Bob');
    }
}
