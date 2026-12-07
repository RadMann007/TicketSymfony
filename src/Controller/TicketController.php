<?php

namespace App\Controller;

use App\Entity\Attachment;
use App\Entity\Comment;
use App\Entity\Tag;
use App\Entity\Ticket;
use App\Entity\User;
use App\Enum\TicketPriority;
use App\Enum\TicketStatus;
use App\Form\AttachmentUploadType;
use App\Form\CommentType;
use App\Form\TicketType;
use App\Repository\TagRepository;
use App\Repository\TicketRepository;
use App\Repository\UserRepository;
use App\Service\AttachmentStorage;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Knp\Component\Pager\PaginatorInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;
use Symfony\Component\Routing\Attribute\Route;

final class TicketController extends AbstractController
{
    #[Route('/', name: 'ticket.index', methods: ['GET'])]
    public function index(TicketRepository $ticketRepository, Request $req, PaginatorInterface $paginator, UserRepository $userRepository, TagRepository $tagRepository): Response
    {
        $filters = $this->readFilters($req, $userRepository, $tagRepository);

        // Une étiquette inconnue (lien enregistré vers une étiquette supprimée)
        // ne doit jamais élargir la liste : on renvoie zéro ticket.
        $tickets = $filters['unknownTag'] ? [] : $ticketRepository->findVisibleTo(
            $this->getUser(),
            $filters['q'],
            $filters['priority'],
            $filters['overdue'],
            $filters['sort'],
            $filters['statusFilter'],
            $filters['assignee'],
            $filters['unassigned'],
            $filters['owner'],
            $filters['createdFrom'],
            $filters['createdTo'],
            $filters['tags'],
            $filters['activeOnly'],
            $this->isGranted('ROLE_ADMIN'),
        );

        $pagination = $paginator->paginate(
            $tickets,
            $req->query->getInt('page', 1),
            10
        );

        $isAdmin = $this->isGranted('ROLE_ADMIN');

        return $this->render('ticket/index.html.twig', [
            'pagination' => $pagination,
            'q' => $filters['q'],
            'priority' => $filters['priority'],
            'overdue' => $filters['overdue'],
            'sort' => $filters['sort'],
            'status' => $filters['status'],
            'assignee' => $filters['assigneeId'],
            'unassigned' => $filters['unassigned'],
            'owner' => $filters['ownerId'],
            'createdFrom' => $filters['createdFrom'],
            'createdTo' => $filters['createdTo'],
            'tag' => $filters['tagParam'],
            'tagIds' => $filters['tagIds'],
            'unknownTag' => $filters['unknownTag'],
            'tags' => $tagRepository->findAllOrdered(),
            'activeFilters' => $this->describeActiveFilters($filters),
            'users' => $isAdmin ? $userRepository->findBy([], ['email' => 'ASC']) : [],
            'isAdmin' => $isAdmin,
            'sortOptions' => [
                TicketRepository::SORT_RECENT => 'Plus récents',
                TicketRepository::SORT_OLDEST => 'Plus anciens',
                TicketRepository::SORT_PRIORITY => 'Priorité',
                TicketRepository::SORT_DUE => 'Échéance',
            ],
        ]);
    }

