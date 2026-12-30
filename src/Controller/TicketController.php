<?php

namespace App\Controller;

use App\Dto\TicketSearch;
use App\Entity\Attachment;
use App\Entity\Comment;
use App\Entity\Tag;
use App\Entity\Ticket;
use App\Entity\User;
use App\Enum\TicketPriority;
use App\Enum\TicketStatus;
use App\Form\AttachmentUploadType;
use App\Form\CommentType;
use App\Form\TicketSearchType;
use App\Form\TicketType;
use App\Repository\TagRepository;
use App\Repository\TicketRepository;
use App\Repository\UserRepository;
use App\Service\AttachmentStorage;
use Doctrine\ORM\EntityManagerInterface;
use Knp\Component\Pager\PaginatorInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;
use Symfony\Component\Routing\Attribute\Route;

final class TicketController extends AbstractController
{
    public function __construct(private readonly FormFactoryInterface $formFactory)
    {
    }

    #[Route('/', name: 'ticket.index', methods: ['GET'])]
    public function index(TicketRepository $ticketRepository, Request $req, PaginatorInterface $paginator, UserRepository $userRepository, TagRepository $tagRepository): Response
    {
        $search = $this->searchFromRequest($req);

        $pagination = $paginator->paginate(
            $ticketRepository->findVisibleTo($this->currentUser(), $search, $this->isGranted('ROLE_ADMIN')),
            $req->query->getInt('page', 1),
            10
        );

        $isAdmin = $this->isGranted('ROLE_ADMIN');
        $tag = null !== $search->tagId ? $tagRepository->find($search->tagId) : null;

        return $this->render('ticket/index.html.twig', [
            'pagination' => $pagination,
            'search' => $search,
            'filterParams' => $search->toQueryParams(),
            'tags' => $tagRepository->findAllOrdered(),
            'activeFilters' => $this->describeActiveFilters($search, $tag),
            'users' => $isAdmin ? $userRepository->findBy([], ['email' => 'ASC']) : [],
            'isAdmin' => $isAdmin,
            'priorities' => TicketPriority::filterChoices(),
            'statuses' => TicketStatus::cases(),
            'sortOptions' => $this->sortOptions(),
        ]);
    }

    #[Route('/ticket/new', name: 'ticket.new', methods: ['GET', 'POST'])]
    public function createTicket(EntityManagerInterface $em, Request $req): Response
    {
        $ticket = new Ticket();
        $ticket->setCreatedAt(new \DateTimeImmutable());
        $ticket->setStatus(TicketStatus::Open);
        $ticket->setOwner($this->currentUser());

        $form = $this->createForm(TicketType::class, $ticket, [
            'allow_assignment' => $this->isGranted('ROLE_ADMIN'),
        ]);
        $form->handleRequest($req);

        if ($form->isSubmitted() && $form->isValid()) {
            $em->persist($ticket);
            $em->flush();

            $this->addFlash('success', 'Le ticket a bien été créé !');

            return $this->redirectToRoute('ticket.index', [], Response::HTTP_SEE_OTHER);
        }

        return $this->render('ticket/new.html.twig', [
            'form' => $form,
        ]);
    }

    #[Route('/ticket/{id}/edit', name: 'ticket.edit', methods: ['GET', 'POST'])]
    public function editTicket(Ticket $ticket, Request $req, EntityManagerInterface $em): Response
    {
        $this->denyAccessUnlessGranted('TICKET_EDIT', $ticket);

        $form = $this->createForm(TicketType::class, $ticket, [
            'allow_assignment' => $this->isGranted('TICKET_ASSIGN', $ticket),
        ]);
        $form->handleRequest($req);

        if ($form->isSubmitted() && $form->isValid()) {
            $em->flush();
            $this->addFlash('success', 'Le ticket a bien été modifié !');

            return $this->redirectToRoute('ticket.edit', ['id' => $ticket->getId()], Response::HTTP_SEE_OTHER);
        }

        $commentForm = $this->createForm(CommentType::class, new Comment(), [
            'action' => $this->generateUrl('ticket.comment', ['id' => $ticket->getId()]),
        ]);

        $uploadForm = $this->createForm(AttachmentUploadType::class, null, [
            'action' => $this->generateUrl('ticket.attachment.upload', ['id' => $ticket->getId()]),
        ]);

        return $this->render('ticket/edit.html.twig', [
            'ticket' => $ticket,
            'form' => $form,
            'commentForm' => $commentForm,
            'uploadForm' => $uploadForm,
        ]);
    }

