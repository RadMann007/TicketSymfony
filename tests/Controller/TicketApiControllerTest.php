<?php

namespace App\Tests\Controller;

use App\Entity\Ticket;
use App\Entity\User;
use App\Enum\TicketPriority;
use App\Enum\TicketStatus;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

final class TicketApiControllerTest extends WebTestCase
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
        $this->entityManager->createQuery('DELETE FROM App\Entity\User')->execute();
    }

    private function createUser(string $email = 'api@test.com', array $roles = []): User
    {
        $user = new User();
        $user->setEmail($email);
        $user->setRoles($roles);
        $user->setPassword($this->passwordHasher->hashPassword($user, 'password'));

        $this->entityManager->persist($user);
        $this->entityManager->flush();

        return $user;
    }

    private function createTicket(User $owner, string $name = 'Ticket API'): Ticket
    {
        $ticket = new Ticket();
        $ticket->setName($name);
        $ticket->setStatus(TicketStatus::Open);
        $ticket->setCreatedAt(new \DateTimeImmutable());
        $ticket->setOwner($owner);

        $this->entityManager->persist($ticket);
        $this->entityManager->flush();

        return $ticket;
    }

    /**
     * @param array<string, mixed>|null $data
     */
    private function apiRequest(string $method, string $uri, User $user, ?array $data = null): void
    {
        $server = [
            'PHP_AUTH_USER' => (string) $user->getEmail(),
            'PHP_AUTH_PW' => 'password',
        ];

        if (null === $data) {
            $this->client->request($method, $uri, server: $server);

            return;
        }

        $this->client->jsonRequest($method, $uri, $data, $server);
    }

    public function testApiRequiresAuthentication(): void
    {
        $this->client->request('GET', '/api/tickets');

        self::assertResponseStatusCodeSame(401);
    }

    public function testMissingTicketReturnsJson404(): void
    {
        $owner = $this->createUser('owner@test.com');

        $this->apiRequest('GET', '/api/tickets/999999', $owner);

        self::assertResponseStatusCodeSame(404);
        $payload = json_decode((string) $this->client->getResponse()->getContent(), true);
        self::assertSame(404, $payload['status'] ?? null);
    }

    public function testApiBasicAuthIsThrottledAfterFiveFailures(): void
    {
        // Identifiant unique : le limiteur est stocké en cache et survit d'une
        // exécution de la suite à l'autre.
        $user = $this->createUser(sprintf('throttle-%s@test.com', bin2hex(random_bytes(4))));

        for ($attempt = 1; $attempt <= 5; ++$attempt) {
            $this->client->request('GET', '/api/tickets', server: [
                'PHP_AUTH_USER' => (string) $user->getEmail(),
                'PHP_AUTH_PW' => 'mauvais-mot-de-passe',
            ]);

            self::assertResponseStatusCodeSame(401, sprintf('Tentative %d refusée.', $attempt));
        }

        // La fenêtre est verrouillée : même le bon mot de passe est refusé.
        $this->apiRequest('GET', '/api/tickets', $user);

        self::assertResponseStatusCodeSame(401);
    }

    public function testListReturnsOnlyOwnTicketsForRegularUser(): void
    {
        $user = $this->createUser('user@test.com');
        $other = $this->createUser('other@test.com');
        $this->createTicket($user, 'Mon ticket');
        $this->createTicket($other, 'Ticket des autres');

        $this->apiRequest('GET', '/api/tickets', $user);

        self::assertResponseIsSuccessful();
        $payload = json_decode((string) $this->client->getResponse()->getContent(), true);
        self::assertIsArray($payload);
        $names = array_column($payload, 'name');
        self::assertContains('Mon ticket', $names);
        self::assertNotContains('Ticket des autres', $names);
    }

    public function testAdminSeesEveryTicket(): void
    {
        $admin = $this->createUser('admin@test.com', ['ROLE_ADMIN']);
        $other = $this->createUser('other@test.com');
        $this->createTicket($other, 'Ticket des autres');

        $this->apiRequest('GET', '/api/tickets', $admin);

        self::assertResponseIsSuccessful();
        $payload = json_decode((string) $this->client->getResponse()->getContent(), true);
        self::assertContains('Ticket des autres', array_column($payload, 'name'));
    }

    public function testDetailIsForbiddenForOtherUser(): void
    {
        $owner = $this->createUser('owner@test.com');
        $other = $this->createUser('other@test.com');
        $ticket = $this->createTicket($owner);

        $this->apiRequest('GET', '/api/tickets/' . $ticket->getId(), $other);

        self::assertResponseStatusCodeSame(403);
    }

    public function testDeleteIsForbiddenForOtherUser(): void
    {
        $owner = $this->createUser('owner@test.com');
        $other = $this->createUser('other@test.com');
        $ticket = $this->createTicket($owner);

        $this->apiRequest('DELETE', '/api/tickets/' . $ticket->getId(), $other);

        self::assertResponseStatusCodeSame(403);
        self::assertNotNull($this->entityManager->getRepository(Ticket::class)->find($ticket->getId()));
    }

    public function testCreateSetsOwnerDefaultsAndOptionalFields(): void
    {
        $user = $this->createUser('user@test.com');

        $this->apiRequest('POST', '/api/tickets', $user, [
            'name' => 'Ticket créé par API',
            'comment' => 'Depuis l\'API',
            'priority' => 'high',
            'status' => 'in_progress',
            'dueDate' => '2026-12-31',
        ]);

        self::assertResponseStatusCodeSame(201);
        self::assertResponseHeaderSame('Location', 'http://localhost/api/tickets/' . $this->lastTicketId());

        $this->entityManager->clear();
        $ticket = $this->entityManager->getRepository(Ticket::class)->find($this->lastTicketId());
        self::assertNotNull($ticket);
        self::assertSame('Ticket créé par API', $ticket->getName());
        self::assertSame('Depuis l\'API', $ticket->getComment());
        self::assertSame(TicketPriority::High, $ticket->getPriority());
        self::assertSame('2026-12-31', $ticket->getDueDate()?->format('Y-m-d'));
        self::assertSame(TicketStatus::InProgress, $ticket->getStatus());
        self::assertNotNull($ticket->getCreatedAt());
        self::assertSame('user@test.com', $ticket->getOwner()?->getEmail());
    }

    public function testCreateRequiresName(): void
    {
        $user = $this->createUser('user@test.com');

        $this->apiRequest('POST', '/api/tickets', $user, ['comment' => 'Sans nom']);

        self::assertResponseStatusCodeSame(422);
        self::assertSame(0, $this->entityManager->getRepository(Ticket::class)->count([]));
    }

    public function testCreateRejectsInvalidDueDateFormat(): void
    {
        $user = $this->createUser('user@test.com');

        $this->apiRequest('POST', '/api/tickets', $user, [
            'name' => 'Échéance invalide',
            'dueDate' => '31/12/2026',
        ]);

        self::assertResponseStatusCodeSame(422);
        self::assertSame(0, $this->entityManager->getRepository(Ticket::class)->count([]));
    }

    public function testNonAdminCannotAssign(): void
    {
        $user = $this->createUser('user@test.com');
        $assignee = $this->createUser('assignee@test.com');

        $this->apiRequest('POST', '/api/tickets', $user, [
            'name' => 'Tentative d\'assignation',
            'assignedToId' => $assignee->getId(),
        ]);

        self::assertResponseStatusCodeSame(403);
        self::assertSame(0, $this->entityManager->getRepository(Ticket::class)->count([]));
    }

    public function testAdminCanAssign(): void
    {
        $admin = $this->createUser('admin@test.com', ['ROLE_ADMIN']);
        $assignee = $this->createUser('assignee@test.com');

        $this->apiRequest('POST', '/api/tickets', $admin, [
            'name' => 'Ticket assigné par API',
            'assignedToId' => $assignee->getId(),
        ]);

        self::assertResponseStatusCodeSame(201);

        $this->entityManager->clear();
        $ticket = $this->entityManager->getRepository(Ticket::class)->find($this->lastTicketId());
        self::assertSame('assignee@test.com', $ticket?->getAssignedTo()?->getEmail());
    }

    public function testAssignToUnknownUserReturnsUnprocessableEntity(): void
    {
        $admin = $this->createUser('admin@test.com', ['ROLE_ADMIN']);
        $ticket = $this->createTicket($admin);

        $this->apiRequest('PATCH', '/api/tickets/' . $ticket->getId(), $admin, [
            'assignedToId' => 999999,
        ]);

        // Donnée invalide dans le corps, pas une ressource absente de l'URL.
        self::assertResponseStatusCodeSame(422);
    }

    public function testUpdateChangesTicket(): void
    {
        $owner = $this->createUser('owner@test.com');
        $ticket = $this->createTicket($owner, 'Nom initial');
        $ticketId = $ticket->getId();

        $this->apiRequest('PATCH', '/api/tickets/' . $ticketId, $owner, [
            'name' => 'Nom modifié',
            'priority' => 'low',
            'dueDate' => '2027-01-15',
        ]);

        self::assertResponseIsSuccessful();

        $this->entityManager->clear();
        $updated = $this->entityManager->getRepository(Ticket::class)->find($ticketId);
        self::assertSame('Nom modifié', $updated?->getName());
        self::assertSame(TicketPriority::Low, $updated?->getPriority());
        self::assertSame('2027-01-15', $updated?->getDueDate()?->format('Y-m-d'));
    }

    public function testUpdateRejectsEmptyName(): void
    {
        $owner = $this->createUser('owner@test.com');
        $ticket = $this->createTicket($owner, 'Nom initial');
        $ticketId = $ticket->getId();

        $this->apiRequest('PATCH', '/api/tickets/' . $ticketId, $owner, [
            'name' => '',
        ]);

        self::assertResponseStatusCodeSame(422);

        // Le titre existant doit rester intact.
        $this->entityManager->clear();
        $unchanged = $this->entityManager->getRepository(Ticket::class)->find($ticketId);
        self::assertSame('Nom initial', $unchanged?->getName());
    }

    public function testUpdateRejectsNullName(): void
    {
        $owner = $this->createUser('owner@test.com');
        $ticket = $this->createTicket($owner, 'Nom initial');
        $ticketId = $ticket->getId();

        $this->apiRequest('PATCH', '/api/tickets/' . $ticketId, $owner, [
            'name' => null,
        ]);

        self::assertResponseStatusCodeSame(422);

        $this->entityManager->clear();
        $unchanged = $this->entityManager->getRepository(Ticket::class)->find($ticketId);
        self::assertSame('Nom initial', $unchanged?->getName());
    }

    public function testUpdateWithoutNameKeepsExistingName(): void
    {
        $owner = $this->createUser('owner@test.com');
        $ticket = $this->createTicket($owner, 'Nom initial');
        $ticketId = $ticket->getId();

        $this->apiRequest('PATCH', '/api/tickets/' . $ticketId, $owner, [
            'priority' => 'high',
        ]);

        self::assertResponseIsSuccessful();

        $this->entityManager->clear();
        $updated = $this->entityManager->getRepository(Ticket::class)->find($ticketId);
        self::assertSame('Nom initial', $updated?->getName());
        self::assertSame(TicketPriority::High, $updated?->getPriority());
    }

    public function testPutIsNotAllowed(): void
    {
        $owner = $this->createUser('owner@test.com');
        $ticket = $this->createTicket($owner, 'Nom initial');

        $this->apiRequest('PUT', '/api/tickets/' . $ticket->getId(), $owner, [
            'name' => 'Remplacement complet',
        ]);

        self::assertResponseStatusCodeSame(405);
    }

    public function testUpdateCanClearNullableFields(): void
    {
        $admin = $this->createUser('admin@test.com', ['ROLE_ADMIN']);
        $assignee = $this->createUser('assignee@test.com');
        $ticket = $this->createTicket($admin, 'À nettoyer');
        $ticket->setComment('Un commentaire');
        $ticket->setDueDate(new \DateTimeImmutable('2027-05-01'));
        $ticket->setAssignedTo($assignee);
        $this->entityManager->flush();
        $ticketId = $ticket->getId();

        $this->apiRequest('PATCH', '/api/tickets/' . $ticketId, $admin, [
            'comment' => null,
            'dueDate' => null,
            'assignedToId' => null,
        ]);

        self::assertResponseIsSuccessful();

        $this->entityManager->clear();
        $updated = $this->entityManager->getRepository(Ticket::class)->find($ticketId);
        self::assertNull($updated?->getComment());
        self::assertNull($updated?->getDueDate());
        self::assertNull($updated?->getAssignedTo());
    }

    public function testUpdateClosesAndReopensWithIsDone(): void
    {
        $owner = $this->createUser('owner@test.com');
        $ticket = $this->createTicket($owner, 'À clôturer');
        $ticketId = $ticket->getId();

        $this->apiRequest('PATCH', '/api/tickets/' . $ticketId, $owner, ['isDone' => true]);

        self::assertResponseIsSuccessful();

        $this->entityManager->clear();
        $closed = $this->entityManager->getRepository(Ticket::class)->find($ticketId);
        self::assertSame(TicketStatus::Done, $closed?->getStatus());
        self::assertNotNull($closed?->getCompletedAt());

        $this->apiRequest('PATCH', '/api/tickets/' . $ticketId, $owner, ['isDone' => false]);

        self::assertResponseIsSuccessful();

        $this->entityManager->clear();
        $reopened = $this->entityManager->getRepository(Ticket::class)->find($ticketId);
        self::assertSame(TicketStatus::Open, $reopened?->getStatus());
        self::assertNull($reopened?->getCompletedAt());
    }

    public function testStatusAndIsDoneCannotBeCombined(): void
    {
        $owner = $this->createUser('owner@test.com');
        $ticket = $this->createTicket($owner);

        $this->apiRequest('PATCH', '/api/tickets/' . $ticket->getId(), $owner, [
            'status' => 'done',
            'isDone' => true,
        ]);

        self::assertResponseStatusCodeSame(422);
    }

    public function testUpdateChangesStatusAndSetsCompletionDate(): void
    {
        $owner = $this->createUser('owner@test.com');
        $ticket = $this->createTicket($owner, 'À terminer');
        $ticketId = $ticket->getId();

        $this->apiRequest('PATCH', '/api/tickets/' . $ticketId, $owner, [
            'status' => 'done',
        ]);

        self::assertResponseIsSuccessful();

        $this->entityManager->clear();
        $updated = $this->entityManager->getRepository(Ticket::class)->find($ticketId);
        self::assertSame(TicketStatus::Done, $updated?->getStatus());
        self::assertNotNull($updated?->getCompletedAt());
    }

    public function testInvalidStatusIsRejected(): void
    {
        $user = $this->createUser('user@test.com');

        $this->apiRequest('POST', '/api/tickets', $user, [
            'name' => 'Statut inconnu',
            'status' => 'closed',
        ]);

        self::assertResponseStatusCodeSame(422);
        self::assertSame(0, $this->entityManager->getRepository(Ticket::class)->count([]));
    }

    public function testListExposesStatus(): void
    {
        $user = $this->createUser('user@test.com');
        $ticket = $this->createTicket($user, 'Ticket en cours');
        $ticket->setStatus(TicketStatus::InProgress);
        $this->entityManager->flush();

        $this->apiRequest('GET', '/api/tickets', $user);

        self::assertResponseIsSuccessful();
        $payload = json_decode((string) $this->client->getResponse()->getContent(), true);
        self::assertSame('in_progress', $payload[0]['status']);
    }

    private function lastTicketId(): int
    {
        $payload = json_decode((string) $this->client->getResponse()->getContent(), true);

        return (int) $payload['id'];
    }
}
