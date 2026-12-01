<?php

namespace App\Controller;

use App\Entity\Tag;
use App\Form\TagType;
use App\Repository\TagRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[Route('/admin/tags', name: 'admin.tag.')]
#[IsGranted('ROLE_ADMIN')]
final class TagController extends AbstractController
{
    #[Route('', name: 'index', methods: ['GET'])]
    public function index(TagRepository $tagRepository): Response
    {
        return $this->render('tag/index.html.twig', [
            'tags' => $tagRepository->findAllOrdered(),
            'usage' => $tagRepository->countTicketsByTag(),
            'form' => $this->createForm(TagType::class, new Tag(), [
                'action' => $this->generateUrl('admin.tag.new'),
            ]),
        ]);
    }

    #[Route('/new', name: 'new', methods: ['POST'])]
    public function new(Request $req, EntityManagerInterface $em, TagRepository $tagRepository): Response
    {
        $tag = new Tag();
        $form = $this->createForm(TagType::class, $tag);
        $form->handleRequest($req);

        if ($form->isSubmitted() && $form->isValid()) {
            $em->persist($tag);
            $em->flush();
            $this->addFlash('success', sprintf('Étiquette « %s » ajoutée.', $tag->getName()));

            return $this->redirectToRoute('admin.tag.index');
        }

        // Formulaire invalide : on réaffiche la liste avec les erreurs saisies.
        $response = $this->render('tag/index.html.twig', [
            'tags' => $tagRepository->findAllOrdered(),
            'usage' => $tagRepository->countTicketsByTag(),
            'form' => $form,
        ]);
        $response->setStatusCode(Response::HTTP_UNPROCESSABLE_ENTITY);

        return $response;
    }

    #[Route('/{id}/edit', name: 'edit', methods: ['GET', 'POST'])]
    public function edit(Tag $tag, Request $req, EntityManagerInterface $em): Response
    {
        $form = $this->createForm(TagType::class, $tag, [
            'submit_label' => 'Enregistrer',
        ]);
        $form->handleRequest($req);

        if ($form->isSubmitted() && $form->isValid()) {
            $em->flush();
            $this->addFlash('success', 'Étiquette mise à jour.');

            return $this->redirectToRoute('admin.tag.index');
        }

        $response = $this->render('tag/edit.html.twig', [
            'tag' => $tag,
            'form' => $form,
        ]);

        if ($form->isSubmitted()) {
            $response->setStatusCode(Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        return $response;
    }

    #[Route('/{id}/delete', name: 'delete', methods: ['POST'])]
    public function delete(Tag $tag, Request $req, EntityManagerInterface $em): Response
    {
        if ($this->isCsrfTokenValid('delete_tag' . $tag->getId(), $req->request->get('_token'))) {
            $name = $tag->getName();
            $em->remove($tag);
            $em->flush();
            $this->addFlash('success', sprintf('Étiquette « %s » supprimée.', $name));
        }

        return $this->redirectToRoute('admin.tag.index');
    }
}
