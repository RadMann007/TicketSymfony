<?php

namespace App\Form;

use App\Entity\Tag;
use App\Enum\TagColor;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\EnumType;
use Symfony\Component\Form\Extension\Core\Type\SubmitType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

class TagType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('name', TextType::class, [
                'label' => 'Nom',
                'attr' => ['placeholder' => 'Réseau, Matériel...'],
            ])
            ->add('color', EnumType::class, [
                'class' => TagColor::class,
                'label' => 'Couleur',
                'choice_label' => static fn (TagColor $color): string => $color->label(),
            ])
            ->add('save', SubmitType::class, [
                'label' => $options['submit_label'],
            ]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class' => Tag::class,
            'submit_label' => 'Ajouter l\'étiquette',
        ]);

        $resolver->setAllowedTypes('submit_label', 'string');
    }
}
