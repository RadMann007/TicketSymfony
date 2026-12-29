<?php

namespace App\Controller;

use App\Dto\TicketInput;
use App\Dto\TicketSearch;
use App\Entity\Ticket;
use App\Entity\User;
use App\Enum\TicketPriority;
use App\Enum\TicketStatus;
use App\Repository\TicketRepository;
use App\Security\Voter\TicketVoter;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Serializer\SerializerInterface;

final class TicketApiController extends AbstractController
{
    private const array SERIALIZATION_GROUPS = ['groups' => 'getTickets'];

    #[Route('/api/tickets', name: 'allticketsApi', methods: ['GET'])]
    public function getAllTicket(TicketRepository $ticketRepository, SerializerInterface $serializer): JsonResponse
    {
        $user = $this->requireUser();

        // Un admin voit tous les tickets (TICKET_VIEW lui est toujours accordé),
        // les autres seulement ceux dont ils sont propriétaires ou assignés.
        $tickets = $ticketRepository->findVisibleTo($user, new TicketSearch(), $this->isGranted('ROLE_ADMIN'));

        return $this->jsonResponse($serializer, $tickets, Response::HTTP_OK);
    }

    #[Route('/api/tickets/{id}', name: 'detailTicketApi', methods: ['GET'])]
    public function getDetailTicket(Ticket $ticket, SerializerInterface $serializer): JsonResponse
    {
        $this->denyAccessUnlessGranted('TICKET_VIEW', $ticket);

        return $this->jsonResponse($serializer, $ticket, Response::HTTP_OK);
    }

    #[Route('/api/tickets/{id}', name: 'deleteTicketApi', methods: ['DELETE'])]
    public function deleteTicketApi(Ticket $ticket, EntityManagerInterface $em): JsonResponse
    {
        $this->denyAccessUnlessGranted('TICKET_DELETE', $ticket);

        $em->remove($ticket);
        $em->flush();

        return new JsonResponse(null, Response::HTTP_NO_CONTENT);
    }

    #[Route('/api/tickets', name: 'createTicketApi', methods: ['POST'])]
    public function createTicketApi(
        #[MapRequestPayload(validationGroups: ['create'])] TicketInput $input,
        SerializerInterface $serializer,
        EntityManagerInterface $em,
        UrlGeneratorInterface $urlGenerator,
    ): JsonResponse {
        $user = $this->requireUser();

        $ticket = new Ticket();
        $ticket->setName((string) $input->name);
        $ticket->setComment($input->comment);
        $ticket->setStatus(TicketStatus::Open);
        $ticket->setCreatedAt(new \DateTimeImmutable());
        $ticket->setOwner($user);

        $this->applyCreateFields($input, $ticket, $em);

        $em->persist($ticket);
        $em->flush();

        $location = $urlGenerator->generate('detailTicketApi', ['id' => $ticket->getId()], UrlGeneratorInterface::ABSOLUTE_URL);

        return $this->jsonResponse($serializer, $ticket, Response::HTTP_CREATED, ['Location' => $location]);
    }

    #[Route('/api/tickets/{id}', name: 'updateTicketApi', methods: ['PATCH'])]
    public function updateTicketApi(
        #[MapRequestPayload(validationGroups: ['update'])] TicketInput $input,
        Ticket $ticket,
        Request $request,
        SerializerInterface $serializer,
        EntityManagerInterface $em,
    ): JsonResponse {
        $this->denyAccessUnlessGranted(TicketVoter::EDIT, $ticket);

        // MapRequestPayload ne conserve pas la présence des clés : on relit le
        // corps pour distinguer « champ absent » de « champ explicitement null ».
        $payload = $request->getPayload()->all();
        $provided = static fn (string $field): bool => array_key_exists($field, $payload);

        if ($provided('name')) {
            if (null === $input->name || '' === trim($input->name)) {
                throw new UnprocessableEntityHttpException('Le nom du ticket ne peut pas être vide.');
            }

            $ticket->setName($input->name);
        }

        // Les champs nullables peuvent être vidés en envoyant explicitement null.
        if ($provided('comment')) {
            $ticket->setComment($input->comment);
        }

        if ($provided('dueDate')) {
            $ticket->setDueDate($input->dueDate);
        }

        if ($provided('assignedToId')) {
            $this->applyAssignee($input->assignedToId, $ticket, $em);
        }

        if ($provided('priority')) {
            $ticket->setPriority($input->priority ?? TicketPriority::Normal);
        }

        if ($provided('status') && $provided('isDone')) {
            throw new UnprocessableEntityHttpException('Fournissez soit « status », soit « isDone », pas les deux.');
        }

        if ($provided('status')) {
            if (null === $input->status) {
                throw new UnprocessableEntityHttpException('Le statut ne peut pas être null.');
            }

            $ticket->setStatus($input->status);
        }

        // « isDone » reste un raccourci de compatibilité : true clôture,
        // false rouvre. Le droit de basculer le statut est vérifié par le voter.
        if ($provided('isDone')) {
            $this->denyAccessUnlessGranted(TicketVoter::TOGGLE, $ticket);

            if (null === $input->isDone) {
                throw new UnprocessableEntityHttpException('« isDone » doit valoir true ou false.');
            }

            $ticket->setStatus($input->isDone ? TicketStatus::Done : TicketStatus::Open);
        }

        $em->flush();

        return $this->jsonResponse($serializer, $ticket, Response::HTTP_OK);
    }

    /**
     * Applique les champs optionnels d'une création (null = non fourni).
     */
    private function applyCreateFields(TicketInput $input, Ticket $ticket, EntityManagerInterface $em): void
    {
        if (null !== $input->status && null !== $input->isDone) {
            throw new UnprocessableEntityHttpException('Fournissez soit « status », soit « isDone », pas les deux.');
        }

        if (null !== $input->priority) {
            $ticket->setPriority($input->priority);
        }

        if (null !== $input->status) {
            $ticket->setStatus($input->status);
        } elseif (null !== $input->isDone) {
            $ticket->setStatus($input->isDone ? TicketStatus::Done : TicketStatus::Open);
        }

        if (null !== $input->dueDate) {
            $ticket->setDueDate($input->dueDate);
        }

        if (null !== $input->assignedToId) {
            $this->applyAssignee($input->assignedToId, $ticket, $em);
        }
    }

    /**
     * Assigne le ticket, ou le désassigne quand l'identifiant vaut null.
     */
    private function applyAssignee(?int $assignedToId, Ticket $ticket, EntityManagerInterface $em): void
    {
        // Seul un admin peut modifier l'assignation.
        $this->denyAccessUnlessGranted(TicketVoter::ASSIGN, $ticket);

        if (null === $assignedToId) {
            $ticket->setAssignedTo(null);

            return;
        }

        $assignee = $em->getRepository(User::class)->find($assignedToId);
        if (!$assignee instanceof User) {
            throw new UnprocessableEntityHttpException('Utilisateur assigné introuvable.');
        }

        $ticket->setAssignedTo($assignee);
    }

    private function requireUser(): User
    {
        $user = $this->getUser();

        if (!$user instanceof User) {
            throw $this->createAccessDeniedException();
        }

        return $user;
    }

    private function jsonResponse(SerializerInterface $serializer, mixed $data, int $status, array $headers = []): JsonResponse
    {
        return new JsonResponse(
            $serializer->serialize($data, 'json', self::SERIALIZATION_GROUPS),
            $status,
            $headers,
            true
        );
    }
}
