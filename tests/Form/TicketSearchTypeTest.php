<?php

namespace App\Tests\Form;

use App\Dto\TicketSearch;
use App\Entity\User;
use App\Enum\TicketPriority;
use App\Enum\TicketStatus;
use App\Form\TicketSearchType;
use App\Repository\TicketRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Form\FormFactoryInterface;

final class TicketSearchTypeTest extends KernelTestCase
{
    private EntityManagerInterface $entityManager;
    private FormFactoryInterface $formFactory;

    protected function setUp(): void
    {
        self::bootKernel();

        $container = static::getContainer();
        $this->entityManager = $container->get(EntityManagerInterface::class);
        $this->formFactory = $container->get(FormFactoryInterface::class);

        $this->entityManager->createQuery('DELETE FROM App\Entity\Comment')->execute();
        $this->entityManager->createQuery('DELETE FROM App\Entity\Ticket')->execute();
        $this->entityManager->createQuery('DELETE FROM App\Entity\User')->execute();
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

    public function testFormHydratesTicketSearch(): void
    {
        $assignee = $this->createUser('assignee@test.com');
        $owner = $this->createUser('owner@test.com');

        $search = new TicketSearch();
        $form = $this->formFactory->createNamed('', TicketSearchType::class, $search);
        $form->submit([
            'q' => 'menu',
            'priority' => TicketPriority::High->value,
            'overdue' => '1',
            'tri' => TicketRepository::SORT_DUE,
            'status' => TicketStatus::InProgress->value,
            'assignee' => (string) $assignee->getId(),
            'owner' => (string) $owner->getId(),
            'from' => '2026-11-01',
            'to' => '2026-12-01',
            'tag' => '7',
        ]);

        self::assertTrue($form->isSubmitted());
        self::assertTrue($form->isValid());
        self::assertSame($search, $form->getData());
        self::assertSame('menu', $search->q);
        self::assertSame(TicketPriority::High, $search->priority);
        self::assertTrue($search->overdue);
        self::assertSame(TicketRepository::SORT_DUE, $search->sort);
        self::assertSame(TicketStatus::InProgress, $search->status);
        self::assertSame($assignee, $search->assignee);
        self::assertSame($owner, $search->owner);
        self::assertSame('2026-11-01', $search->createdFrom?->format('Y-m-d'));
        self::assertSame('2026-12-01', $search->createdTo?->format('Y-m-d'));
        self::assertSame(7, $search->tagId);

        // Les paramètres générés gardent les noms d'URL historiques.
        self::assertSame([
            'q' => 'menu',
            'tag' => 7,
            'priority' => 'high',
            'overdue' => 1,
            'tri' => 'due',
            'status' => 'in_progress',
            'assignee' => $assignee->getId(),
            'owner' => $owner->getId(),
            'from' => '2026-11-01',
            'to' => '2026-12-01',
        ], $search->toQueryParams());
    }

    public function testInvalidFilterIsIgnoredWithoutDroppingValidOnes(): void
    {
        $search = new TicketSearch();
        $form = $this->formFactory->createNamed('', TicketSearchType::class, $search);
        $form->submit([
            'q' => 'menu',
            'priority' => 'impossible',
            'tri' => TicketRepository::SORT_OLDEST,
            'status' => 'bogus',
            'assignee' => '999999',
            'owner' => '999999',
            'from' => 'not-a-date',
            'to' => '2026-12-01',
            'tag' => 'pas-un-nombre',
        ]);

        self::assertFalse($form->isValid());
        self::assertSame($search, $form->getData());
        self::assertSame('menu', $search->q);
        self::assertSame(TicketRepository::SORT_OLDEST, $search->sort);
        self::assertSame('2026-12-01', $search->createdTo?->format('Y-m-d'));
        self::assertNull($search->priority);
        self::assertNull($search->status);
        self::assertNull($search->assignee);
        self::assertNull($search->owner);
        self::assertNull($search->createdFrom);
        self::assertNull($search->tagId);

        self::assertSame([
            'q' => 'menu',
            'tri' => 'oldest',
            'to' => '2026-12-01',
        ], $search->toQueryParams());
    }

    public function testOverdueZeroDoesNotActivateFilter(): void
    {
        $search = new TicketSearch();
        $form = $this->formFactory->createNamed('', TicketSearchType::class, $search);
        $form->submit(['overdue' => '0']);

        self::assertTrue($form->isValid());
        self::assertFalse($search->overdue);
        self::assertSame([], $search->toQueryParams());
    }

    public function testPageParameterDoesNotInvalidateForm(): void
    {
        $search = new TicketSearch();
        $form = $this->formFactory->createNamed('', TicketSearchType::class, $search);
        $form->submit(['q' => 'menu', 'page' => '2']);

        self::assertTrue($form->isValid());
        self::assertSame('menu', $search->q);
    }

    public function testInvalidSortFallsBackToRecent(): void
    {
        $search = new TicketSearch();
        $form = $this->formFactory->createNamed('', TicketSearchType::class, $search);
        $form->submit(['tri' => 'bogus']);

        self::assertFalse($form->isValid());
        self::assertSame(TicketRepository::SORT_RECENT, $search->sort);
        self::assertSame([], $search->toQueryParams());
    }
}
