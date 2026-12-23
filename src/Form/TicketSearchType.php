<?php

namespace App\Form;

use App\Dto\TicketSearch;
use App\Entity\User;
use App\Enum\TicketPriority;
use App\Enum\TicketStatus;
use App\Repository\TicketRepository;
use App\Repository\UserRepository;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\CallbackTransformer;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\DateType;
use Symfony\Component\Form\Extension\Core\Type\EnumType;
use Symfony\Component\Form\Extension\Core\Type\IntegerType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

/**
 * Formulaire GET des filtres de tickets, branché sur {@see TicketSearch}.
 *
 * Les noms des champs correspondent aux paramètres d'URL historiques
 * (tri, from, to, status=all, assignee=none, tag...).
 */
final class TicketSearchType extends AbstractType
{
    public function __construct(private readonly UserRepository $userRepository)
    {
    }

    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $users = $this->userRepository->findBy([], ['email' => 'ASC']);

        $builder
            ->add('q', TextType::class, [
                'label' => 'Recherche',
                'required' => false,
            ])
            ->add('priority', EnumType::class, [
                'class' => TicketPriority::class,
                'label' => 'Priorité',
                'required' => false,
                'placeholder' => 'Toutes priorités',
                'choice_label' => static fn (TicketPriority $priority): string => $priority->label(),
            ])
            ->add('overdue', CheckboxType::class, [
                'label' => 'En retard',
                'required' => false,
            ])
            ->add('tri', ChoiceType::class, [
                'label' => 'Trier les tickets',
                'property_path' => 'sort',
                'required' => false,
                'empty_data' => TicketRepository::SORT_RECENT,
                'choices' => [
                    TicketRepository::SORT_RECENT,
                    TicketRepository::SORT_OLDEST,
                    TicketRepository::SORT_PRIORITY,
                    TicketRepository::SORT_DUE,
                ],
                'choice_label' => static fn (string $sort): string => match ($sort) {
                    TicketRepository::SORT_OLDEST => 'Plus anciens',
                    TicketRepository::SORT_PRIORITY => 'Priorité',
                    TicketRepository::SORT_DUE => 'Échéance',
                    default => 'Plus récents',
                },
            ])
            ->add('status', ChoiceType::class, [
                'label' => 'Statut',
                'required' => false,
                'choices' => ['all', 'open', 'in_progress', 'done'],
                'choice_label' => static fn (string $status): string => match ($status) {
                    'open' => 'Ouverts',
                    'in_progress' => 'En cours',
                    'done' => 'Terminés',
                    default => 'Tous',
                },
            ])
            ->add('assignee', ChoiceType::class, [
                'label' => 'Assigné à',
                'required' => false,
                'placeholder' => 'Tous',
                'choices' => ['none', ...$users],
                'choice_label' => static fn (User|string $choice): string => $choice instanceof User
                    ? (string) $choice->getEmail()
                    : 'Non assignés',
                'choice_value' => static fn (User|string|null $choice): string => $choice instanceof User
                    ? (string) $choice->getId()
                    : (string) $choice,
            ])
            ->add('owner', ChoiceType::class, [
                'label' => 'Propriétaire',
                'required' => false,
                'placeholder' => 'Tous',
                'choices' => $users,
                'choice_label' => static fn (User $user): string => (string) $user->getEmail(),
                'choice_value' => static fn (User|string|null $choice): string => $choice instanceof User
                    ? (string) $choice->getId()
                    : (string) $choice,
            ])
            ->add('from', DateType::class, [
                'label' => 'Créé depuis',
                'property_path' => 'createdFrom',
                'widget' => 'single_text',
                'input' => 'datetime_immutable',
                'required' => false,
            ])
            ->add('to', DateType::class, [
                'label' => 'Créé jusqu\'au',
                'property_path' => 'createdTo',
                'widget' => 'single_text',
                'input' => 'datetime_immutable',
                'required' => false,
            ])
            ->add('tag', IntegerType::class, [
                'label' => 'Étiquette',
                'property_path' => 'tagId',
                'required' => false,
            ]);

        $builder->get('status')->addModelTransformer(new CallbackTransformer(
            static fn (?TicketStatus $status): string => $status->value ?? 'all',
            static fn (?string $status): ?TicketStatus => match ($status) {
                null, '', 'all' => null,
                default => TicketStatus::tryFrom($status),
            },
        ));
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class' => TicketSearch::class,
            'method' => 'GET',
            'csrf_protection' => false,
        ]);
    }
}