    #[Route('/ticket/{id}/comment', name: 'ticket.comment', methods: ['POST'])]
    public function addComment(Ticket $ticket, Request $req, EntityManagerInterface $em): Response
    {
        $this->denyAccessUnlessGranted('TICKET_VIEW', $ticket);

        $user = $this->getUser();
        if (!$user instanceof User) {
            throw $this->createAccessDeniedException();
        }

        $comment = new Comment();
        $comment->setTicket($ticket);
        $comment->setAuthor($user);

        $form = $this->createForm(CommentType::class, $comment, [
            'action' => $this->generateUrl('ticket.comment', ['id' => $ticket->getId()]),
        ]);
        $form->handleRequest($req);

        if ($form->isSubmitted() && $form->isValid()) {
            $em->persist($comment);
            $em->flush();
            $this->addFlash('success', 'Commentaire ajouté.');
        } else {
            $this->addFlash('error', 'Le commentaire ne peut pas être vide.');
        }

        return $this->redirectToRoute('ticket.edit', ['id' => $ticket->getId()], Response::HTTP_SEE_OTHER);
    }

    #[Route('/ticket/{id}/attachment', name: 'ticket.attachment.upload', methods: ['POST'])]
    public function uploadAttachment(Ticket $ticket, Request $req, EntityManagerInterface $em, AttachmentStorage $storage): Response
    {
        $this->denyAccessUnlessGranted('TICKET_EDIT', $ticket);

        $form = $this->createForm(AttachmentUploadType::class);
        $form->handleRequest($req);

        if (!$form->isSubmitted() || !$form->isValid()) {
            $messages = [];
            foreach ($form->getErrors(true) as $error) {
                $messages[] = $error->getMessage();
            }
            $this->addFlash('error', implode(' ', array_unique($messages)));

            return $this->redirectToRoute('ticket.edit', ['id' => $ticket->getId()], Response::HTTP_SEE_OTHER);
        }

        /** @var \App\Dto\AttachmentUploadData $data */
        $data = $form->getData();
        $uploadedFile = $data->file;
        if (!$uploadedFile instanceof UploadedFile) {
            $this->addFlash('error', 'Aucun fichier n\'a été téléversé.');

            return $this->redirectToRoute('ticket.edit', ['id' => $ticket->getId()], Response::HTTP_SEE_OTHER);
        }

        $mimeType = (string) $uploadedFile->getMimeType();
        $size = (int) $uploadedFile->getSize();
        $originalName = $uploadedFile->getClientOriginalName();

        $storedName = $storage->store($uploadedFile);

        $attachment = new Attachment();
        $attachment->setTicket($ticket);
        $user = $this->getUser();
        if ($user instanceof User) {
            $attachment->setUploadedBy($user);
        }
        $attachment->setStoredName($storedName);
        $attachment->setOriginalName($originalName);
        $attachment->setMimeType($mimeType);
        $attachment->setSize($size);

        $em->persist($attachment);

        try {
            $em->flush();
        } catch (\Throwable $e) {
            // La ligne n'a pas été écrite : on ne laisse pas le fichier orphelin.
            $storage->delete($storedName);

            throw $e;
        }

        $this->addFlash('success', 'Pièce jointe ajoutée.');

        return $this->redirectToRoute('ticket.edit', ['id' => $ticket->getId()], Response::HTTP_SEE_OTHER);
    }

