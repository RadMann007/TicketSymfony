<?php

namespace App\Tests\EventSubscriber;

use App\EventSubscriber\ExceptionSubscriber;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\HttpKernelInterface;

final class ExceptionSubscriberTest extends TestCase
{
    public function testApiHttpExceptionBecomesJsonWithSameStatus(): void
    {
        $event = $this->exceptionEvent('/api/tickets/1', new NotFoundHttpException('Ticket introuvable.'));

        (new ExceptionSubscriber(false))->onExceptionEvent($event);

        $response = $event->getResponse();
        self::assertInstanceOf(JsonResponse::class, $response);
        self::assertSame(404, $response->getStatusCode());
        self::assertSame(
            ['status' => 404, 'message' => 'Ticket introuvable.'],
            json_decode((string) $response->getContent(), true),
        );
    }

    public function testApiInternalErrorHidesMessageOutsideDebug(): void
    {
        $event = $this->exceptionEvent('/api/tickets', new \RuntimeException('SQL: SELECT * FROM user'));

        (new ExceptionSubscriber(false))->onExceptionEvent($event);

        $response = $event->getResponse();
        self::assertInstanceOf(JsonResponse::class, $response);
        self::assertSame(500, $response->getStatusCode());
        self::assertStringNotContainsString('SELECT * FROM user', (string) $response->getContent());
    }

    public function testApiInternalErrorKeepsMessageInDebug(): void
    {
        $event = $this->exceptionEvent('/api/tickets', new \RuntimeException('Détail de debug'));

        (new ExceptionSubscriber(true))->onExceptionEvent($event);

        $payload = json_decode((string) $event->getResponse()?->getContent(), true);
        self::assertSame('Détail de debug', $payload['message'] ?? null);
    }

    public function testHtmlRequestsAreLeftToSymfony(): void
    {
        $event = $this->exceptionEvent('/dashboard', new NotFoundHttpException('Page introuvable.'));

        (new ExceptionSubscriber(false))->onExceptionEvent($event);

        self::assertNull($event->getResponse());
    }

    private function exceptionEvent(string $path, \Throwable $exception): ExceptionEvent
    {
        return new ExceptionEvent(
            $this->createStub(HttpKernelInterface::class),
            Request::create($path),
            HttpKernelInterface::MAIN_REQUEST,
            $exception,
        );
    }
}
