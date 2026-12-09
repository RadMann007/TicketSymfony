<?php

namespace App\Form;

use App\Entity\Tag;
use App\Entity\Ticket;
use App\Entity\User;
use App\Enum\TicketPriority;
use App\Enum\TicketStatus;
use App\Repository\TagRepository;
use App\Repository\UserRepository;
use Symfony\Bridge\Doctrine\Form\Type\EntityType;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\DateType;
use Symfony\Component\Form\Extension\Core\Type\EnumType;
use Symfony\Component\Form\Extension\Core\Type\SubmitType;
use Symfony\Component\Form\Extension\Core\Type\TextareaType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

class TicketType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('name', TextType::class, [
                'label' => 'Nom du ticket',
                'attr' => ['placeholder' => 'Ordi en panne...'],
            ])
            ->add('status', EnumType::class, [
                'class' => TicketStatus::class,
                'label' => 'Statut',
                'choice_label' => static fn (TicketStatus $status): string => $status->label(),
            ])
            ->add('priority', EnumType::class, [
                'class' => TicketPriority::class,
                'label' => 'Priorité',
                'choice_label' => static fn (TicketPriority $priority): string => $priority->label(),
            ])
            ->add('dueDate', DateType::class, [
                'label' => 'Échéance',
                'widget' => 'single_text',
                'input' => 'datetime_immutable',
                'required' => false,
                'help' => 'Laisser vide si aucune échéance.',
            ])
            ->add('comment', TextareaType::class, [
                'label' => 'Commentaire',
            ])
            ->add('tags', EntityType::class, [
                'class' => Tag::class,
                'label' => 'Étiquettes',
                'required' => false,
                'multiple' => true,
                'expanded' => true,
                'choice_label' => 'name',
                'query_builder' => static fn (TagRepository $repository) => $repository
                    ->createQueryBuilder('t')
                    ->orderBy('t.name', 'ASC'),
                'help' => 'Les étiquettes disponibles sont gérées par un administrateur.',
            ])
        ;

        if ($options['allow_assignment']) {
            $builder->add('assignedTo', EntityType::class, [
                'class' => User::class,
                'label' => 'Assigné à',
                'required' => false,
                'placeholder' => 'Non assigné',
                'choice_label' => 'email',
                'query_builder' => static fn (UserRepository $repository) => $repository
                    ->createQueryBuilder('u')
                    ->orderBy('u.email', 'ASC'),
            ]);
        }

        $builder->add('save', SubmitType::class, [
            'label' => 'Créer le ticket',
        ]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class' => Ticket::class,
            'allow_assignment' => false,
        ]);

        $resolver->setAllowedTypes('allow_assignment', 'bool');
    }
}