    #[Route('/ticket/attachment/{id}/download', name: 'ticket.attachment.download', methods: ['GET'])]
    public function downloadAttachment(Attachment $attachment, AttachmentStorage $storage): Response
    {
        $ticket = $attachment->getTicket();
        if (!$ticket instanceof Ticket) {
            throw $this->createNotFoundException();
        }
        $this->denyAccessUnlessGranted('TICKET_VIEW', $ticket);

        $path = $storage->path($attachment->getStoredName());
        if (!is_file($path)) {
            throw $this->createNotFoundException();
        }

        return $this->file($path, $attachment->getOriginalName(), ResponseHeaderBag::DISPOSITION_ATTACHMENT);
    }

    #[Route('/ticket/attachment/{id}/delete', name: 'ticket.attachment.delete', methods: ['POST'])]
    public function deleteAttachment(Attachment $attachment, Request $req, EntityManagerInterface $em): Response
    {
        $ticket = $attachment->getTicket();
        if (!$ticket instanceof Ticket) {
            throw $this->createNotFoundException();
        }
        $this->denyAccessUnlessGranted('TICKET_EDIT', $ticket);

        if ($this->isCsrfTokenValid('attachment_delete'.$attachment->getId(), $req->request->get('_token'))) {
            $em->remove($attachment);
            $em->flush();

            $this->addFlash('success', 'Pièce jointe supprimée.');
        }

        return $this->redirectToRoute('ticket.edit', ['id' => $ticket->getId()], Response::HTTP_SEE_OTHER);
    }

    #[Route('/ticket/{id}/delete', name: 'ticket.delete', methods: ['POST'])]
    public function deleteTicket(Ticket $ticket, Request $req, EntityManagerInterface $em): Response
    {
        $this->denyAccessUnlessGranted('TICKET_DELETE', $ticket);

        if ($this->isCsrfTokenValid('delete'.$ticket->getId(), $req->request->get('_token'))) {
            $em->remove($ticket);
            $em->flush();
            $this->addFlash('success', 'Le ticket a bien été supprimé !');
        }

        return $this->redirectToRoute('ticket.index', [], Response::HTTP_SEE_OTHER);
    }

    #[Route('/tickets/kanban', name: 'ticket.kanban', methods: ['GET'])]
    public function kanban(TicketRepository $ticketRepository, Request $req, UserRepository $userRepository, TagRepository $tagRepository): Response
    {
        $search = $this->searchFromRequest($req);

        // Le Kanban organise justement les tickets par statut : le filtre
        // « statut » de la liste n'y a pas de sens et masquerait des colonnes.
        $search->status = null;

        $tickets = $ticketRepository->findVisibleTo($this->currentUser(), $search, $this->isGranted('ROLE_ADMIN'));

        $columns = [];
        foreach (TicketStatus::cases() as $status) {
            $columns[$status->value] = [];
        }

        foreach ($tickets as $ticket) {
            $columns[$ticket->getStatus()->value][] = $ticket;
        }

        $isAdmin = $this->isGranted('ROLE_ADMIN');

        return $this->render('ticket/kanban.html.twig', [
            'columns' => $columns,
            'statuses' => TicketStatus::cases(),
            'search' => $search,
            'filterParams' => $search->toQueryParams(),
            'tags' => $tagRepository->findAllOrdered(),
            'users' => $isAdmin ? $userRepository->findBy([], ['email' => 'ASC']) : [],
            'isAdmin' => $isAdmin,
            'priorities' => TicketPriority::filterChoices(),
        ]);
    }

