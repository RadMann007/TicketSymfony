<?php

namespace App\Controller;

use App\Entity\User;
use App\Enum\TicketStatus;
use App\Repository\TicketRepository;
use App\Service\DashboardAnalytics;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[Route('/dashboard', name: 'dashboard.')]
#[IsGranted('ROLE_USER')]
final class DashboardController extends AbstractController
{
    #[Route('', name: 'index', methods: ['GET'])]
    public function index(TicketRepository $ticketRepository, DashboardAnalytics $analytics): Response
    {
        $user = $this->getUser();

        if (!$user instanceof User) {
            throw $this->createAccessDeniedException();
        }

        $myTotal = $ticketRepository->countByOwnerAndStatus($user);
        $myDone = $ticketRepository->countByOwnerAndStatus($user, TicketStatus::Done);
        $assignedTotal = $ticketRepository->countAssignedTo($user);
        $assignedDone = $ticketRepository->countAssignedTo($user, TicketStatus::Done);

        $data = [
            'myTotal' => $myTotal,
            'myOpen' => $myTotal - $myDone,
            'myDone' => $myDone,
            'assignedTotal' => $assignedTotal,
            'assignedOpen' => $assignedTotal - $assignedDone,
            'overdue' => $ticketRepository->countOverdueForUser($user),
            'latest' => $ticketRepository->findLatestForUser($user, 5),
        ];

        // Global figures expose every account: reserved to administrators.
        if ($this->isGranted('ROLE_ADMIN')) {
            $byOwner = $ticketRepository->countByOwner();
            usort($byOwner, static fn (array $a, array $b): int => $b['total'] <=> $a['total']);

            $data['globalTotal'] = $ticketRepository->countAll();
            $data['globalOpen'] = $ticketRepository->countNotDone();
            $data['globalDone'] = $ticketRepository->countByStatus(TicketStatus::Done);
            $data['byOwner'] = $byOwner;
        }

        $data['analytics'] = $analytics->summarize($user, $this->isGranted('ROLE_ADMIN'));

        return $this->render('dashboard/index.html.twig', $data);
    }
}
