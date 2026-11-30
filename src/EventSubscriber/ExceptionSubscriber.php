<?php

namespace App\EventSubscriber;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Renvoie les erreurs de l'API en JSON, sans affecter les pages HTML.
 */
class ExceptionSubscriber implements EventSubscriberInterface
{
    public function __construct(
        #[Autowire('%kernel.debug%')]
        private readonly bool $debug,
    ) {
    }

    public function onExceptionEvent(ExceptionEvent $event): void
    {
        // Les pages web gardent la gestion d'erreur standard de Symfony.
        if (!str_starts_with($event->getRequest()->getPathInfo(), '/api')) {
            return;
        }

        $exception = $event->getThrowable();

        if ($exception instanceof HttpException) {
            $status = $exception->getStatusCode();
            $message = $exception->getMessage();
        } else {
            $status = Response::HTTP_INTERNAL_SERVER_ERROR;
            $message = $exception->getMessage();
        }

        // Ne jamais exposer une requête SQL ou un chemin de fichier en prod.
        if ($status >= 500 && !$this->debug) {
            $message = 'Une erreur interne est survenue.';
        }

        $event->setResponse(new JsonResponse([
            'status' => $status,
            'message' => $message,
        ], $status));
    }

    public static function getSubscribedEvents(): array
    {
        return [
            ExceptionEvent::class => 'onExceptionEvent',
        ];
    }
}