    #[Route('/ticket/{id}/status', name: 'ticket.status', methods: ['POST'])]
    public function updateStatus(Ticket $ticket, Request $req, EntityManagerInterface $em): Response
    {
        $this->denyAccessUnlessGranted('TICKET_TOGGLE', $ticket);

        if (!$this->isCsrfTokenValid('status'.$ticket->getId(), (string) $req->request->get('_token'))) {
            if ($req->isXmlHttpRequest()) {
                return new JsonResponse(['error' => 'Jeton CSRF invalide.'], Response::HTTP_BAD_REQUEST);
            }

            $this->addFlash('error', 'Le statut n\'a pas pu être modifié : session expirée.');

            return $this->redirectToRoute('ticket.index', [], Response::HTTP_SEE_OTHER);
        }

        $requested = $req->request->get('status');
        $status = is_string($requested) ? TicketStatus::tryFrom($requested) : null;
        $status ??= $ticket->getStatus()->next();

        $ticket->setStatus($status);
        $em->flush();

        if ($req->isXmlHttpRequest()) {
            return new JsonResponse([
                'id' => $ticket->getId(),
                'status' => $status->value,
                'label' => $status->label(),
                'badgeVariant' => $status->badgeVariant(),
            ]);
        }

        // Redirect en conservant les filtres actifs.
        return $this->redirectToRoute('ticket.index', $this->searchFromHiddenFields($req)->toQueryParams(), Response::HTTP_SEE_OTHER);
    }

    private function currentUser(): User
    {
        $user = $this->getUser();

        if (!$user instanceof User) {
            throw $this->createAccessDeniedException();
        }

        return $user;
    }

    /**
     * Hydrate les filtres depuis la requête GET via le formulaire dédié.
     */
    private function searchFromRequest(Request $req): TicketSearch
    {
        $form = $this->formFactory->createNamed('', TicketSearchType::class, new TicketSearch());
        $form->handleRequest($req);

        return $this->normalizeSearch($form->getData());
    }

    /**
     * Reconstruit les filtres actifs à partir des champs cachés du formulaire
     * de changement de statut.
     */
    private function searchFromHiddenFields(Request $req): TicketSearch
    {
        $form = $this->formFactory->createNamed('', TicketSearchType::class, new TicketSearch());
        $params = [];

        foreach (array_keys($form->all()) as $name) {
            $value = $req->request->get('_'.$name);
            if (is_string($value) && '' !== $value) {
                $params[$name] = $value;
            }
        }

        $form->submit($params);

        return $this->normalizeSearch($form->getData());
    }

    private function normalizeSearch(mixed $data): TicketSearch
    {
        if (!$data instanceof TicketSearch) {
            throw new \LogicException('Le formulaire de recherche doit produire un TicketSearch.');
        }

        return $data;
    }

    /**
     * Libellés des tris, dans l'ordre défini par TicketRepository::SORTS.
     *
     * @return array<string, string>
     */
    private function sortOptions(): array
    {
        $labels = [
            TicketRepository::SORT_RECENT => 'Plus récents',
            TicketRepository::SORT_OLDEST => 'Plus anciens',
            TicketRepository::SORT_PRIORITY => 'Priorité',
            TicketRepository::SORT_DUE => 'Échéance',
        ];

        $options = [];
        foreach (TicketRepository::SORTS as $sort) {
            $options[$sort] = $labels[$sort];
        }

        return $options;
    }

