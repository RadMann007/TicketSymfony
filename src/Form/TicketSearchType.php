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
                'required' => false,
            ])
            ->add('priority', EnumType::class, [
                'class' => TicketPriority::class,
                'required' => false,
            ])
            ->add('overdue', CheckboxType::class, [
                'required' => false,
                'false_values' => [null, '', '0'],
            ])
            ->add('tri', ChoiceType::class, [
                'property_path' => 'sort',
                'required' => false,
                'empty_data' => TicketRepository::SORT_RECENT,
                'choices' => TicketRepository::SORTS,
            ])
            ->add('status', ChoiceType::class, [
                'required' => false,
                'choices' => ['all', ...array_map(static fn (TicketStatus $status): string => $status->value, TicketStatus::cases())],
            ])
            ->add('assignee', ChoiceType::class, [
                'required' => false,
                'choices' => ['none', ...$users],
                'choice_value' => static fn (User|string|null $choice): string => $choice instanceof User
                    ? (string) $choice->getId()
                    : (string) $choice,
            ])
            ->add('owner', ChoiceType::class, [
                'required' => false,
                'choices' => $users,
                'choice_value' => static fn (User|string|null $choice): string => $choice instanceof User
                    ? (string) $choice->getId()
                    : (string) $choice,
            ])
            ->add('from', DateType::class, [
                'property_path' => 'createdFrom',
                'widget' => 'single_text',
                'input' => 'datetime_immutable',
                'required' => false,
            ])
            ->add('to', DateType::class, [
                'property_path' => 'createdTo',
                'widget' => 'single_text',
                'input' => 'datetime_immutable',
                'required' => false,
            ])
            ->add('tag', IntegerType::class, [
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
            'allow_extra_fields' => true,
        ]);
    }
}
