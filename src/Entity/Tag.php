<?php

namespace App\Entity;

use App\Enum\TagColor;
use App\Repository\TagRepository;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Validator\Constraints\UniqueEntity;
use Symfony\Component\Serializer\Attribute\Groups;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Étiquette partagée, rattachable à n'importe quel ticket.
 *
 * Le vocabulaire est géré par les administrateurs (comme les rôles) afin
 * d'éviter les doublons de saisie ; les autres utilisateurs se contentent de
 * cocher les étiquettes existantes sur un ticket.
 */
#[ORM\Entity(repositoryClass: TagRepository::class)]
#[ORM\UniqueConstraint(name: 'uniq_tag_name', columns: ['name'])]
#[UniqueEntity(fields: ['name'], message: 'Une étiquette porte déjà ce nom.')]
class Tag implements \Stringable
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    #[Groups(['getTickets'])]
    private ?int $id = null;

    #[ORM\Column(length: 40)]
    #[Groups(['getTickets'])]
    #[Assert\NotBlank(message: 'Le nom de l\'étiquette est obligatoire.')]
    #[Assert\Length(max: 40, maxMessage: 'Le nom ne peut pas dépasser {{ limit }} caracteres.')]
    private ?string $name = null;

    #[ORM\Column(length: 20, enumType: TagColor::class, options: ['default' => 'slate'])]
    #[Groups(['getTickets'])]
    private TagColor $color = TagColor::Slate;

    /**
     * @var Collection<int, Ticket>
     */
    #[ORM\ManyToMany(targetEntity: Ticket::class, mappedBy: 'tags')]
    private Collection $tickets;

    public function __construct()
    {
        $this->tickets = new ArrayCollection();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getName(): ?string
    {
        return $this->name;
    }

    public function setName(string $name): static
    {
        $this->name = $name;

        return $this;
    }

    public function getColor(): TagColor
    {
        return $this->color;
    }

    public function setColor(TagColor $color): static
    {
        $this->color = $color;

        return $this;
    }

    /**
     * @return Collection<int, Ticket>
     */
    public function getTickets(): Collection
    {
        return $this->tickets;
    }

    public function __toString(): string
    {
        return (string) $this->name;
    }
}