    #[Route('/ticket/export', name: 'ticket.export', methods: ['GET'])]
    public function exportTickets(TicketRepository $ticketRepository, Request $req): Response
    {
        $search = $this->searchFromRequest($req);
        $user = $this->currentUser();

        $tickets = $ticketRepository->findVisibleTo($user, $search, $this->isGranted('ROLE_ADMIN'));

        $handle = fopen('php://temp', 'r+');
        fputcsv($handle, ['ID', 'Nom', 'Statut', 'Étiquettes', 'Commentaire', 'Créé le', 'Priorité', 'Échéance'], ';', '"', '');

        foreach ($tickets as $ticket) {
            fputcsv($handle, [
                $ticket->getId(),
                $this->escapeSpreadsheetFormula($ticket->getName()),
                $ticket->getStatus()->label(),
                $this->escapeSpreadsheetFormula(implode(', ', $ticket->getTags()->map(static fn (Tag $tag): string => (string) $tag->getName())->toArray())),
                $this->escapeSpreadsheetFormula($ticket->getComment()),
                $ticket->getCreatedAt()?->format('d/m/Y H:i'),
                $ticket->getPriority()->label(),
                $ticket->getDueDate()?->format('d/m/Y'),
            ], ';', '"', '');
        }

        rewind($handle);
        $csv = "\xEF\xBB\xBF".stream_get_contents($handle);
        fclose($handle);

        $response = new Response($csv);
        $response->headers->set('Content-Type', 'text/csv; charset=UTF-8');
        $response->headers->set('Content-Disposition', 'attachment; filename="tickets.csv"');

        return $response;
    }

    /**
     * Neutralises CSV/formula injection: a value starting with =, +, -, @ or a
     * control character would be evaluated as a formula by spreadsheet apps.
     */
    private function escapeSpreadsheetFormula(?string $value): string
    {
        $value = (string) $value;

        if ('' !== $value && str_contains("=+-@\t\r", $value[0])) {
            return "'".$value;
        }

        return $value;
    }

    /**
     * Libellés des filtres réellement appliqués.
     *
     * La liste est rendue en pastilles retirables : l'utilisateur voit d'un
     * coup d'œil ce qui restreint la liste, et peut retirer un seul filtre
     * sans perdre les autres.
     *
     * `params` contient les paramètres d'URL à supprimer pour retirer le filtre.
     *
     * @return list<array{label: string, params: list<string>}>
     */
    private function describeActiveFilters(TicketSearch $search, ?Tag $tag): array
    {
        $chips = [];

        if (null !== $search->q && '' !== trim($search->q)) {
            $chips[] = ['label' => '« '.$search->q.' »', 'params' => ['q']];
        }

        if (null !== $search->tagId) {
            $label = $tag instanceof Tag ? (string) $tag->getName() : '#'.$search->tagId;
            $chips[] = ['label' => 'Étiquette : '.$label, 'params' => ['tag']];
        }

        if (null !== $search->priority) {
            $chips[] = ['label' => 'Priorité : '.$search->priority->label(), 'params' => ['priority']];
        }

        if ($search->overdue) {
            $chips[] = ['label' => 'En retard', 'params' => ['overdue']];
        }

        if (null !== $search->status) {
            $chips[] = ['label' => 'Statut : '.$search->status->label(), 'params' => ['status']];
        }

        if ('none' === $search->assignee) {
            $chips[] = ['label' => 'Non assignés', 'params' => ['assignee']];
        } elseif ($search->assignee instanceof User) {
            $chips[] = ['label' => 'Assigné à '.(string) $search->assignee->getEmail(), 'params' => ['assignee']];
        }

        if (null !== $search->owner) {
            $chips[] = ['label' => 'Propriétaire : '.(string) $search->owner->getEmail(), 'params' => ['owner']];
        }

        return [...$chips, ...$this->describePeriodFilter($search->createdFrom, $search->createdTo)];
    }

    /**
     * @return list<array{label: string, params: list<string>}>
     */
    private function describePeriodFilter(?\DateTimeImmutable $from, ?\DateTimeImmutable $to): array
    {
        $params = ['from', 'to'];

        if (null !== $from && null !== $to) {
            return [['label' => sprintf('Créés du %s au %s', $from->format('d/m/Y'), $to->format('d/m/Y')), 'params' => $params]];
        }

        if (null !== $from) {
            return [['label' => 'Créés depuis le '.$from->format('d/m/Y'), 'params' => $params]];
        }

        if (null !== $to) {
            return [['label' => 'Créés jusqu\'au '.$to->format('d/m/Y'), 'params' => $params]];
        }

        return [];
    }
}