    #[Route('/ticket/new', name: 'ticket.new', methods: ['GET', 'POST'])]
    public function createTicket(EntityManagerInterface $em, Request $req): Response
    {
        $ticket = new Ticket();
        $ticket->setCreatedAt(new DateTimeImmutable());
        $ticket->setStatus(TicketStatus::Open);
        $ticket->setOwner($this->getUser());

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

        if ($this->isCsrfTokenValid('attachment_delete' . $attachment->getId(), $req->request->get('_token'))) {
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

        if ($this->isCsrfTokenValid('delete' . $ticket->getId(), $req->request->get('_token'))) {
                $em->remove($ticket);
                $em->flush();
                $this->addFlash('success', 'Le ticket a bien été supprimé !');
            }

        return $this->redirectToRoute('ticket.index', [], Response::HTTP_SEE_OTHER);
    }

    #[Route('/tickets/kanban', name: 'ticket.kanban', methods: ['GET'])]
    public function kanban(TicketRepository $ticketRepository, Request $req, UserRepository $userRepository, TagRepository $tagRepository): Response
    {
        $filters = $this->readFilters($req, $userRepository, $tagRepository);

        // Le Kanban organise justement les tickets par statut : le filtre
        // « statut » de la liste n'y a pas de sens et masquerait des colonnes.
        $filters['statusFilter'] = null;

        $tickets = $filters['unknownTag'] ? [] : $ticketRepository->findVisibleTo(
            $this->getUser(),
            $filters['q'],
            $filters['priority'],
            $filters['overdue'],
            $filters['sort'],
            $filters['statusFilter'],
            $filters['assignee'],
            $filters['unassigned'],
            $filters['owner'],
            $filters['createdFrom'],
            $filters['createdTo'],
            $filters['tags'],
            $filters['activeOnly'],
            $this->isGranted('ROLE_ADMIN'),
        );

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
            'q' => $filters['q'],
            'priority' => $filters['priority'],
            'overdue' => $filters['overdue'],
            'sort' => $filters['sort'],
            'status' => $filters['status'],
            'assignee' => $filters['assigneeId'],
            'owner' => $filters['ownerId'],
            'createdFrom' => $filters['createdFrom'],
            'createdTo' => $filters['createdTo'],
            'tag' => $filters['tagParam'],
            'tagIds' => $filters['tagIds'],
            'unknownTag' => $filters['unknownTag'],
            'tags' => $tagRepository->findAllOrdered(),
            'users' => $isAdmin ? $userRepository->findBy([], ['email' => 'ASC']) : [],
            'isAdmin' => $isAdmin,
            'sortOptions' => [
                TicketRepository::SORT_RECENT => 'Plus récents',
                TicketRepository::SORT_OLDEST => 'Plus anciens',
                TicketRepository::SORT_PRIORITY => 'Priorité',
                TicketRepository::SORT_DUE => 'Échéance',
            ],
        ]);
    }

    #[Route('/ticket/{id}/status', name: 'ticket.status', methods: ['POST'])]
    public function updateStatus(Ticket $ticket, Request $req, EntityManagerInterface $em): Response
    {
        $this->denyAccessUnlessGranted('TICKET_TOGGLE', $ticket);

        if (!$this->isCsrfTokenValid('status' . $ticket->getId(), (string) $req->request->get('_token'))) {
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
        return $this->redirectToRoute('ticket.index', $this->filterParamsFromRequest($req), Response::HTTP_SEE_OTHER);
    }

    /**
     * Reconstruit les filtres actifs à partir des champs cachés du formulaire.
     *
     * @return array<string, string>
     */
    private function filterParamsFromRequest(Request $req): array
    {
        $params = [];

        foreach (['q', 'priority', 'overdue', 'tri', 'status', 'assignee', 'owner', 'from', 'to', 'tag'] as $name) {
            $value = $req->request->get('_' . $name);
            if (is_string($value) && '' !== $value) {
                $params[$name] = $value;
            }
        }

        if (isset($params['priority']) && null === TicketPriority::tryFrom($params['priority'])) {
            unset($params['priority']);
        }

        if (isset($params['status']) && !in_array($params['status'], ['all', 'active'], true) && null === TicketStatus::tryFrom($params['status'])) {
            unset($params['status']);
        }

        if (isset($params['tri']) && !in_array($params['tri'], TicketRepository::SORTS, true)) {
            unset($params['tri']);
        }

        if (isset($params['tag'])) {
            $tagIds = [];
            foreach (explode(',', $params['tag']) as $tagId) {
                if (ctype_digit($tagId)) {
                    $tagIds[] = (int) $tagId;
                }
            }

            $tagIds = array_values(array_unique($tagIds));
            if ([] === $tagIds) {
                unset($params['tag']);
            } else {
                $params['tag'] = implode(',', $tagIds);
            }
        }

        return $params;
    }

    #[Route('/ticket/export', name: 'ticket.export', methods: ['GET'])]
    public function exportTickets(TicketRepository $ticketRepository, Request $req, UserRepository $userRepository, TagRepository $tagRepository): Response
    {
        $filters = $this->readFilters($req, $userRepository, $tagRepository);
        $user = $this->getUser();

        $tickets = $filters['unknownTag'] ? [] : $ticketRepository->findVisibleTo(
            $user,
            $filters['q'],
            $filters['priority'],
            $filters['overdue'],
            $filters['sort'],
            $filters['statusFilter'],
            $filters['assignee'],
            $filters['unassigned'],
            $filters['owner'],
            $filters['createdFrom'],
            $filters['createdTo'],
            $filters['tags'],
            $filters['activeOnly'],
            $this->isGranted('ROLE_ADMIN'),
        );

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
        $csv = "\xEF\xBB\xBF" . stream_get_contents($handle);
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

        if ($value !== '' && str_contains("=+-@\t\r", $value[0])) {
            return "'" . $value;
        }

        return $value;
    }

    /**
     * @return array{q: ?string, priority: ?TicketPriority, overdue: bool, sort: string, status: string, statusFilter: ?TicketStatus, assignee: ?User, unassigned: bool, assigneeId: int|'none'|null, owner: ?User, ownerId: ?int, createdFrom: ?DateTimeImmutable, createdTo: ?DateTimeImmutable, tags: list<Tag>, tagIds: list<int>, tagParam: ?string, activeOnly: bool, unknownTag: bool}
     */
    private function readFilters(Request $req, UserRepository $userRepository, TagRepository $tagRepository): array
    {
        $priority = $req->query->get('priority');
        $sort = (string) $req->query->get('tri', TicketRepository::SORT_RECENT);
        $requestedStatus = (string) $req->query->get('status', 'all');

        // `active` est un pseudo-statut : « tout sauf terminé ». Le tableau de
        // bord s'en sert pour que le lien d'une étiquette liste exactement les
        // tickets que son compteur prend en compte.
        $activeOnly = 'active' === $requestedStatus;

        $status = in_array(
            $requestedStatus,
            array_map(static fn (TicketStatus $status): string => $status->value, TicketStatus::cases()),
            true,
        ) ? $requestedStatus : ($activeOnly ? 'active' : 'all');

        $assigneeId = $req->query->get('assignee');
        $unassigned = 'none' === $assigneeId;
        $assignee = null;
        if (is_string($assigneeId) && ctype_digit($assigneeId)) {
            $assignee = $userRepository->find((int) $assigneeId);
        }

        $ownerId = $req->query->get('owner');
        $owner = null;
        if (is_string($ownerId) && ctype_digit($ownerId)) {
            $owner = $userRepository->find((int) $ownerId);
        }

        $createdFrom = $this->parseDate($req->query->get('from'));
        $createdTo = $this->parseDate($req->query->get('to'));

        // Le filtre d'étiquettes accepte `?tag=1,2` (liens, export) et
        // `?tag[]=1&tag[]=2` (cases à cocher du formulaire). Les deux formes
        // sont normalisées en liste d'identifiants, puis en entités.
        // InputBag::get() refuse les tableaux : on lit la valeur brute.
        $rawTags = $req->query->all()['tag'] ?? null;
        $rawTagIds = is_array($rawTags) ? $rawTags : explode(',', (string) $rawTags);
        $tagIds = [];
        foreach ($rawTagIds as $rawTagId) {
            if (is_string($rawTagId) && ctype_digit($rawTagId)) {
                $tagIds[] = (int) $rawTagId;
            }
        }
        $tagIds = array_values(array_unique($tagIds));
        $requestedTagIds = $tagIds;

        $tags = [] === $tagIds ? [] : $tagRepository->findBy(['id' => $tagIds]);

        // Un identifiant inconnu (étiquette supprimée, lien un peu ancien) ne
        // doit pas être ignoré en silence : sinon `?tag=999999` afficherait
        // tout et `?tag=12,999999` se comporterait comme `?tag=12`.
        $unknownTag = count($tags) !== count($tagIds);

        usort($tags, static fn (Tag $a, Tag $b): int => strcasecmp((string) $a->getName(), (string) $b->getName()));
        $tagIds = array_map(static fn (Tag $tag): int => (int) $tag->getId(), $tags);

        return [
            'q' => $req->query->get('q'),
            'priority' => is_string($priority) ? TicketPriority::tryFrom($priority) : null,
            'overdue' => $req->query->getBoolean('overdue'),
            'sort' => in_array($sort, TicketRepository::SORTS, true) ? $sort : TicketRepository::SORT_RECENT,
            'status' => $status,
            'statusFilter' => TicketStatus::tryFrom($status),
            'assignee' => $assignee,
            'unassigned' => $unassigned,
            'assigneeId' => is_string($assigneeId) && ctype_digit($assigneeId) ? (int) $assigneeId : ('none' === $assigneeId ? 'none' : null),
            'owner' => $owner,
            'ownerId' => is_string($ownerId) && ctype_digit($ownerId) ? (int) $ownerId : null,
            'createdFrom' => $createdFrom,
            'createdTo' => $createdTo,
            'tags' => $tags,
            'tagIds' => $tagIds,
            'tagParam' => [] === $requestedTagIds ? null : implode(',', $requestedTagIds),
            'activeOnly' => $activeOnly,
            'unknownTag' => $unknownTag,
        ];
    }

    private function parseDate(mixed $value): ?DateTimeImmutable
    {
        if (!is_string($value) || '' === trim($value)) {
            return null;
        }

        try {
            return new DateTimeImmutable($value);
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Libellés des filtres réellement appliqués.
     *
     * La liste est rendue en pastilles retirables : l'utilisateur voit d'un
     * coup d'œil ce qui restreint la liste, et peut retirer un seul filtre
     * sans perdre les autres.
     *
     * `params` contient les paramètres d'URL à supprimer pour retirer le filtre.
     * `override` (facultatif) remplace un paramètre au lieu de le supprimer :
     * c'est ce qui permet de retirer une seule étiquette d'un filtre multiple.
     *
     * @param array{q: ?string, priority: ?TicketPriority, overdue: bool, sort: string, status: string, statusFilter: ?TicketStatus, assignee: ?User, unassigned: bool, assigneeId: int|'none'|null, owner: ?User, ownerId: ?int, createdFrom: ?DateTimeImmutable, createdTo: ?DateTimeImmutable, tags: list<Tag>, tagIds: list<int>, tagParam: ?string, activeOnly: bool, unknownTag: bool} $filters
     *
     * @return list<array{label: string, params: list<string>, override?: array<string, string|null>}>
     */
    private function describeActiveFilters(array $filters): array
    {
        $chips = [];

        if (null !== $filters['q'] && '' !== trim($filters['q'])) {
            $chips[] = ['label' => '« ' . $filters['q'] . ' »', 'params' => ['q']];
        }

        if ($filters['unknownTag']) {
            // Le filtre a été fourni mais ne correspond à aucune étiquette :
            // on l'affiche pour expliquer la liste vide. Retirer la pastille
            // conserve les étiquettes connues du même filtre.
            $chips[] = [
                'label' => 'Étiquette inconnue',
                'params' => ['tag'],
                'override' => ['tag' => [] === $filters['tagIds'] ? null : implode(',', $filters['tagIds'])],
            ];
        }

        $requestedTagIds = null === $filters['tagParam'] ? [] : array_map('intval', explode(',', $filters['tagParam']));

        foreach ($filters['tags'] as $tag) {
            $remaining = array_values(array_diff($requestedTagIds, [(int) $tag->getId()]));

            $chips[] = [
                'label' => 'Étiquette : ' . $tag->getName(),
                'params' => ['tag'],
                'override' => ['tag' => [] === $remaining ? null : implode(',', $remaining)],
            ];
        }

        if (null !== $filters['priority']) {
            $chips[] = ['label' => 'Priorité : ' . $filters['priority']->label(), 'params' => ['priority']];
        }

        if ($filters['overdue']) {
            $chips[] = ['label' => 'En retard', 'params' => ['overdue']];
        }

        if ($filters['activeOnly']) {
            $chips[] = ['label' => 'Non terminés', 'params' => ['status']];
        } else {
            $status = TicketStatus::tryFrom($filters['status']);
            if (null !== $status) {
                $chips[] = ['label' => 'Statut : ' . $status->label(), 'params' => ['status']];
            }
        }

        if ($filters['unassigned']) {
            $chips[] = ['label' => 'Non assignés', 'params' => ['assignee']];
        } elseif (null !== $filters['assignee']) {
            $chips[] = ['label' => 'Assigné à ' . (string) $filters['assignee']->getEmail(), 'params' => ['assignee']];
        }

        if (null !== $filters['owner']) {
            $chips[] = ['label' => 'Propriétaire : ' . (string) $filters['owner']->getEmail(), 'params' => ['owner']];
        }

        return [...$chips, ...$this->describePeriodFilter($filters['createdFrom'], $filters['createdTo'])];
    }

    /**
     * @return list<array{label: string, params: list<string>}>
     */
    private function describePeriodFilter(?DateTimeImmutable $from, ?DateTimeImmutable $to): array
    {
        $params = ['from', 'to'];

        if (null !== $from && null !== $to) {
            return [['label' => sprintf('Créés du %s au %s', $from->format('d/m/Y'), $to->format('d/m/Y')), 'params' => $params]];
        }

        if (null !== $from) {
            return [['label' => 'Créés depuis le ' . $from->format('d/m/Y'), 'params' => $params]];
        }

        if (null !== $to) {
            return [['label' => 'Créés jusqu\'au ' . $to->format('d/m/Y'), 'params' => $params]];
        }

        return [];
    }
}
