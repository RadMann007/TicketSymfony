<?php

namespace App\Dto;

use App\Enum\TicketPriority;
use App\Enum\TicketStatus;
use DateTimeImmutable;
use Symfony\Component\Serializer\Attribute\Context;
use Symfony\Component\Serializer\Normalizer\DateTimeNormalizer;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Corps JSON accepté par l'API pour créer ou modifier un ticket.
 *
 * Les groupes "create" et "update" distinguent les champs obligatoires à la
 * création des champs optionnels d'une mise à jour partielle.
 *
 * En mise à jour (PATCH), un champ absent reste inchangé alors qu'un champ
 * présent mais null efface la valeur (commentaire, échéance, assigné). Le
 * contrôleur relit la présence des clés dans le corps de la requête.
 */
final class TicketInput
{
    #[Assert\NotBlank(groups: ['create'], message: 'Le nom du ticket est obligatoire.')]
    #[Assert\NotBlank(allowNull: true, groups: ['update'], message: 'Le nom du ticket ne peut pas être vide.')]
    #[Assert\Length(max: 255, groups: ['create', 'update'], maxMessage: 'Le nom ne peut pas dépasser {{ limit }} caractères.')]
    public ?string $name = null;

    #[Assert\Length(max: 5000, groups: ['create', 'update'], maxMessage: 'Le commentaire ne peut pas dépasser {{ limit }} caractères.')]
    public ?string $comment = null;

    public ?TicketPriority $priority = null;

    public ?TicketStatus $status = null;

    /**
     * Raccourci de compatibilité : true clôture le ticket, false le rouvre.
     * Exclusif avec $status.
     */
    public ?bool $isDone = null;

    #[Context([DateTimeNormalizer::FORMAT_KEY => 'Y-m-d'])]
    public ?DateTimeImmutable $dueDate = null;

    #[Assert\Positive(groups: ['create', 'update'], message: 'L\'identifiant de l\'assigné doit être positif.')]
    public ?int $assignedToId = null;
}
