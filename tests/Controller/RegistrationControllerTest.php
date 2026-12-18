<?php

namespace App\Tests\Controller;

use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class RegistrationControllerTest extends WebTestCase
{
    private $client;
    private EntityManagerInterface $entityManager;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->entityManager = static::getContainer()->get(EntityManagerInterface::class);

        $this->entityManager->createQuery('DELETE FROM App\Entity\Comment')->execute();
        $this->entityManager->createQuery('DELETE FROM App\Entity\Ticket')->execute();
        $this->entityManager->createQuery('DELETE FROM App\Entity\User')->execute();
    }

    private function getFormToken(): string
    {
        $crawler = $this->client->request('GET', '/register');

        self::assertResponseIsSuccessful();

        return $crawler->filter('input[name="registration_form[_token]"]')->attr('value');
    }

    /**
     * @param array{email?: string, plainPassword?: string, agreeTerms?: bool} $values
     */
    private function submitRegistration(string $token, array $values): void
    {
        $payload = [
            'email' => $values['email'] ?? '',
            'plainPassword' => $values['plainPassword'] ?? '',
            '_token' => $token,
        ];

        if ($values['agreeTerms'] ?? false) {
            $payload['agreeTerms'] = '1';
        }

        $this->client->request('POST', '/register', [
            'registration_form' => $payload,
        ]);
    }

    public function testRegistrationCreatesUserAndLogsIn(): void
    {
        $this->submitRegistration($this->getFormToken(), [
            'email' => 'nouveau@test.com',
            'plainPassword' => 'motdepasse',
            'agreeTerms' => true,
        ]);

        self::assertResponseRedirects('/');

        $this->entityManager->clear();
        $user = $this->entityManager->getRepository(User::class)->findOneBy(['email' => 'nouveau@test.com']);

        self::assertNotNull($user);
        self::assertNotSame('motdepasse', $user->getPassword());
        self::assertContains('ROLE_USER', $user->getRoles());

        $this->client->followRedirect();

        $this->client->request('GET', '/dashboard');

        self::assertResponseIsSuccessful();
    }

    public function testInvalidRegistrationDisplaysErrorsWithoutDebugOutput(): void
    {
        $this->submitRegistration($this->getFormToken(), [
            'email' => 'email-invalide',
            'plainPassword' => '123',
            'agreeTerms' => false,
        ]);

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('body', "L'email n'est pas valide.");
        self::assertSelectorTextContains('body', 'Your password should be at least 6 characters');
        self::assertSelectorTextContains('body', 'You should agree to our terms.');

        $content = (string) $this->client->getResponse()->getContent();
        self::assertStringNotContainsString('sf-dump', $content);
        self::assertStringNotContainsString('FormErrorIterator', $content);

        self::assertNull($this->entityManager->getRepository(User::class)->findOneBy(['email' => 'email-invalide']));
        self::assertSame(0, $this->entityManager->getRepository(User::class)->count([]));
    }

    public function testDuplicateEmailIsRejected(): void
    {
        $existing = new User();
        $existing->setEmail('deja@test.com');
        $existing->setPassword('hash');
        $this->entityManager->persist($existing);
        $this->entityManager->flush();

        $this->submitRegistration($this->getFormToken(), [
            'email' => 'deja@test.com',
            'plainPassword' => 'motdepasse',
            'agreeTerms' => true,
        ]);

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('body', 'Un compte existe déjà avec cet email.');

        $this->entityManager->clear();
        self::assertSame(1, $this->entityManager->getRepository(User::class)->count([]));
    }

    public function testControllerContainsNoLeftoverDump(): void
    {
        $source = (string) file_get_contents(dirname(__DIR__, 2).'/src/Controller/RegistrationController.php');

        self::assertStringNotContainsString('dump(', $source);
    }
}
