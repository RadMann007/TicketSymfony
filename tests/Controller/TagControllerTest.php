<?php

namespace App\Tests\Controller;

use App\Entity\Tag;
use App\Entity\Ticket;
use App\Entity\User;
use App\Enum\TagColor;
use App\Enum\TicketStatus;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

final class TagControllerTest extends WebTestCase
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

    private function createUser(string $email = 'user@test.com', array $roles = []): User
    {
        $user = new User();
        $user->setEmail($email);
        $user->setRoles($roles);
        $user->setPassword($this->passwordHasher->hashPassword($user, 'password'));

        $this->entityManager->persist($user);
        $this->entityManager->flush();

        return $user;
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

    public function testIndexRequiresAdmin(): void
    {
        $user = $this->createUser();
        $this->client->loginUser($user);

        $this->client->request('GET', '/admin/tags');

        self::assertResponseStatusCodeSame(403);
    }

    public function testIndexListsExistingTags(): void
    {
        $this->createTag('Bug', TagColor::Red);
        $this->createTag('Documentation', TagColor::Slate);

        $this->client->loginUser($this->createUser('admin@test.com', ['ROLE_ADMIN']));
        $this->client->request('GET', '/admin/tags');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'Bug');
        self::assertSelectorTextContains('body', 'Documentation');
    }

    public function testAdminCanCreateTag(): void
    {
        $this->client->loginUser($this->createUser('admin@test.com', ['ROLE_ADMIN']));

        $crawler = $this->client->request('GET', '/admin/tags');
        $form = $crawler->selectButton("Ajouter l'étiquette")->form();
        $form['tag[name]'] = 'Performance';
        $form['tag[color]']->select('amber');

        $this->client->submit($form);

        self::assertResponseRedirects('/admin/tags');
        $this->client->followRedirect();
        self::assertSelectorTextContains('body', 'Étiquette « Performance » ajoutée.');

        $tag = $this->entityManager->getRepository(Tag::class)->findOneBy(['name' => 'Performance']);
        self::assertNotNull($tag);
        self::assertSame(TagColor::Amber, $tag->getColor());
    }

    public function testDuplicateTagNameIsRejected(): void
    {
        $this->createTag('Bug');

        $this->client->loginUser($this->createUser('admin@test.com', ['ROLE_ADMIN']));
        $crawler = $this->client->request('GET', '/admin/tags');
        $form = $crawler->selectButton("Ajouter l'étiquette")->form();
        $form['tag[name]'] = 'Bug';

        $this->client->submit($form);

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('body', 'Une étiquette porte déjà ce nom.');
        self::assertSame(1, $this->entityManager->getRepository(Tag::class)->count([]));
    }

    public function testEmptyTagNameIsRejected(): void
    {
        $this->client->loginUser($this->createUser('admin@test.com', ['ROLE_ADMIN']));
        $crawler = $this->client->request('GET', '/admin/tags');
        $form = $crawler->selectButton("Ajouter l'étiquette")->form();
        $form['tag[name]'] = '   ';

        $this->client->submit($form);

        self::assertResponseStatusCodeSame(422);
        self::assertSame(0, $this->entityManager->getRepository(Tag::class)->count([]));
    }

    public function testAdminCanRenameAndRecolorTag(): void
    {
        $tag = $this->createTag('Bug', TagColor::Red);

        $this->client->loginUser($this->createUser('admin@test.com', ['ROLE_ADMIN']));
        $crawler = $this->client->request('GET', '/admin/tags/' . $tag->getId() . '/edit');
        $form = $crawler->selectButton('Enregistrer')->form();
        $form['tag[name]'] = 'Anomalie';
        $form['tag[color]']->select('slate');

        $this->client->submit($form);

        self::assertResponseRedirects('/admin/tags');

        $this->entityManager->clear();
        $updated = $this->entityManager->getRepository(Tag::class)->find($tag->getId());
        self::assertSame('Anomalie', $updated->getName());
        self::assertSame(TagColor::Slate, $updated->getColor());
    }

    public function testDeleteTagDetachesItFromTickets(): void
    {
        $tag = $this->createTag('Bug');
        $owner = $this->createUser('owner@test.com');

        $ticket = new Ticket();
        $ticket->setName('Ticket étiqueté');
        $ticket->setStatus(TicketStatus::Open);
        $ticket->setCreatedAt(new \DateTimeImmutable());
        $ticket->setOwner($owner);
        $ticket->addTag($tag);
        $this->entityManager->persist($ticket);
        $this->entityManager->flush();

        $this->client->loginUser($this->createUser('admin@test.com', ['ROLE_ADMIN']));
        $crawler = $this->client->request('GET', '/admin/tags');
        $token = $crawler->filter('form[action="/admin/tags/' . $tag->getId() . '/delete"] input[name="_token"]')->attr('value');

        $this->client->request('POST', '/admin/tags/' . $tag->getId() . '/delete', ['_token' => $token]);

        self::assertResponseRedirects('/admin/tags');

        $this->entityManager->clear();
        self::assertNull($this->entityManager->getRepository(Tag::class)->find($tag->getId()));

        // Le ticket survit, simplement sans son étiquette.
        $reloaded = $this->entityManager->getRepository(Ticket::class)->find($ticket->getId());
        self::assertNotNull($reloaded);
        self::assertCount(0, $reloaded->getTags());
    }

    public function testDeleteTagWithInvalidCsrfIsIgnored(): void
    {
        $tag = $this->createTag('Bug');

        $this->client->loginUser($this->createUser('admin@test.com', ['ROLE_ADMIN']));
        $this->client->request('POST', '/admin/tags/' . $tag->getId() . '/delete', ['_token' => 'nope']);

        self::assertResponseRedirects('/admin/tags');

        $this->entityManager->clear();
        self::assertNotNull($this->entityManager->getRepository(Tag::class)->find($tag->getId()));
    }
}
